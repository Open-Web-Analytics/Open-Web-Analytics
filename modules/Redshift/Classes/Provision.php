<?php

namespace OWA\Module\Redshift\Classes;

use OWA\Core\Aws;
use OWA\Core\AwsWorkingArea;
use OWA\Core\CoreAPI;

/**
 * What cmd=redshift-provision creates, and the checks of each answer.
 *
 * It creates, in one region, with the AWS credentials OWA runs with:
 *
 *   - a namespace, whose admin password Redshift keeps in Secrets Manager;
 *   - a workgroup in three subnets of one VPC, not publicly accessible;
 *   - a daily usage limit on it, when one is asked for;
 *   - the database, case-insensitive (COLLATE CASE_INSENSITIVE), created
 *     as the admin;
 *
 * then saves the Redshift page's Workgroup, Database and Region, with no
 * login secret, so reports and builds log in as OWA's own AWS identity.
 *
 * NOTHING IN IAM. The credentials need setupPolicy() while it runs and
 * dataApiPolicy() after; neither grants anything in IAM. An account's first
 * Redshift needs a service-linked role, which only someone allowed to create
 * one can make: the command prints the AWS CLI command for it.
 */
final class Provision {

    /** The steps, in the order they are asked. */
    const STEPS = [ 'region', 'namespace', 'workgroup', 'database', 'capacity', 'max-capacity', 'subnets', 'security-group', 'limit', 'bucket' ];

    /** The namespace's first database and admin user. */
    const FIRST_DATABASE = 'dev';
    const ADMIN_USER     = 'owa_admin';

    /** How long a workgroup may take to become available. */
    const WAIT_SECONDS = 1200;

    /** @var callable|null a test's handler for the Redshift Serverless client */
    public static $serverless_handler;

    /** @var callable|null a test's handler for the EC2 client */
    public static $ec2_handler;

    /** @var callable|null a test's handler for the Data API client */
    public static $data_handler;

    /** @var callable|null a test's sleep */
    public static $sleep;

    /** @var string */
    private $region;

    /** @var array{vpc?: string, subnets?: list<array{id: string, zone: string}>, group?: string, group_name?: string} what the checks found */
    private $found = [];

    /** @var string|null the name bucket=create gives the new bucket, the same for the plan and the run */
    private $new_bucket = null;

    /**
     * @param string $region
     */
    public function __construct( $region ) {

        $this->region = (string) $region;
    }

    /**
     * Each step's default, as the command shows it.
     *
     * @return array<string, string>
     */
    public static function defaults() {

        return [
            'region'         => Redshift::region(),
            'namespace'      => 'owa',
            'workgroup'      => 'owa',
            'database'       => 'owa',
            'capacity'       => '4',
            'max-capacity'   => 'same',
            'subnets'        => 'default',
            'security-group' => 'default',
            'limit'          => 'none',
            'bucket'         => Aws::s3Bucket( RedshiftStore::S3_MODULE ) !== '' ? 'keep' : 'create',
        ];
    }

    /**
     * What a step asks, for a prompt.
     *
     * @param string $step
     * @return string
     */
    public static function question( $step ) {

        $questions = [
            'region'         => CoreAPI::t( 'Region' ),
            'namespace'      => CoreAPI::t( 'Namespace name' ),
            'workgroup'      => CoreAPI::t( 'Workgroup name' ),
            'database'       => CoreAPI::t( 'Database name' ),
            'capacity'       => CoreAPI::t( 'Base capacity in RPUs (4, or 8 to 1024 in steps of 8)' ),
            'max-capacity'   => CoreAPI::t( 'Maximum capacity in RPUs, or same' ),
            'subnets'        => CoreAPI::t( 'Subnets: three in different availability zones of one VPC, comma-separated, or default for the default VPC\'s' ),
            'security-group' => CoreAPI::t( 'Security group, or default for the VPC\'s default' ),
            'limit'          => CoreAPI::t( 'RPU-hours a day before the workgroup stops running statements, or none' ),
            'bucket'         => CoreAPI::t( 'S3 working area for loading by COPY: create a bucket, keep the AWS page\'s, a bucket name, or none to load by INSERT' ),
        ];

        return $questions[ $step ] ?? $step;
    }

