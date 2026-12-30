<?php

namespace OWA\Module\Redshift\Classes;

use OWA\Core\Aws;
use OWA\Core\CoreAPI;

/**
 * The module's connection, from its settings: where the cubes are, the
 * login, and the store each Property gets.
 *
 * ONE LOGIN, for builds and reports: a Secrets Manager secret; or, on a
 * cluster, a database user given temporary credentials; or, on a workgroup
 * with neither, the IAM identity of the AWS credentials.
 *
 * One connection per process, and one store per Property, so a build reads
 * each cube's days once (RedshiftStore::builtAt()).
 */
class Redshift {

    /** The module's name, as its settings are stored. */
    const MODULE = 'redshift';

    /** @var callable|null a test's handler for the Data API client */
    public static $handler;

    /** @var callable|null a test's handler for the S3 client */
    public static $s3_handler;

    /** @var DataApiDb|null OWA's one login */
    private static $connection = null;

    /** @var array<string, RedshiftStore> by Property */
    private static $stores = [];

    /** @var array<string, true> Properties whose fallback to MySQL has been logged, this process */
    private static $logged = [];

    /**
     * Whether a Property has a Redshift reporting store: its own choice, else the install's.
     *
     * @param int|string $property_id
     * @return bool
     */
    public static function activeFor( $property_id ) {

        return (bool) CoreAPI::getSetting( self::MODULE, 'cube_active', 'property', (string) $property_id );
    }

    /**
     * The `cube_stores` filter: Redshift among the reporting stores a Property can have.
     *
     * @param array<string, mixed> $types
     * @return array<string, mixed>
     */
    public static function cubeStores( $types ) {

        $types = is_array( $types ) ? $types : [];

        $types['redshift'] = [
            'label'   => CoreAPI::t( 'Amazon Redshift' ),
            'active'  => [ self::class, 'activeFor' ],
            'store'   => [ self::class, 'reachableStore' ],
            'page'    => 'redshift.optionsRedshift',
            'setting' => self::MODULE . '.cube_active',
        ];

        return $types;
    }

    /**
     * A Property's RedshiftStore, or null while the connection is incomplete:
     * logged once for a Property with a Redshift reporting store.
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

                CoreAPI::error( sprintf( 'Property %s has a Redshift reporting store, but %s Nothing is written to or read from Redshift for it meanwhile.',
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

            self::$stores[ $property_id ] = new RedshiftStore( $property_id, self::connection(), self::$s3_handler );
        }

        return self::$stores[ $property_id ];
    }

    /**
     * The connection OWA's one login makes, for builds and reports.
     *
     * @return DataApiDb
     */
    public static function connection() {

        if ( ! self::$connection ) {

            self::$connection = new DataApiDb( self::target(), self::$handler );
        }

        return self::$connection;
    }

