<?php

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The Redshift workflows (.github/workflows/redshift.yml, the live test, and
 * redshift-bench.yml, the store comparison) and the templates and script
 * they run (ci/redshift/): neither runs for a pull request, each always
 * deletes what it made, and nothing in the repository or their logs says
 * whose AWS account they run in.
 */
final class RedshiftLiveWorkflowTest extends TestCase
{
    /** run.sh's up step. */
    private static function up(): string
    {
        $script = (string) file_get_contents(self::root() . '/ci/redshift/run.sh');

        return (string) strstr((string) strstr($script, '    up)'), '    down)', true);
    }

    private static function root(): string
    {
        return dirname(__DIR__);
    }

    /** @return array<string, mixed> */
    private static function workflow(string $file = 'redshift.yml'): array
    {
        return Yaml::parseFile(self::root() . '/.github/workflows/' . $file);
    }

    /** @return array<string, array{0: string, 1: string}> workflow => [file, job] */
    public static function workflows(): array
    {
        return ['live' => ['redshift.yml', 'live'], 'bench' => ['redshift-bench.yml', 'bench']];
    }

    /** @return array<string, mixed> */
    private static function job(string $file, string $job): array
    {
        return self::workflow($file)['jobs'][$job];
    }

    /** @return array<string, mixed> */
    private static function template(string $name): array
    {
        return Yaml::parseFile(self::root() . '/ci/redshift/' . $name, Yaml::PARSE_CUSTOM_TAGS);
    }

    /** @return array<string, string> file => contents, for every file the workflow brings in */
    public static function files(): array
    {
        $files = [];

        foreach (array_merge(glob(self::root() . '/.github/workflows/redshift*.yml'), glob(self::root() . '/ci/redshift/*')) as $path) {
            $files[basename($path)] = [$path];
        }

        return $files;
    }

    public function testItRunsByHandOrOnAPushToMasterOnly(): void
    {
        // The YAML key "on" reads as true.
        $on = self::workflow()[true] ?? self::workflow()['on'] ?? [];

        $this->assertSame(['workflow_dispatch', 'push'], array_keys($on));
        $this->assertSame(['master'], $on['push']['branches']);
        $this->assertArrayNotHasKey('branches-ignore', $on['push']);
    }

    public function testAPushRunsItOnlyWhenItChangesCodeTheLiveTestRuns(): void
    {
        $on    = self::workflow()[true] ?? self::workflow()['on'] ?? [];
        $paths = $on['push']['paths'] ?? [];
        $root  = dirname(__DIR__);

        foreach (['modules/Redshift/**', 'modules/Base/Classes/Cube/**', 'ci/redshift/**', '.github/workflows/redshift.yml', 'tests/RedshiftLiveTest.php'] as $path) {
            $this->assertContains($path, $paths);
        }

        // A path that names nothing would never start a run.
        foreach ($paths as $path) {
            $this->assertFileExists($root . '/' . preg_replace('~/\*\*$~', '', $path), "$path names nothing in the repository");
        }
    }

    public function testItRunsOnlyInTheProjectsRepository(): void
    {
        $if = (string) self::workflow()['jobs']['live']['if'];

        $this->assertSame("github.repository == 'Open-Web-Analytics/Open-Web-Analytics'", $if);
    }

    public function testTheBenchRunsByHandOnlyAndOnlyInTheProjectsRepository(): void
    {
        $on = self::workflow('redshift-bench.yml')[true] ?? self::workflow('redshift-bench.yml')['on'] ?? [];

        $this->assertSame(['workflow_dispatch'], array_keys($on));
        $this->assertSame(['4', '8'], $on['workflow_dispatch']['inputs']['capacity']['options'], 'the stack allows these');
        $this->assertSame("github.repository == 'Open-Web-Analytics/Open-Web-Analytics'", self::job('redshift-bench.yml', 'bench')['if']);
    }

    /** Each run's sweep deletes every other run's stack: one run at a time, across both. */
    public function testTheWorkflowsNeverRunAtOnce(): void
    {
        foreach (self::workflows() as [$file]) {
            $this->assertSame(['group' => 'redshift', 'cancel-in-progress' => false], self::workflow($file)['concurrency'], $file);
        }
    }

    /** @dataProvider workflows */
    public function testOnlyTheWorkflowsEnvironmentMayAssumeTheRole(string $file, string $name): void
    {
        $job       = self::job($file, $name);
        $bootstrap = self::template('bootstrap.yml');
        $trust     = $bootstrap['Resources']['Role']['Properties']['AssumeRolePolicyDocument']['Statement'][0];
        $sub       = $trust['Condition']['StringEquals']['token.actions.githubusercontent.com:sub'];

        $this->assertSame($bootstrap['Parameters']['Environment']['Default'], $job['environment']);
        $this->assertSame('repo:${Repository}:environment:${Environment}', $sub->getValue());
        $this->assertSame('sts.amazonaws.com', $trust['Condition']['StringEquals']['token.actions.githubusercontent.com:aud']);
    }