    /**
     * What is wrong with an answer's form, or ''. AWS is not asked.
     *
     * @param string               $step
     * @param string               $value
     * @param array<string, string> $answers the steps answered before it
     * @return string
     */
    public static function formProblem( $step, $value, array $answers = [] ) {

        $value = trim( (string) $value );

        switch ( $step ) {

            case 'region':
                return preg_match( '/^[a-z]{2}(-gov)?-[a-z]+-\d$/', $value ) ? '' : CoreAPI::t( 'A region is a name such as us-east-1.' );

            case 'namespace':
            case 'workgroup':
                return preg_match( '/^[a-z0-9-]{3,64}$/', $value ) ? ''
                    : CoreAPI::t( 'A name is 3 to 64 lower-case letters, digits and hyphens.' );

            case 'database':
                if ( ! preg_match( '/^[a-z_][a-z0-9_$]{0,126}$/', $value ) ) {

                    return CoreAPI::t( 'A database name is lower-case letters, digits, _ and $, not starting with a digit or $.' );
                }

                return $value === self::FIRST_DATABASE ? sprintf( CoreAPI::t( 'The namespace starts with a database named %s; choose another name.' ), $value ) : '';

            case 'capacity':
                return self::rpus( $value ) ? '' : CoreAPI::t( 'Base capacity is 4, or 8 to 1024 in steps of 8.' );

            case 'max-capacity':
                if ( $value === 'same' ) {

                    return '';
                }

                if ( ! self::rpus( $value, 5632 ) ) {

                    return CoreAPI::t( 'Maximum capacity is same, 4, or 8 to 5632 in steps of 8.' );
                }

                return isset( $answers['capacity'] ) && (int) $value < (int) $answers['capacity']
                    ? CoreAPI::t( 'Maximum capacity cannot be below the base capacity.' ) : '';

            case 'subnets':
                if ( $value === 'default' ) {

                    return '';
                }

                $ids = self::list( $value );

                foreach ( $ids as $id ) {

                    if ( ! preg_match( '/^subnet-[0-9a-f]{8,17}$/', $id ) ) {

                        return sprintf( CoreAPI::t( '%s is not a subnet id.' ), $id );
                    }
                }

                return count( $ids ) >= 3 ? '' : CoreAPI::t( 'Give at least three subnets, in different availability zones.' );

            case 'security-group':
                return $value === 'default' || preg_match( '/^sg-[0-9a-f]{8,17}$/', $value ) ? '' : CoreAPI::t( 'A security group is default or an id such as sg-0123456789abcdef0.' );

            case 'limit':
                return $value === 'none' || ( ctype_digit( $value ) && (int) $value >= 1 && (int) $value <= 100000 ) ? ''
                    : CoreAPI::t( 'A limit is none or a whole number of RPU-hours a day.' );

            case 'bucket':
                if ( $value === 'create' || $value === 'none' ) {

                    return '';
                }

                if ( $value === 'keep' ) {

                    return Aws::s3Bucket( RedshiftStore::S3_MODULE ) !== '' ? '' : CoreAPI::t( 'The AWS page names no bucket to keep: create one, give a name, or none.' );
                }

                return AwsWorkingArea::nameProblem( $value );
        }

        return 'Unknown step.';
    }

