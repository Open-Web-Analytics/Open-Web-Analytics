<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/fixtures/DataApiScript.php';

use Aws\CommandInterface;
use Aws\Result;
use GuzzleHttp\Promise\Create;
use OWA\Core\CoreAPI;
use OWA\Module\Redshift\Classes\Provision;
use OWA\Module\Redshift\Classes\Redshift;
use OWA\Module\Redshift\Controller\RedshiftProvisionCli;
use Psr\Http\Message\RequestInterface;

/**
 * cmd=redshift-provision: the checks of each answer, the plan, what it
 * creates, and when it asks, stops or creates. AWS is a script.
 */
final class RedshiftProvisionTest extends TestCase
{
    const ACCOUNT = '123456789012';

    /** @var array<string, callable(array<string, mixed>): (array<string, mixed>|string)> by operation; a string fails it with that code */
    private array $aws = [];

    /** @var list<array{0: string, 1: array<string, mixed>}> each AWS call: operation, arguments */
    private array $calls = [];

    /** @var list<array<string, mixed>> each Data API ExecuteStatement's arguments */
    private array $statements = [];

    /** @var array<string, mixed> */
    private array $was = [];

    protected function setUp(): void
    {
        foreach (['workgroup', 'cluster', 'database', 'region', 'read_secret_arn', 'read_db_user', 'load_secret_arn', 'load_db_user'] as $name) {
            $this->was["redshift.$name"] = CoreAPI::getSetting('redshift', $name);
        }

        foreach (['aws_region', 'aws_s3_bucket'] as $name) {
            $this->was["base.$name"] = CoreAPI::getSetting('base', $name);
        }

        CoreAPI::setSetting('base', 'aws_region', 'us-east-1');
        CoreAPI::setSetting('base', 'aws_s3_bucket', '');
        CoreAPI::setSetting('redshift', 'region', '');

        $this->aws = [
            'GetNamespace'              => fn () => 'ResourceNotFoundException',
            'GetWorkgroup'              => fn () => 'ResourceNotFoundException',
            'DescribeAccountAttributes' => fn () => ['AccountAttributes' => [['AttributeName' => 'default-vpc',
                'AttributeValues' => [['AttributeValue' => 'vpc-0a1b2c3d']]]]],
            'DescribeSubnets'           => fn (array $a) => ['Subnets' => isset($a['SubnetIds'])
                ? array_values(array_filter(self::subnets(), fn ($s) => in_array($s['SubnetId'], $a['SubnetIds'], true)))
                : self::subnets()],
            'DescribeSecurityGroups'    => fn (array $a) => ['SecurityGroups' => [isset($a['GroupIds'])
                ? ['GroupId' => $a['GroupIds'][0], 'GroupName' => 'owa', 'VpcId' => 'vpc-0a1b2c3d']
                : ['GroupId' => 'sg-00000000default', 'GroupName' => 'default', 'VpcId' => 'vpc-0a1b2c3d']]],
            'CreateNamespace'           => fn (array $a) => ['namespace' => ['namespaceName' => $a['namespaceName'],
                'adminPasswordSecretArn' => 'arn:aws:secretsmanager:us-east-1:' . self::ACCOUNT . ':secret:redshift!owa-admin-AbCdEf']],
            'CreateWorkgroup'           => fn (array $a) => ['workgroup' => ['workgroupName' => $a['workgroupName'], 'status' => 'CREATING',
                'workgroupArn' => 'arn:aws:redshift-serverless:us-east-1:' . self::ACCOUNT . ':workgroup/0f0e0d0c-1111-2222-3333-444455556666']],
            'CreateUsageLimit'          => fn () => ['usageLimit' => []],
        ];

        $workgroupAsked = 0;
        $this->aws['GetWorkgroup'] = function () use (&$workgroupAsked) {
            if (!$this->called('CreateWorkgroup')) {
                return 'ResourceNotFoundException';
            }

            return ['workgroup' => ['status' => ++$workgroupAsked < 3 ? 'CREATING' : 'AVAILABLE']];
        };

        $handler = function (CommandInterface $command, RequestInterface $request) {
            $name = $command->getName();
            $args = $command->toArray();
            unset($args['@http'], $args['@context']);

            $this->calls[] = [$name, $args];

            $answer = isset($this->aws[$name]) ? ($this->aws[$name])($args) : 'UnexpectedCall';

            return is_string($answer)
                ? Create::rejectionFor(new \Aws\Exception\AwsException($answer . ' for ' . $name, $command,
                    ['code' => $answer, 'message' => $answer === 'AccessDeniedException' ? 'User is not authorized to perform iam:CreateServiceLinkedRole' : $answer]))
                : Create::promiseFor(new Result($answer));
        };

        $script = new DataApiScript(fn (string $sql) => true);

        Provision::$serverless_handler = $handler;
        Provision::$ec2_handler        = $handler;
        Provision::$data_handler       = function (CommandInterface $command, RequestInterface $request) use ($script) {
            if ($command->getName() === 'ExecuteStatement') {
                $this->statements[] = $command->toArray();
            }

            return $script($command, $request);
        };
        Provision::$sleep = static function () {
        };

        RedshiftProvisionCli::$interactive  = false;
        RedshiftProvisionCli::$input_stream = null;
    }

