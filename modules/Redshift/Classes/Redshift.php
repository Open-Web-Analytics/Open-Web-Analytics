<?php

namespace OWA\Module\Redshift\Classes;

use OWA\Core\Aws;
use OWA\Core\CoreAPI;

/**
 * The module's connection, from its settings: where the cubes are, the two
 * logins, and the store each Property gets.
 *
 * TWO LOGINS. Reports read through one (read_*), the build creates, loads and
 * alters through the other (load_*). A login is a Secrets Manager secret; or,
 * on a cluster, a database user given temporary credentials; or, on a
 * workgroup with neither, the IAM identity of the AWS credentials. The build
 * login with nothing set is the reports login.
 *
 * One connection of each per process, and one store per Property, so a build
 * reads each cube's days once (RedshiftStore::builtAt()).
 */
class Redshift {

    /** The module's name, as its settings are stored. */
    const MODULE = 'redshift';

    /** @var callable|null a test's handler for the Data API client */
    public static $handler;

    /** @var callable|null a test's handler for the S3 client */
    public static $s3_handler;

    /** @var array<string, DataApiDb> by login */
    private static $connections = [];

    /** @var array<string, RedshiftStore> by Property */
    private static $stores = [];

    /** @var array<string, true> Properties whose fallback to MySQL has been logged, this process */
    private static $logged = [];

    /**
     * Whether a Property's cube is kept in Redshift: its own choice, else the install's.
     *
     * @param int|string $property_id
     * @return bool
     */
    public static function activeFor( $property_id ) {

        return (bool) CoreAPI::getSetting( self::MODULE, 'cube_active', 'property', (string) $property_id );
    }

    /**
     * The `cube_stores` filter: Redshift among the stores a cube can be kept in.
     *
     * @param array<string, mixed> $types
     * @return array<string, mixed>
     */
    public static function cubeStores( $types ) {

        $types = is_array( $types ) ? $types : [];

        $types['redshift'] = [
            'label'  => CoreAPI::t( 'Amazon Redshift' ),
            'active' => [ self::class, 'activeFor' ],
            'store'  => [ self::class, 'reachableStore' ],
            'page'   => 'redshift.optionsRedshift',
        ];

        return $types;
    }

    /**
     * A Property's RedshiftStore, or null while the connection is incomplete:
     * logged once for a Property kept in Redshift.
     *
     * @param int|string $property_id
     * @return RedshiftStore|null
     */
    public static function reachableStore( $property_id ) {

        $property_id = (string) $property_id;
        $problem     = self::problem();

        if ( $problem !== '' ) {

            if ( ! isset( self::$logged[ $property_id ] ) && self::activeFor( $property_id ) ) {

                self::$logged[ $property_id ] = true;

                CoreAPI::error( sprintf( 'Property %s is kept in Redshift, but %s Nothing is written to or read from Redshift for it meanwhile.',
                    $property_id, $problem ) );
            }

            return null;
        }

        return self::store( $property_id );
    }

    /**
     * @param string $property_id
     * @return RedshiftStore
     */
    public static function store( $property_id ) {

        if ( ! isset( self::$stores[ $property_id ] ) ) {

            self::$stores[ $property_id ] = new RedshiftStore( $property_id, self::connection( 'read' ),
                self::connection( 'load' ), self::setting( 'copy_role_arn' ), self::$s3_handler );
        }

        return self::$stores[ $property_id ];
    }

    /**
     * The connection a login makes.
     *
     * @param string $login read or load
     * @return DataApiDb
     */
    public static function connection( $login ) {

        $login = $login === 'load' ? 'load' : 'read';

        if ( ! isset( self::$connections[ $login ] ) ) {

            self::$connections[ $login ] = new DataApiDb( self::target( $login ), self::$handler );
        }

        return self::$connections[ $login ];
    }