    /**
     * What AWS says is wrong with an answer, or ''. Its form is right.
     *
     * Subnets and the security group are looked up here, for the plan and
     * for creating the workgroup.
     *
     * @param string               $step
     * @param string               $value
     * @param array<string, string> $answers the steps answered before it
     * @return string
     */
    public function awsProblem( $step, $value, array $answers = [] ) {

        try {

            switch ( $step ) {

                case 'region':
                    return in_array( $value, self::regions(), true ) ? ''
                        : sprintf( CoreAPI::t( '%s is not a region Redshift Serverless runs in.' ), $value );

                case 'namespace':
                    return $this->exists( 'getNamespace', [ 'namespaceName' => $value ] )
                        ? sprintf( CoreAPI::t( 'A namespace named %1$s exists in %2$s.' ), $value, $this->region ) : '';

                case 'workgroup':
                    return $this->exists( 'getWorkgroup', [ 'workgroupName' => $value ] )
                        ? sprintf( CoreAPI::t( 'A workgroup named %1$s exists in %2$s.' ), $value, $this->region ) : '';

                case 'subnets':
                    return $this->findSubnets( $value );

                case 'security-group':
                    return $this->findGroup( $value );
            }

        } catch ( \Throwable $t ) {

            return sprintf( CoreAPI::t( 'AWS could not answer: %s' ), self::awsMessage( $t ) );
        }

        return '';
    }

    /**
     * The bucket the run uses, or '' for none (bucket=none).
     *
     * @param array<string, string> $answers
     * @return string
     */
    public function bucketName( array $answers ) {

        switch ( $answers['bucket'] ?? 'none' ) {

            case 'none':
                return '';

            case 'keep':
                return Aws::s3Bucket( RedshiftStore::S3_MODULE );

            case 'create':
                return $this->new_bucket ??= AwsWorkingArea::newBucketName();
        }

        return (string) $answers['bucket'];
    }

    /**
     * What will be created, line by line.
     *
     * @param array<string, string> $answers every step
     * @return list<string>
     */
    public function plan( array $answers ) {

        $max     = $answers['max-capacity'] === 'same' ? $answers['capacity'] : $answers['max-capacity'];
        $subnets = array_map( static fn ( $s ) => sprintf( '%s (%s)', $s['id'], $s['zone'] ), $this->found['subnets'] ?? [] );

        return [
            sprintf( 'In %s:', $this->region ),
            sprintf( '  Namespace %s, with an admin login whose password Redshift keeps in Secrets Manager.', $answers['namespace'] ),
            sprintf( '  Workgroup %s: %d RPUs, at most %d, not publicly accessible.', $answers['workgroup'], (int) $answers['capacity'], (int) $max ),
            sprintf( '    Subnets %s, of %s.', implode( ', ', $subnets ), $this->found['vpc'] ?? '' ),
            sprintf( '    Security group %s%s.', $this->found['group'] ?? '', ( $this->found['group_name'] ?? '' ) === 'default' ? ' (the VPC\'s default)' : '' ),
            $answers['limit'] === 'none'
                ? '  No usage limit.'
                : sprintf( '  A usage limit of %d RPU-hours a day, after which the workgroup runs no statement until the next day.', (int) $answers['limit'] ),
            sprintf( '  Database %s, case-insensitive.', $answers['database'] ),
            $this->bucketName( $answers ) === ''
                ? '  No S3 working area: days are loaded by INSERT.'
                : sprintf( '  S3 working area %s, created if it does not exist, set on the AWS page, with a lifecycle rule that deletes files left in owa/redshift/ after a day (other rules kept): days are loaded by COPY.',
                    $this->bucketName( $answers ) ),
            sprintf( 'Then the Redshift page\'s Workgroup, Database and Region are set, and its login secrets cleared: reports and builds log in as OWA\'s AWS identity.' ),
            sprintf( 'Cost: compute is billed per RPU-second while statements run, with a 60-second minimum: %d RPU-hours for each hour of statements at %d RPUs. An idle workgroup costs only its storage. Prices: https://aws.amazon.com/redshift/pricing/', (int) $answers['capacity'], (int) $answers['capacity'] ),
        ];
    }