    /**
     * What a DataApiDb is given for OWA's login.
     *
     * @return array{workgroup?: string, cluster?: string, database: string, secret_arn?: string, db_user?: string, region?: string}
     */
    public static function target() {

        $target = [ 'database' => self::setting( 'database' ), 'region' => self::region() ];

        foreach ( [ 'workgroup' => self::setting( 'workgroup' ), 'cluster' => self::setting( 'cluster' ),
                'secret_arn' => self::setting( 'secret_arn' ), 'db_user' => self::setting( 'db_user' ) ] as $key => $value ) {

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

        if ( $cluster !== '' && self::setting( 'secret_arn' ) === '' && self::setting( 'db_user' ) === '' ) {

            return 'a cluster needs a login secret or a database user.';
        }

        return '';
    }

    /**
     * The IAM policy the AWS credentials need: the Data API, the login, and
     * writing the build's files to owa/redshift/ in the bucket, COPY reading
     * them, and deleting them.
     * What is known is filled in, the rest as <placeholders>.
     *
     * @param string $workgroup_arn the workgroup's ARN, when it is known
     * @return string JSON
     */
    public static function dataApiPolicy( $workgroup_arn = '' ) {

        $target = [ 'region' => self::region() ];

        foreach ( [ 'workgroup', 'cluster', 'database', 'secret_arn', 'db_user' ] as $name ) {

            $target[ $name ] = self::setting( $name );
        }

        return self::policyFor( $target, Aws::s3Bucket( RedshiftStore::S3_MODULE ), $workgroup_arn );
    }

    /**
     * dataApiPolicy() for a connection that may not be saved yet.
     *
     * @param array{workgroup?: string, cluster?: string, database?: string, region?: string, secret_arn?: string, db_user?: string} $target
     * @param string $bucket        the bucket COPY loads from; '' for a placeholder
     * @param string $workgroup_arn the workgroup's ARN, when it is known
     * @return string JSON
     */
    public static function policyFor( array $target, $bucket, $workgroup_arn = '' ) {

        $get       = static fn ( $name ) => trim( (string) ( $target[ $name ] ?? '' ) );
        $secret    = $get( 'secret_arn' );
        $user      = $get( 'db_user' );
        $workgroup = $get( 'workgroup' );
        $cluster   = $get( 'cluster' );
        $region    = $get( 'region' ) ?: '<region>';
        $account   = preg_match( '/^arn:[^:]+:[^:]+:[^:]*:(\d{12}):/', $secret, $m ) ? $m[1] : '<account-id>';
        $database  = $get( 'database' ) ?: '<database>';
        $where     = $cluster !== ''
            ? sprintf( 'arn:aws:redshift:%s:%s:cluster:%s', $region, $account, $cluster )
            : ( $workgroup_arn !== '' ? (string) $workgroup_arn : sprintf( 'arn:aws:redshift-serverless:%s:%s:workgroup/<workgroup-id>', $region, $account ) );

        $statements = [
            [ 'Sid' => 'OwaRunStatements', 'Effect' => 'Allow',
              'Action' => [ 'redshift-data:ExecuteStatement', 'redshift-data:BatchExecuteStatement' ], 'Resource' => $where ],
            [ 'Sid' => 'OwaReadOwnStatements', 'Effect' => 'Allow',
              'Action' => [ 'redshift-data:DescribeStatement', 'redshift-data:GetStatementResult', 'redshift-data:CancelStatement' ],
              'Resource' => '*',
              'Condition' => [ 'StringEquals' => [ 'redshift-data:statement-owner-iam-userid' => '${aws:userid}' ] ] ],
        ];

        if ( $secret !== '' ) {

            $statements[] = [ 'Sid' => 'OwaLoginSecret', 'Effect' => 'Allow', 'Action' => 'secretsmanager:GetSecretValue',
                'Resource' => $secret ];
        }

        if ( $cluster !== '' && $secret === '' && $user !== '' ) {

            $statements[] = [ 'Sid' => 'OwaClusterLogin', 'Effect' => 'Allow', 'Action' => 'redshift:GetClusterCredentials',
                'Resource' => [ sprintf( 'arn:aws:redshift:%s:%s:dbuser:%s/%s', $region, $account, $cluster, $user ),
                    sprintf( 'arn:aws:redshift:%s:%s:dbname:%s/%s', $region, $account, $cluster, $database ) ] ];
        }

        if ( $workgroup !== '' && $secret === '' ) {

            $statements[] = [ 'Sid' => 'OwaWorkgroupLogin', 'Effect' => 'Allow', 'Action' => 'redshift-serverless:GetCredentials',
                'Resource' => $where ];
        }

        $statements[] = [ 'Sid' => 'OwaBuildFiles', 'Effect' => 'Allow', 'Action' => [ 's3:PutObject', 's3:GetObject', 's3:DeleteObject' ],
            'Resource' => sprintf( 'arn:aws:s3:::%s/%s*', (string) $bucket !== '' ? (string) $bucket : '<bucket>',
                Aws::s3Key( RedshiftStore::S3_MODULE, '' ) ) ];

        return self::json( [ 'Version' => '2012-10-17', 'Statement' => $statements ] );
    }

    /**
     * Forget the connections and stores, as a test that changes the settings needs.
     *
     * @return void
     */
    public static function forget() {

        self::$connection  = null;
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

    /**
     * @param array<string, mixed> $policy
     * @return string
     */
    private static function json( array $policy ) {

        return (string) json_encode( $policy, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
    }
}