    /**
     * What a DataApiDb is given for a login.
     *
     * @param string $login read or load
     * @return array{workgroup?: string, cluster?: string, database: string, secret_arn?: string, db_user?: string, region?: string}
     */
    public static function target( $login ) {

        $secret = self::setting( 'read_secret_arn' );
        $user   = self::setting( 'read_db_user' );

        if ( $login === 'load' && ( self::setting( 'load_secret_arn' ) !== '' || self::setting( 'load_db_user' ) !== '' ) ) {

            $secret = self::setting( 'load_secret_arn' );
            $user   = self::setting( 'load_db_user' );
        }

        $target = [ 'database' => self::setting( 'database' ), 'region' => self::region() ];

        foreach ( [ 'workgroup' => self::setting( 'workgroup' ), 'cluster' => self::setting( 'cluster' ),
                'secret_arn' => $secret, 'db_user' => $user ] as $key => $value ) {

            if ( $value !== '' ) {

                $target[ $key ] = $value;
            }
        }

        return $target;
    }

    /** @return string the module's region, else the AWS page's */
    public static function region() {

        return self::setting( 'region' ) ?: (string) Aws::defaultRegion();
    }

    /**
     * What keeps the connection from being made, as a sentence, or ''.
     *
     * @return string
     */
    public static function problem() {

        $workgroup = self::setting( 'workgroup' );
        $cluster   = self::setting( 'cluster' );

        if ( $workgroup === '' && $cluster === '' ) {

            return 'no workgroup or cluster is set on the Redshift page.';
        }

        if ( $workgroup !== '' && $cluster !== '' ) {

            return 'both a workgroup and a cluster are set on the Redshift page; set one.';
        }

        if ( self::setting( 'database' ) === '' ) {

            return 'no database is set on the Redshift page.';
        }

        if ( self::region() === '' ) {

            return 'no region is set, on the Redshift page or the AWS page.';
        }

        if ( $cluster !== '' ) {

            foreach ( [ 'read' => 'reports', 'load' => 'build' ] as $login => $name ) {

                $target = self::target( $login );

                if ( empty( $target['secret_arn'] ) && empty( $target['db_user'] ) ) {

                    return sprintf( 'a cluster needs a %s login secret or database user.', $name );
                }
            }
        }

        return '';
    }

    /** @return string 'copy' or 'insert': how a span is loaded now */
    public static function loadMethod() {

        return Aws::s3Bucket() !== '' && self::setting( 'copy_role_arn' ) !== '' ? 'copy' : 'insert';
    }