    /**
     * Create everything the plan names, saying each step as it is done.
     *
     * @param array<string, string> $answers every step, checked
     * @param callable              $say     given each line
     * @return array{ok: bool, error: string, created: list<string>, workgroup_arn: string}
     */
    public function create( array $answers, callable $say ) {

        $out = [ 'ok' => false, 'error' => '', 'created' => [], 'workgroup_arn' => '' ];
        $max     = $answers['max-capacity'] === 'same' ? (int) $answers['capacity'] : (int) $answers['max-capacity'];
        $bucket  = $this->bucketName( $answers );

        // First: it is quick, and a refusal here leaves nothing in Redshift to delete.
        if ( $bucket !== '' ) {

            $say( sprintf( 'Setting up the S3 working area in %s ...', $bucket ) );

            $area = AwsWorkingArea::setUp( RedshiftStore::S3_MODULE, $this->region, $bucket );

            if ( ! $area['ok'] ) {

                $out['error'] = 'The S3 working area: ' . $area['error'];

                return $out;
            }

            if ( $area['created'] ) {

                $out['created'][] = 'bucket';
            }
        }

        try {

            $say( sprintf( 'Creating namespace %s ...', $answers['namespace'] ) );

            $namespace = $this->serverless()->createNamespace( [
                'namespaceName'       => $answers['namespace'],
                'dbName'              => self::FIRST_DATABASE,
                'adminUsername'       => self::ADMIN_USER,
                'manageAdminPassword' => true,
            ] )['namespace'];

            $out['created'][] = 'namespace';
            $secret    = (string) ( $namespace['adminPasswordSecretArn'] ?? '' );

            $say( sprintf( 'Creating workgroup %s; it takes a few minutes ...', $answers['workgroup'] ) );

            $workgroup = $this->serverless()->createWorkgroup( [
                'workgroupName'      => $answers['workgroup'],
                'namespaceName'      => $answers['namespace'],
                'baseCapacity'       => (int) $answers['capacity'],
                'maxCapacity'        => $max,
                'subnetIds'          => array_column( $this->found['subnets'] ?? [], 'id' ),
                'securityGroupIds'   => [ (string) ( $this->found['group'] ?? '' ) ],
                'publiclyAccessible' => false,
            ] )['workgroup'];

            $out['created'][]     = 'workgroup';
            $out['workgroup_arn'] = (string) ( $workgroup['workgroupArn'] ?? '' );

            $status = $this->waitFor( $answers['workgroup'] );

            if ( $status !== 'AVAILABLE' ) {

                $out['error'] = sprintf( 'The workgroup was not available after %d minutes: %s.', self::WAIT_SECONDS / 60, $status );

                return $out;
            }

            if ( $answers['limit'] !== 'none' ) {

                $say( sprintf( 'Setting a usage limit of %d RPU-hours a day ...', (int) $answers['limit'] ) );

                $this->serverless()->createUsageLimit( [
                    'resourceArn'  => $out['workgroup_arn'],
                    'usageType'    => 'serverless-compute',
                    'amount'       => (int) $answers['limit'],
                    'period'       => 'daily',
                    'breachAction' => 'deactivate',
                ] );
            }

        } catch ( \Throwable $t ) {

            $out['error'] = self::awsMessage( $t );

            return $out;
        }

        $say( sprintf( 'Creating database %s ...', $answers['database'] ) );

        $admin = new DataApiDb( [ 'workgroup' => $answers['workgroup'], 'database' => self::FIRST_DATABASE,
            'secret_arn' => $secret, 'region' => $this->region ], self::$data_handler );

        if ( ! $admin->query( sprintf( 'CREATE DATABASE %s COLLATE CASE_INSENSITIVE', $answers['database'] ) ) ) {

            $out['error'] = sprintf( 'Creating database %s failed: %s', $answers['database'], $admin->lastQueryError() );

            return $out;
        }

        $out['created'][] = 'database';
        $out['ok']        = true;

        return $out;
    }

    /**
     * Save the Redshift page's connection to what was created, with no
     * login secret or user: the IAM identity logs in.
     *
     * @param array<string, string> $answers
     * @return void
     */
    public static function save( array $answers ) {

        $c = CoreAPI::configSingleton();

        foreach ( [ 'workgroup' => $answers['workgroup'], 'database' => $answers['database'], 'region' => $answers['region'],
                'cluster' => '', 'read_secret_arn' => '', 'read_db_user' => '', 'load_secret_arn' => '', 'load_db_user' => '' ] as $name => $value ) {

            $c->persistSetting( Redshift::MODULE, $name, $value );
        }

        $c->save();
        Redshift::forget();
    }