    protected function tearDown(): void
    {
        foreach ($this->was as $key => $value) {
            [$module, $name] = explode('.', $key, 2);
            CoreAPI::setSetting($module, $name, $value);
        }

        Provision::$serverless_handler = null;
        Provision::$ec2_handler        = null;
        Provision::$data_handler       = null;
        Provision::$sleep              = null;

        RedshiftProvisionCli::$interactive  = null;
        RedshiftProvisionCli::$input_stream = null;

        Redshift::forget();
    }

    // ---- answers ------------------------------------------------------------

    /** @return iterable<string, array{string, string, string}> */
    public static function forms(): iterable
    {
        yield 'a region'                  => ['region', 'eu-west-1', ''];
        yield 'not a region'              => ['region', 'Ireland', 'A region is a name such as us-east-1.'];
        yield 'a name'                    => ['workgroup', 'owa-reports', ''];
        yield 'a name with capitals'      => ['namespace', 'OWA', 'A name is 3 to 64 lower-case letters, digits and hyphens.'];
        yield 'the first database'        => ['database', 'dev', 'The namespace starts with a database named dev; choose another name.'];
        yield '4 RPUs'                    => ['capacity', '4', ''];
        yield '12 RPUs'                   => ['capacity', '12', 'Base capacity is 4, or 8 to 1024 in steps of 8.'];
        yield 'same'                      => ['max-capacity', 'same', ''];
        yield 'subnet ids'                => ['subnets', 'subnet-0a1b2c3d, subnet-1a1b2c3d,subnet-2a1b2c3d', ''];
        yield 'two subnets'               => ['subnets', 'subnet-0a1b2c3d,subnet-1a1b2c3d', 'Give at least three subnets, in different availability zones.'];
        yield 'not a subnet'              => ['subnets', 'subnet-0a1b2c3d,vpc-1,subnet-2a1b2c3d', 'vpc-1 is not a subnet id.'];
        yield 'a security group'          => ['security-group', 'sg-0123456789abcdef0', ''];
        yield 'no limit'                  => ['limit', 'none', ''];
        yield 'a limit'                   => ['limit', '24', ''];
        yield 'not a limit'               => ['limit', '2.5', 'A limit is none or a whole number of RPU-hours a day.'];
    }

    /** @dataProvider forms */
    public function testEachAnswersFormIsChecked(string $step, string $value, string $problem): void
    {
        $this->assertSame($problem, Provision::formProblem($step, $value));
    }