    /**
     * The IAM policy the AWS credentials need for the Data API, with what is
     * known filled in and the rest as <placeholders>.
     *
     * @return string JSON
     */
    public static function dataApiPolicy() {

        $region    = self::region() ?: '<region>';
        $account   = self::accountId() ?: '<account-id>';
        $workgroup = self::setting( 'workgroup' );
        $cluster   = self::setting( 'cluster' );
        $database  = self::setting( 'database' ) ?: '<database>';
        $where     = $cluster !== ''
            ? sprintf( 'arn:aws:redshift:%s:%s:cluster:%s', $region, $account, $cluster )
            : sprintf( 'arn:aws:redshift-serverless:%s:%s:workgroup/<workgroup-id>', $region, $account );

        $statements = [
            [ 'Sid' => 'OwaRunStatements', 'Effect' => 'Allow',
              'Action' => [ 'redshift-data:ExecuteStatement', 'redshift-data:BatchExecuteStatement' ], 'Resource' => $where ],
            [ 'Sid' => 'OwaReadOwnStatements', 'Effect' => 'Allow',
              'Action' => [ 'redshift-data:DescribeStatement', 'redshift-data:GetStatementResult', 'redshift-data:CancelStatement' ],
              'Resource' => '*',
              'Condition' => [ 'StringEquals' => [ 'redshift-data:statement-owner-iam-userid' => '${aws:userid}' ] ] ],
        ];

        $secrets = array_values( array_unique( array_filter( [ self::setting( 'read_secret_arn' ), self::setting( 'load_secret_arn' ) ] ) ) );
        $users   = array_values( array_unique( array_filter( [ self::target( 'read' )['db_user'] ?? '', self::target( 'load' )['db_user'] ?? '' ] ) ) );

        if ( $secrets ) {

            $statements[] = [ 'Sid' => 'OwaLoginSecrets', 'Effect' => 'Allow', 'Action' => 'secretsmanager:GetSecretValue',
                'Resource' => count( $secrets ) === 1 ? $secrets[0] : $secrets ];
        }

        if ( $cluster !== '' && $users ) {

            $resources = array_map( fn ( $user ) => sprintf( 'arn:aws:redshift:%s:%s:dbuser:%s/%s', $region, $account, $cluster, $user ), $users );
            $resources[] = sprintf( 'arn:aws:redshift:%s:%s:dbname:%s/%s', $region, $account, $cluster, $database );

            $statements[] = [ 'Sid' => 'OwaClusterLogin', 'Effect' => 'Allow', 'Action' => 'redshift:GetClusterCredentials',
                'Resource' => $resources ];
        }

        $iam = $workgroup !== '' && ( empty( self::target( 'read' )['secret_arn'] ) || empty( self::target( 'load' )['secret_arn'] ) );

        if ( $iam ) {

            $statements[] = [ 'Sid' => 'OwaWorkgroupLogin', 'Effect' => 'Allow', 'Action' => 'redshift-serverless:GetCredentials',
                'Resource' => $where ];
        }

        return self::json( [ 'Version' => '2012-10-17', 'Statement' => $statements ] );
    }

    /**
     * What the COPY role may do: read the build's files.
     *
     * @return string JSON, or '' without a bucket
     */
    public static function copyRolePolicy() {

        $bucket = Aws::s3Bucket();

        if ( $bucket === '' ) {

            return '';
        }

        $folder = Aws::s3Key( RedshiftStore::S3_MODULE, '' );

        return self::json( [ 'Version' => '2012-10-17', 'Statement' => [
            [ 'Sid' => 'OwaReadBuildFiles', 'Effect' => 'Allow', 'Action' => 's3:GetObject',
              'Resource' => sprintf( 'arn:aws:s3:::%s/%s*', $bucket, $folder ) ],
            [ 'Sid' => 'OwaListBuildFiles', 'Effect' => 'Allow', 'Action' => 's3:ListBucket',
              'Resource' => sprintf( 'arn:aws:s3:::%s', $bucket ),
              'Condition' => [ 'StringLike' => [ 's3:prefix' => $folder . '*' ] ] ],
        ] ] );
    }

    /**
     * Who may take the COPY role: Redshift.
     *
     * @return string JSON
     */
    public static function copyRoleTrust() {

        return self::json( [ 'Version' => '2012-10-17', 'Statement' => [
            [ 'Effect' => 'Allow', 'Principal' => [ 'Service' => [ 'redshift.amazonaws.com', 'redshift-serverless.amazonaws.com' ] ],
              'Action' => 'sts:AssumeRole' ],
        ] ] );
    }

    /**
     * Forget the connections and stores, as a test that changes the settings needs.
     *
     * @return void
     */
    public static function forget() {

        self::$connections = [];
        self::$stores      = [];
        self::$logged      = [];
    }

    /**
     * @param string $name
     * @return string
     */
    public static function setting( $name ) {

        return trim( (string) CoreAPI::getSetting( self::MODULE, $name ) );
    }

    /** @return string the account an ARN in the settings names, or '' */
    private static function accountId() {

        foreach ( [ 'read_secret_arn', 'load_secret_arn', 'copy_role_arn' ] as $name ) {

            if ( preg_match( '/^arn:[^:]+:[^:]+:[^:]*:(\d{12}):/', self::setting( $name ), $m ) ) {

                return $m[1];
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $policy
     * @return string
     */
    private static function json( array $policy ) {

        return (string) json_encode( $policy, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
    }
}