    /**
     * The AWS CLI commands that delete what a failed run created.
     *
     * @param array<string, string> $answers
     * @param list<string>          $created
     * @return list<string>
     */
    public static function cleanup( array $answers, array $created ) {

        $out = [];

        if ( in_array( 'workgroup', $created, true ) ) {

            $out[] = sprintf( 'aws redshift-serverless delete-workgroup --region %s --workgroup-name %s', $answers['region'], $answers['workgroup'] );
        }

        if ( in_array( 'namespace', $created, true ) ) {

            $out[] = sprintf( 'aws redshift-serverless delete-namespace --region %s --namespace-name %s', $answers['region'], $answers['namespace'] );
        }

        if ( in_array( 'bucket', $created, true ) && Aws::s3Bucket() !== '' ) {

            $out[] = sprintf( 'aws s3 rb s3://%s', Aws::s3Bucket() );
        }

        return $out;
    }

    /**
     * Whether an AWS error is the account's missing service-linked role,
     * which only someone allowed to create IAM roles can make.
     *
     * @param string $error
     * @return bool
     */
    public static function needsServiceLinkedRole( $error ) {

        return stripos( (string) $error, 'CreateServiceLinkedRole' ) !== false || stripos( (string) $error, 'service-linked role' ) !== false;
    }

    /** The command that creates Redshift's service-linked role. */
    const SERVICE_LINKED_ROLE = 'aws iam create-service-linked-role --aws-service-name redshift.amazonaws.com';