    public function testAMaximumBelowTheBaseIsRefused(): void
    {
        $this->assertSame('Maximum capacity cannot be below the base capacity.', Provision::formProblem('max-capacity', '8', ['capacity' => '16']));
        $this->assertSame('', Provision::formProblem('max-capacity', '64', ['capacity' => '16']));
    }

    public function testTheDefaultSubnetsAreOneInEachOfThreeZonesOfTheDefaultVpc(): void
    {
        $p = new Provision('us-east-1');

        $this->assertSame('', $p->awsProblem('subnets', 'default'));
        $this->assertSame('', $p->awsProblem('security-group', 'default'));

        $plan = implode("\n", $p->plan(self::answers()));

        $this->assertStringContainsString('Subnets subnet-0000000000a (us-east-1a), subnet-0000000000b (us-east-1b), subnet-0000000000c (us-east-1c), of vpc-0a1b2c3d.', $plan);
        $this->assertStringContainsString("Security group sg-00000000default (the VPC's default).", $plan);
        $this->assertStringContainsString('Workgroup owa: 4 RPUs, at most 4, not publicly accessible.', $plan);
        $this->assertStringContainsString('No usage limit.', $plan);
        $this->assertStringContainsString('4 RPU-hours for each hour of statements at 4 RPUs. An idle workgroup costs only its storage.', $plan);
    }

    public function testAnAccountWithNoDefaultVpcIsAskedForSubnets(): void
    {
        $this->aws['DescribeAccountAttributes'] = fn () => ['AccountAttributes' => [['AttributeName' => 'default-vpc',
            'AttributeValues' => [['AttributeValue' => 'none']]]]];

        $this->assertSame('This account has no default VPC in us-east-1. Give three subnets of one VPC, in different availability zones.',
            (new Provision('us-east-1'))->awsProblem('subnets', 'default'));
    }

    public function testGivenSubnetsMustBeInOneVpcAndThreeZones(): void
    {
        $p = new Provision('us-east-1');

        $this->assertSame('The subnets are in 2 availability zones; a workgroup needs three.',
            $p->awsProblem('subnets', 'subnet-0000000000a,subnet-0000000000d,subnet-0000000000b'));

        $this->assertSame('', $p->awsProblem('subnets', 'subnet-0000000000a,subnet-0000000000b,subnet-0000000000c'));

        $this->aws['DescribeSubnets'] = fn () => ['Subnets' => [
            ['SubnetId' => 'subnet-0000000000a', 'AvailabilityZone' => 'us-east-1a', 'VpcId' => 'vpc-0a1b2c3d'],
            ['SubnetId' => 'subnet-0000000000b', 'AvailabilityZone' => 'us-east-1b', 'VpcId' => 'vpc-9f9f9f9f'],
            ['SubnetId' => 'subnet-0000000000c', 'AvailabilityZone' => 'us-east-1c', 'VpcId' => 'vpc-0a1b2c3d'],
        ]];

        $this->assertSame('The subnets must all be in one VPC.', $p->awsProblem('subnets', 'subnet-0000000000a,subnet-0000000000b,subnet-0000000000c'));
    }

    public function testASecurityGroupOfAnotherVpcIsRefused(): void
    {
        $p = new Provision('us-east-1');
        $p->awsProblem('subnets', 'default');

        $this->aws['DescribeSecurityGroups'] = fn () => ['SecurityGroups' => [['GroupId' => 'sg-0123456789abcdef0', 'VpcId' => 'vpc-9f9f9f9f']]];

        $this->assertSame("sg-0123456789abcdef0 is in vpc-9f9f9f9f, not the subnets' VPC vpc-0a1b2c3d.",
            $p->awsProblem('security-group', 'sg-0123456789abcdef0'));
    }