    /** @dataProvider workflows */
    public function testTheAccountIdIsMaskedAndTheRoleIsASecret(string $file, string $name): void
    {
        $login = array_values(array_filter(self::job($file, $name)['steps'],
            fn ($step) => str_starts_with((string) ($step['uses'] ?? ''), 'aws-actions/configure-aws-credentials@')));

        $this->assertNotEmpty($login);

        foreach ($login as $step) {
            $this->assertTrue($step['with']['mask-aws-account-id']);
            $this->assertSame('${{ secrets.OWA_CI_REDSHIFT_ROLE }}', $step['with']['role-to-assume']);
        }
    }

    /**
     * The bench's MySQL phase runs before the role is assumed, and the role
     * is assumed again for the delete: its credentials last an hour.
     */
    public function testTheBenchAssumesTheRoleAfterMysqlAndAgainToDelete(): void
    {
        $names = array_column(self::job('redshift-bench.yml', 'bench')['steps'], 'name');

        $this->assertLessThan(array_search('Assume the CI role', $names, true), array_search('Time the reads on MySQL', $names, true));
        $this->assertLessThan(array_search('Delete the workgroup', $names, true), array_search('Assume the CI role again', $names, true));
    }

    /** @dataProvider workflows */
    public function testWhatTheRunMadeIsDeletedWhetherItPassedOrNot(string $file, string $name): void
    {
        $steps = self::job($file, $name)['steps'];
        $names = array_column($steps, 'name');
        $down  = array_search('Delete the workgroup', $names, true);

        $this->assertNotFalse($down);
        $this->assertSame('always()', $steps[$down]['if']);
        $this->assertSame('bash ci/redshift/run.sh down', $steps[$down]['run']);
        $this->assertLessThan(array_search('Create the workgroup', $names, true),
            array_search('Delete what an earlier run left behind', $names, true));
    }

    public function testTheBucketsNameIsLeftToCloudFormation(): void
    {
        $bucket = self::template('stack.yml')['Resources']['Bucket']['Properties'];

        $this->assertArrayNotHasKey('BucketName', $bucket, 'a guessable bucket name can be traced to its account');
        $this->assertTrue($bucket['PublicAccessBlockConfiguration']['RestrictPublicBuckets']);
    }

    /**
     * The workgroup is made as an operator makes one: cmd=redshift-provision
     * in the scratch install, every step given so nothing is asked, at its
     * base capacity and under a daily usage limit.
     */
    public function testTheWorkgroupIsCreatedByTheProvisionCommand(): void
    {
        $up = self::up();

        $this->assertStringContainsString('php cli.php cmd=activate module=redshift', $up);
        $this->assertStringContainsString('php cli.php cmd=redshift-provision ', $up);

        foreach (\OWA\Module\Redshift\Classes\Provision::steps('new') as $step) {
            $this->assertMatchesRegularExpression('/ ' . preg_quote($step, '/') . '=/', $up, "$step= is given");
        }

        $this->assertStringContainsString('use=new', $up);
        $this->assertStringContainsString('bucket="$bucket"', $up, 'the stack\'s bucket, which provision sets up');
        $this->assertStringContainsString('max-capacity=same', $up);
        $this->assertStringContainsString('limit="${OWA_CI_REDSHIFT_LIMIT_HOURS:-1}"', $up);
        $this->assertArrayNotHasKey('Workgroup', self::template('stack.yml')['Resources']);
        $this->assertArrayNotHasKey('Namespace', self::template('stack.yml')['Resources']);
    }

    /**
     * The workgroup sits in the stack's own network, in three zones, which
     * nothing outside can reach: the account needs no default VPC.
     */
    public function testTheWorkgroupHasItsOwnClosedNetwork(): void
    {
        $template  = self::template('stack.yml');
        $resources = $template['Resources'];
        $zones     = [];

        [$separator, $subnets] = $template['Outputs']['Subnets']['Value']->getValue();
        $this->assertSame(',', $separator);

        foreach ($subnets as $subnet) {
            $properties = $resources[$subnet->getValue()]['Properties'];

            $this->assertSame('Vpc', $properties['VpcId']->getValue());
            $zones[] = $properties['AvailabilityZone']->getValue()[0];
        }

        $this->assertSame([0, 1, 2], $zones, 'three subnets in three zones');
        $this->assertSame('SecurityGroup', $template['Outputs']['SecurityGroup']['Value']->getValue());
        $this->assertStringContainsString('subnets="$subnets" ', self::up());
        $this->assertStringContainsString('security-group="$group" ', self::up());
        $this->assertArrayNotHasKey('SecurityGroupIngress', $resources['SecurityGroup']['Properties']);
        $this->assertSame([], array_filter($resources, fn ($r) => in_array($r['Type'],
            ['AWS::EC2::InternetGateway', 'AWS::EC2::VPCGatewayAttachment', 'AWS::EC2::EIP'], true)), 'nothing reaches it from outside');
    }