    /**
     * The policy the AWS credentials need while the command runs. It grants
     * nothing in IAM.
     *
     * @param string $region
     * @param string $namespace
     * @param string $account '' for a placeholder
     * @param string $bucket  the S3 working area the run sets up; '' for none
     * @return string JSON
     */
    public static function setupPolicy( $region, $namespace, $account = '', $bucket = '' ) {

        $account = $account !== '' ? $account : '<account-id>';

        return (string) json_encode( [ 'Version' => '2012-10-17', 'Statement' => array_merge( [
            [ 'Sid' => 'OwaCreateRedshift', 'Effect' => 'Allow', 'Resource' => '*', 'Action' => [
                'redshift-serverless:CreateNamespace', 'redshift-serverless:GetNamespace',
                'redshift-serverless:CreateWorkgroup', 'redshift-serverless:GetWorkgroup',
                'redshift-serverless:CreateUsageLimit' ] ],
            [ 'Sid' => 'OwaPlaceTheWorkgroup', 'Effect' => 'Allow', 'Resource' => '*', 'Action' => [
                'ec2:DescribeAccountAttributes', 'ec2:DescribeVpcs', 'ec2:DescribeSubnets',
                'ec2:DescribeSecurityGroups', 'ec2:DescribeAvailabilityZones', 'ec2:DescribeInternetGateways',
                'ec2:DescribeAddresses', 'ec2:DescribeNetworkInterfaces', 'ec2:CreateNetworkInterface',
                'ec2:DeleteNetworkInterface', 'ec2:ModifyNetworkInterfaceAttribute', 'ec2:CreateTags' ] ],
            [ 'Sid' => 'OwaAdminPassword', 'Effect' => 'Allow', 'Action' => [
                'secretsmanager:CreateSecret', 'secretsmanager:DescribeSecret', 'secretsmanager:GetSecretValue',
                'secretsmanager:PutSecretValue', 'secretsmanager:RotateSecret', 'secretsmanager:TagResource',
                'secretsmanager:PutResourcePolicy' ],
              'Resource' => sprintf( 'arn:aws:secretsmanager:%s:%s:secret:redshift!%s-*', $region, $account, $namespace ) ],
            [ 'Sid' => 'OwaAdminPasswordMade', 'Effect' => 'Allow', 'Action' => 'secretsmanager:GetRandomPassword', 'Resource' => '*' ],
            [ 'Sid' => 'OwaCreateTheDatabase', 'Effect' => 'Allow', 'Action' => 'redshift-data:ExecuteStatement',
              'Resource' => sprintf( 'arn:aws:redshift-serverless:%s:%s:workgroup/*', $region, $account ) ],
            [ 'Sid' => 'OwaReadOwnStatements', 'Effect' => 'Allow',
              'Action' => [ 'redshift-data:DescribeStatement', 'redshift-data:GetStatementResult' ], 'Resource' => '*',
              'Condition' => [ 'StringEquals' => [ 'redshift-data:statement-owner-iam-userid' => '${aws:userid}' ] ] ],
        ], $bucket !== '' ? AwsWorkingArea::setupStatements( $bucket ) : [] ) ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
    }

    /**
     * An AWS error as one line: its code and message, without the request.
     *
     * @param \Throwable $t
     * @return string
     */
    public static function awsMessage( \Throwable $t ) {

        if ( $t instanceof \Aws\Exception\AwsException ) {

            $message = (string) ( $t->getAwsErrorMessage() ?: $t->getMessage() );

            return trim( (string) $t->getAwsErrorCode() . ': ' . $message, ': ' );
        }

        return $t->getMessage();
    }

    /**
     * The regions Redshift Serverless runs in, as the SDK's endpoint data
     * lists them: no call to AWS, and no permission needed.
     *
     * @return list<string>
     */
    public static function regions() {

        $provider = \Aws\Endpoint\PartitionEndpointProvider::defaultProvider();
        $out      = [];

        foreach ( [ 'aws', 'aws-cn', 'aws-us-gov' ] as $name ) {

            $partition = $provider->getPartitionByName( $name );

            if ( $partition ) {

                $out = array_merge( $out, $partition->getAvailableEndpoints( 'redshift-serverless', false ) );
            }
        }

        return $out;
    }

    /**
     * @param string $value
     * @param int    $max
     * @return bool
     */
    private static function rpus( $value, $max = 1024 ) {

        if ( ! ctype_digit( (string) $value ) ) {

            return false;
        }

        $n = (int) $value;

        return $n === 4 || ( $n >= 8 && $n <= $max && $n % 8 === 0 );
    }

    /**
     * @param string $value
     * @return list<string>
     */
    private static function list( $value ) {

        return array_values( array_filter( array_map( 'trim', explode( ',', (string) $value ) ), static fn ( $part ) => $part !== '' ) );
    }

    /**
     * @param string $method getNamespace or getWorkgroup
     * @param array<string, string> $args
     * @return bool
     */
    private function exists( $method, array $args ) {

        try {

            $this->serverless()->$method( $args );

        } catch ( \Aws\Exception\AwsException $e ) {

            if ( $e->getAwsErrorCode() === 'ResourceNotFoundException' ) {

                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * Look up the subnets: the default VPC's, one in each of three zones, or
     * the ones given, which must be in one VPC and three zones.
     *
     * @param string $value
     * @return string what is wrong, or ''
     */
    private function findSubnets( $value ) {

        if ( $value === 'default' ) {

            $vpc = '';

            foreach ( (array) $this->ec2()->describeAccountAttributes( [ 'AttributeNames' => [ 'default-vpc' ] ] )['AccountAttributes'] as $attribute ) {

                $vpc = (string) ( $attribute['AttributeValues'][0]['AttributeValue'] ?? '' );
            }

            if ( $vpc === '' || $vpc === 'none' ) {

                return sprintf( CoreAPI::t( 'This account has no default VPC in %s. Give three subnets of one VPC, in different availability zones.' ), $this->region );
            }

            $subnets = (array) $this->ec2()->describeSubnets( [ 'Filters' => [
                [ 'Name' => 'vpc-id', 'Values' => [ $vpc ] ], [ 'Name' => 'default-for-az', 'Values' => [ 'true' ] ] ] ] )['Subnets'];

        } else {

            $subnets = (array) $this->ec2()->describeSubnets( [ 'SubnetIds' => self::list( $value ) ] )['Subnets'];
            $vpcs    = array_values( array_unique( array_column( $subnets, 'VpcId' ) ) );

            if ( count( $vpcs ) !== 1 ) {

                return CoreAPI::t( 'The subnets must all be in one VPC.' );
            }

            $vpc = (string) $vpcs[0];
        }

        $by_zone = [];

        foreach ( $subnets as $subnet ) {

            $by_zone[ (string) $subnet['AvailabilityZone'] ] ??= (string) $subnet['SubnetId'];
        }

        ksort( $by_zone );

        if ( count( $by_zone ) < 3 ) {

            return sprintf( CoreAPI::t( 'The subnets are in %d availability zones; a workgroup needs three.' ), count( $by_zone ) );
        }

        $this->found['vpc']     = $vpc;
        $this->found['subnets'] = [];

        if ( $value === 'default' ) {

            foreach ( array_slice( $by_zone, 0, 3, true ) as $zone => $id ) {

                $this->found['subnets'][] = [ 'id' => $id, 'zone' => (string) $zone ];
            }

        } else {

            foreach ( $subnets as $subnet ) {

                $this->found['subnets'][] = [ 'id' => (string) $subnet['SubnetId'], 'zone' => (string) $subnet['AvailabilityZone'] ];
            }
        }

        return '';
    }

    /**
     * Look up the security group: the subnets' VPC's default, or the one
     * given, which must be in that VPC.
     *
     * @param string $value
     * @return string what is wrong, or ''
     */
    private function findGroup( $value ) {

        $vpc = (string) ( $this->found['vpc'] ?? '' );

        $groups = $value === 'default'
            ? (array) $this->ec2()->describeSecurityGroups( [ 'Filters' => [
                [ 'Name' => 'vpc-id', 'Values' => [ $vpc ] ], [ 'Name' => 'group-name', 'Values' => [ 'default' ] ] ] ] )['SecurityGroups']
            : (array) $this->ec2()->describeSecurityGroups( [ 'GroupIds' => [ $value ] ] )['SecurityGroups'];

        $group = $groups[0] ?? null;

        if ( ! $group ) {

            return sprintf( CoreAPI::t( '%s has no default security group.' ), $vpc );
        }

        if ( (string) $group['VpcId'] !== $vpc ) {

            return sprintf( CoreAPI::t( '%1$s is in %2$s, not the subnets\' VPC %3$s.' ), $value, (string) $group['VpcId'], $vpc );
        }

        $this->found['group']      = (string) $group['GroupId'];
        $this->found['group_name'] = (string) ( $group['GroupName'] ?? '' );

        return '';
    }

    /**
     * Wait until the workgroup is available, or WAIT_SECONDS have passed.
     *
     * @param string $name
     * @return string its last status
     */
    private function waitFor( $name ) {

        $sleep  = self::$sleep ?? static function ( $seconds ) { sleep( (int) $seconds ); };
        $status = '';

        for ( $waited = 0; $waited <= self::WAIT_SECONDS; $waited += 15 ) {

            $status = (string) ( $this->serverless()->getWorkgroup( [ 'workgroupName' => $name ] )['workgroup']['status'] ?? '' );

            if ( $status === 'AVAILABLE' ) {

                return $status;
            }

            $sleep( 15 );
        }

        return $status;
    }

    /** @return \Aws\RedshiftServerless\RedshiftServerlessClient */
    private function serverless() {

        $args = Aws::clientArgs( [ 'region' => $this->region, 'version' => '2021-04-21' ] );

        if ( self::$serverless_handler ) {

            $args['handler'] = self::$serverless_handler;
        }

        /** @var \Aws\RedshiftServerless\RedshiftServerlessClient */
        return Aws::client( \Aws\RedshiftServerless\RedshiftServerlessClient::class, $args, $this->region );
    }

    /** @return \Aws\Ec2\Ec2Client */
    private function ec2() {

        $args = Aws::clientArgs( [ 'region' => $this->region, 'version' => '2016-11-15' ] );

        if ( self::$ec2_handler ) {

            $args['handler'] = self::$ec2_handler;
        }

        /** @var \Aws\Ec2\Ec2Client */
        return Aws::client( \Aws\Ec2\Ec2Client::class, $args, $this->region );
    }
}