    public function testANameInUseAndARegionWithoutRedshiftServerlessAreRefused(): void
    {
        $this->aws['GetNamespace'] = fn () => ['namespace' => ['namespaceName' => 'owa']];

        $p = new Provision('us-east-1');

        $this->assertSame('A namespace named owa exists in us-east-1.', $p->awsProblem('namespace', 'owa'));
        $this->assertSame('', $p->awsProblem('workgroup', 'owa'));
        $this->assertSame('', $p->awsProblem('region', 'eu-west-1'));
        $this->assertSame('xx-nowhere-1 is not a region Redshift Serverless runs in.', $p->awsProblem('region', 'xx-nowhere-1'));
    }

    // ---- creating -----------------------------------------------------------

    public function testItCreatesTheNamespaceWorkgroupLimitAndDatabase(): void
    {
        $p = new Provision('us-east-1');
        $p->awsProblem('subnets', 'default');
        $p->awsProblem('security-group', 'default');

        $said   = [];
        $result = $p->create(['limit' => '24', 'max-capacity' => '16'] + self::answers(), function ($line) use (&$said) {
            $said[] = $line;
        });

        $this->assertTrue($result['ok'], $result['error']);
        $this->assertSame(['namespace', 'workgroup', 'database'], $result['created']);

        $this->assertSame(['namespaceName' => 'owa', 'dbName' => 'dev', 'adminUsername' => 'owa_admin', 'manageAdminPassword' => true],
            $this->args('CreateNamespace'));
        $this->assertSame([
            'workgroupName' => 'owa', 'namespaceName' => 'owa', 'baseCapacity' => 4, 'maxCapacity' => 16,
            'subnetIds' => ['subnet-0000000000a', 'subnet-0000000000b', 'subnet-0000000000c'],
            'securityGroupIds' => ['sg-00000000default'], 'publiclyAccessible' => false,
        ], $this->args('CreateWorkgroup'));
        $this->assertSame(3, count(array_filter($this->calls, fn ($c) => $c[0] === 'GetWorkgroup')), 'waited until available');
        $this->assertSame(['resourceArn' => 'arn:aws:redshift-serverless:us-east-1:' . self::ACCOUNT . ':workgroup/0f0e0d0c-1111-2222-3333-444455556666',
            'usageType' => 'serverless-compute', 'amount' => 24, 'period' => 'daily', 'breachAction' => 'deactivate'], $this->args('CreateUsageLimit'));

        $this->assertCount(1, $this->statements);
        $this->assertSame('CREATE DATABASE owa COLLATE CASE_INSENSITIVE', $this->statements[0]['Sql']);
        $this->assertSame('dev', $this->statements[0]['Database']);
        $this->assertSame('owa', $this->statements[0]['WorkgroupName']);
        $this->assertStringContainsString(':secret:redshift!owa-admin', $this->statements[0]['SecretArn']);

        $this->assertSame('Creating workgroup owa; it takes a few minutes ...', $said[1]);
    }

    public function testAFailureSaysWhatWasCreatedAndHowToDeleteIt(): void
    {
        $this->aws['CreateWorkgroup'] = fn () => 'AccessDeniedException';

        $p = new Provision('us-east-1');
        $p->awsProblem('subnets', 'default');
        $p->awsProblem('security-group', 'default');

        $result = $p->create(self::answers(), fn () => null);

        $this->assertFalse($result['ok']);
        $this->assertSame(['namespace'], $result['created']);
        $this->assertSame('AccessDeniedException: User is not authorized to perform iam:CreateServiceLinkedRole', $result['error']);
        $this->assertTrue(Provision::needsServiceLinkedRole($result['error']));
        $this->assertSame(['aws redshift-serverless delete-namespace --region us-east-1 --namespace-name owa'],
            Provision::cleanup(self::answers(), $result['created']));
        $this->assertFalse($this->called('CreateUsageLimit'));
    }

    public function testTheSetupPolicyGrantsNothingInIam(): void
    {
        $policy = Provision::setupPolicy('us-east-1', 'owa');

        $this->assertStringNotContainsString('"iam:', $policy);
        $this->assertStringContainsString('redshift-serverless:CreateWorkgroup', $policy);
        $this->assertStringContainsString('arn:aws:secretsmanager:us-east-1:<account-id>:secret:redshift!owa-*', $policy);
    }