    /** The workgroup and namespace go before the stack, whose subnets cannot go while the workgroup is there. */
    public function testTheWorkgroupAndNamespaceAreDeletedBeforeTheStack(): void
    {
        $script = (string) file_get_contents(self::root() . '/ci/redshift/run.sh');
        $down   = (string) strstr((string) strstr($script, '    down)'), ';;', true);
        $sweep  = (string) strstr((string) strstr($script, '    sweep)'), '    up)', true);

        $this->assertLessThan(strpos($down, 'delete_stack "$STACK"'), strpos($down, 'delete_redshift "$STACK"'));
        $this->assertLessThan(strpos($sweep, 'delete_stack "$stack"'), strpos($sweep, 'delete_redshift "$stack"'));
        $this->assertStringContainsString('list-namespaces', $sweep, 'a namespace whose stack is gone');
        $this->assertLessThan(strpos($script, 'delete-namespace'), strpos($script, 'delete-workgroup'));
    }

    /**
     * CloudFormation refuses to return the admin secret's ARN from a namespace, and
     * fails the whole stack: the script reads it from the namespace instead. A failed
     * stack's summary names the stack's own reason for rolling back.
     */
    public function testTheAdminSecretIsReadFromTheNamespace(): void
    {
        $outputs = self::template('stack.yml')['Outputs'];
        $script  = (string) file_get_contents(self::root() . '/ci/redshift/run.sh');

        foreach ($outputs as $name => $output) {
            $value = $output['Value'];
            $this->assertFalse(is_object($value) && str_contains((string) json_encode($value->getValue()), 'AdminPasswordSecretArn'), $name);
        }

        $this->assertStringContainsString('get-namespace --namespace-name "$STACK"', $script);
        $this->assertStringContainsString('ROLLBACK_IN_PROGRESS', $script);
    }

    /**
     * The tests start only once the database they use answers (the command
     * waits for the workgroup to be available); the delete names the state it
     * found the workgroup in.
     */
    public function testTheTestsWaitForTheWorkgroupToAnswer(): void
    {
        $script = (string) file_get_contents(self::root() . '/ci/redshift/run.sh');
        $up     = (string) strstr((string) strstr($script, '    up)'), '    down)', true);
        $down   = (string) strstr((string) strstr($script, '    down)'), ';;', true);

        $ready = strpos($up, 'sql "$STACK" owa "$secret" \'SELECT 1\'');
        $this->assertNotFalse($ready);
        $this->assertGreaterThan($ready, strpos($up, 'OWA_TEST_REDSHIFT_WORKGROUP='), 'the tests are told of the workgroup only once it answers');
        $this->assertStringContainsString('get-workgroup --workgroup-name "$STACK"', $down);
        $this->assertMatchesRegularExpression('/--query Id --output text\) \|\| return 1/', $script, 'a statement refused at once fails at once');
    }

    /** EC2 refuses a security group whose description has a character outside its set, an apostrophe among them. */
    public function testEverySecurityGroupDescriptionUsesOnlyWhatEc2Accepts(): void
    {
        $groups = array_filter(self::template('stack.yml')['Resources'], fn ($r) => $r['Type'] === 'AWS::EC2::SecurityGroup');

        $this->assertNotSame([], $groups);

        foreach ($groups as $name => $group) {
            $this->assertMatchesRegularExpression('~^[a-zA-Z0-9. _\-:/()#,@\[\]+=&;{}!$*]{1,255}$~',
                $group['Properties']['GroupDescription'], $name);
        }
    }

    /** Every value the script reads from the stack or the namespace is masked before anything uses it. */
    public function testEveryStackOutputIsMaskedBeforeUse(): void
    {
        $script = (string) file_get_contents(self::root() . '/ci/redshift/run.sh');

        preg_match_all('/^\s*(\w+)=\$\((?:output |aws redshift-serverless get-namespace )/m', $script, $read);

        $this->assertContains('secret', $read[1]);

        foreach ($read[1] as $variable) {
            $this->assertMatchesRegularExpression(sprintf('/mask "\$%1$s"|for value in [^;]*"\$%1$s"/', $variable), $script,
                "\$$variable is masked");
        }

        $this->assertStringNotContainsString('set -x', $script);
    }

    /** @dataProvider files */
    public function testNoAccountIdOrArnIsWrittenDown(string $path): void
    {
        $text = (string) file_get_contents($path);

        $this->assertDoesNotMatchRegularExpression('/(?<![\d.])\d{12}(?![\d.])/', $text, 'an account id');
        $this->assertDoesNotMatchRegularExpression('/arn:aws:[a-z0-9-]+:[a-z0-9-]*:\d/', $text, 'an ARN with an account in it');
    }
}