    // ---- the command ---------------------------------------------------------

    public function testItTakesEachStepAndADryRun(): void
    {
        $this->assertSame([...Provision::STEPS, '--dry-run'], array_keys(RedshiftProvisionCli::usage()['arguments']));
        $this->assertSame('Workgroup name. Default: owa.', RedshiftProvisionCli::usage()['arguments']['workgroup']['description']);
    }

    public function testWithNoTerminalEveryStepMustBeGiven(): void
    {
        $run = $this->provision(['region' => 'us-east-1', 'workgroup' => 'owa']);

        $this->assertSame('failed', $this->outcomeOf($run['cli']));
        $this->assertStringContainsString('give every step: namespace= database= capacity= max-capacity= subnets= security-group= limit=.',
            $run['error']);
        $this->assertSame([], $this->calls, 'nothing asked of AWS');
    }

    public function testADryRunPrintsThePlanCostAndSetupPolicyAndCreatesNothing(): void
    {
        $run = $this->provision(['region' => 'us-east-1', 'dry-run' => true]);

        $this->assertStringContainsString('Namespace owa, with an admin login', $run['out']);
        $this->assertStringContainsString('Prices: https://aws.amazon.com/redshift/pricing/', $run['out']);
        $this->assertStringContainsString('Nothing was created (--dry-run).', $run['out']);
        $this->assertStringContainsString('redshift-serverless:CreateNamespace', $run['out']);
        $this->assertFalse($this->called('CreateNamespace'));
    }

    public function testAGivenAnswerWithAProblemStopsBeforeAnythingIsCreated(): void
    {
        $run = $this->provision(['capacity' => '12'] + self::answers());

        $this->assertStringContainsString('capacity=12: Base capacity is 4, or 8 to 1024 in steps of 8.', $run['error']);
        $this->assertFalse($this->called('CreateNamespace'));
    }

    public function testInATerminalEachMissingStepIsAskedAndNothingIsCreatedWithoutYes(): void
    {
        RedshiftProvisionCli::$interactive = true;

        // region from the AWS page; namespace typed wrong, then right; the rest their defaults; then Enter, which is no.
        $run = $this->provision(['workgroup' => 'owa'], "\nOWA\nowa\n\n\n\n\n\n\n\n");

        $this->assertStringContainsString('Region [us-east-1]: ', $run['out']);
        $this->assertStringContainsString('A name is 3 to 64 lower-case letters, digits and hyphens.', $run['out']);
        $this->assertStringNotContainsString('Workgroup name [', $run['out'], 'given, so not asked');
        $this->assertStringContainsString('Create them? [no]: ', $run['out']);
        $this->assertStringContainsString('Nothing was created.', $run['out']);
        $this->assertFalse($this->called('CreateNamespace'));
    }

    public function testEveryStepGivenCreatesWithoutAsking(): void
    {
        if (!owa_test_db_available()) {
            $this->markTestSkipped('saves settings and queues Check access');
        }

        $c = CoreAPI::configSingleton();

        try {
            $run = $this->provision(self::answers());

            $this->assertSame('ok', $this->outcomeOf($run['cli']), $run['error']);
            $this->assertStringNotContainsString('Create them?', $run['out']);
            $this->assertStringContainsString('Created namespace owa, workgroup owa and database owa in us-east-1', $run['out']);
            $this->assertStringContainsString('"Resource": "arn:aws:redshift-serverless:us-east-1:' . self::ACCOUNT . ':workgroup/0f0e0d0c-1111-2222-3333-444455556666"', $run['out']);
            $this->assertStringContainsString('redshift-serverless:GetCredentials', $run['out'], 'the identity logs in');

            $this->assertSame('owa', CoreAPI::getSetting('redshift', 'workgroup'));
            $this->assertSame('owa', CoreAPI::getSetting('redshift', 'database'));
            $this->assertSame('us-east-1', CoreAPI::getSetting('redshift', 'region'));
        } finally {
            foreach (['workgroup', 'database', 'region'] as $name) {
                $c->persistSetting('redshift', $name, $this->was["redshift.$name"]);
            }

            $c->save();
            CoreAPI::dbSingleton()->query(sprintf("DELETE FROM %s WHERE dedupe_key = 'redshift-provision:check'",
                CoreAPI::entityFactory('base.job_queue')->getTableName()));
        }
    }

    // ---- helpers ------------------------------------------------------------

    /** @return array<string, string> every step, with the defaults' answers */
    private static function answers(): array
    {
        return ['region' => 'us-east-1', 'namespace' => 'owa', 'workgroup' => 'owa', 'database' => 'owa', 'capacity' => '4',
            'max-capacity' => 'same', 'subnets' => 'default', 'security-group' => 'default', 'limit' => 'none'];
    }

    /** @return list<array<string, string>> four default subnets, two in us-east-1a */
    private static function subnets(): array
    {
        return [
            ['SubnetId' => 'subnet-0000000000c', 'AvailabilityZone' => 'us-east-1c', 'VpcId' => 'vpc-0a1b2c3d'],
            ['SubnetId' => 'subnet-0000000000a', 'AvailabilityZone' => 'us-east-1a', 'VpcId' => 'vpc-0a1b2c3d'],
            ['SubnetId' => 'subnet-0000000000d', 'AvailabilityZone' => 'us-east-1a', 'VpcId' => 'vpc-0a1b2c3d'],
            ['SubnetId' => 'subnet-0000000000b', 'AvailabilityZone' => 'us-east-1b', 'VpcId' => 'vpc-0a1b2c3d'],
            ['SubnetId' => 'subnet-0000000000e', 'AvailabilityZone' => 'us-east-1e', 'VpcId' => 'vpc-0a1b2c3d'],
        ];
    }

    private function called(string $operation): bool
    {
        return (bool) array_filter($this->calls, fn ($c) => $c[0] === $operation);
    }

    /** @return array<string, mixed> */
    private function args(string $operation): array
    {
        foreach ($this->calls as [$name, $args]) {
            if ($name === $operation) {
                return $args;
            }
        }

        return [];
    }

    /**
     * Run the command with these arguments and this typed input.
     *
     * @param array<string, mixed> $params
     * @return array{cli: RedshiftProvisionCli, out: string, error: string}
     */
    private function provision(array $params, string $typed = ''): array
    {
        $class = new ReflectionClass(RedshiftProvisionCli::class);
        $cli   = $class->newInstanceWithoutConstructor();
        $class->getProperty('params')->setValue($cli, $params);

        $input = fopen('php://memory', 'w+');
        fwrite($input, $typed);
        rewind($input);
        RedshiftProvisionCli::$input_stream = $input;

        $was    = \OWA\Core\Controller\Cli::$output_stream;
        $stream = fopen('php://memory', 'w+');
        \OWA\Core\Controller\Cli::$output_stream = $stream;

        try {
            $cli->action();
        } finally {
            \OWA\Core\Controller\Cli::$output_stream = $was;
        }

        rewind($stream);

        return ['cli' => $cli, 'out' => (string) stream_get_contents($stream), 'error' => (string) $this->failureOf($cli)];
    }

    private function outcomeOf(RedshiftProvisionCli $cli): string
    {
        $outcome = $cli->getCliOutcome();

        return is_array($outcome) ? (string) ($outcome['outcome'] ?? '') : (string) $outcome;
    }

    private function failureOf(RedshiftProvisionCli $cli): string
    {
        $outcome = $cli->getCliOutcome();

        return is_array($outcome) ? (string) ($outcome['message'] ?? '') : '';
    }
}
