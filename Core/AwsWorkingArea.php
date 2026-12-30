<?php
namespace OWA\Core;

/**
 * Setting up a module's folder in the S3 working area: the shared bucket,
 * created if there is none, and a lifecycle rule that deletes the folder's
 * files after the days the module declares (Module::registerAws()).
 *
 * The one place that creates a bucket or writes a lifecycle rule. A module
 * calls setUp() for its own folder from its own setup, such as
 * cmd=redshift-provision; nothing else sets a folder up, and nothing here
 * runs as a side effect of asking Aws::s3Bucket() where the bucket is. The
 * AWS page lists the folders a module has set up (setUps()).
 *
 * OWA'S RULES ONLY. A bucket's lifecycle configuration is one document, and
 * writing it replaces every rule in it, so the rules are read first and only
 * those named for a declared folder (ruleId()) are replaced; any other rule,
 * the administrator's or another tool's, is written back as it was.
 *
 * @phpstan-type SetupResult array{ok: bool, error: string, bucket: string, created: bool, rule: string, at: int}
 */
final class AwsWorkingArea {

    /** What a lifecycle rule OWA writes is named: this, then the folder. */
    const RULE_PREFIX = 'owa:';

    /** How a bucket OWA names itself starts. */
    const NAME_PREFIX = 'owa-';

    /** @var callable|null a test's handler for the S3 client */
    public static $handler;

    /**
     * A name for a new bucket: owa- and 16 random hex digits. Bucket names
     * are global, so it is random rather than derived from the install.
     *
     * @return string
     */
    public static function newBucketName() {

        return self::NAME_PREFIX . bin2hex( random_bytes( 8 ) );
    }

    /**
     * What is wrong with a bucket name, or '' (S3's naming rules).
     *
     * @param string $name
     * @return string
     */
    public static function nameProblem( $name ) {

        $name = (string) $name;

        if ( ! preg_match( '/^[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]$/', $name ) || strpos( $name, '..' ) !== false
             || preg_match( '/^\d+\.\d+\.\d+\.\d+$/', $name ) ) {

            return CoreAPI::t( 'A bucket name is 3 to 63 lower-case letters, digits, dots and hyphens, starting and ending with a letter or digit.' );
        }

        return '';
    }

    /**
     * The lifecycle rule's name for a folder.
     *
     * @param string $module
     * @return string
     */
    public static function ruleId( $module ) {

        return self::RULE_PREFIX . Aws::s3Key( $module, '' );
    }

    /**
     * The lifecycle rule for a module's folder.
     *
     * @param string                                         $module
     * @param array{expire_days: int, description?: string} $folder its declaration (Aws::s3Folders())
     * @return array<string, mixed>
     */
    public static function ruleFor( $module, array $folder ) {

        return [
            'ID'                             => self::ruleId( (string) $module ),
            'Status'                         => 'Enabled',
            'Filter'                         => [ 'Prefix' => Aws::s3Key( (string) $module, '' ) ],
            'Expiration'                     => [ 'Days' => (int) $folder['expire_days'] ],
            'AbortIncompleteMultipartUpload' => [ 'DaysAfterInitiation' => 1 ],
        ];
    }

    /**
     * The bucket's rules with OWA's replaced: every rule not named for one of
     * $ours kept as it was, in its place, then OWA's.
     *
     * @param list<array<string, mixed>> $existing
     * @param list<array<string, mixed>> $ours
     * @return list<array<string, mixed>>
     */
    public static function merge( array $existing, array $ours ) {

        $ids = array_column( $ours, 'ID' );
        $out = [];

        foreach ( $existing as $rule ) {

            if ( ! in_array( $rule['ID'] ?? null, $ids, true ) ) {

                $out[] = $rule;
            }
        }

        return array_merge( $out, $ours );
    }

    /**
     * Set a module's folder up: create the bucket if it does not exist, set
     * it on the AWS page, and write the folder's rule in it. Called by the
     * module's own setup.
     *
     * @param string $module the module whose folder it is, such as redshift
     * @param string $region the bucket's region; the AWS page's when ''
     * @param string $bucket the bucket to use; the module's (Aws::s3Bucket()) when '', and a new name when that is '' too
     * @param bool   $create create the bucket when it does not exist
     * @return SetupResult
     */
    public static function setUp( $module, $region = '', $bucket = '', $create = true ) {

        $module = (string) $module;
        $folder = Aws::s3Folders()[ $module ] ?? null;
        $region = (string) $region !== '' ? (string) $region : (string) Aws::defaultRegion();
        $bucket = (string) $bucket !== '' ? (string) $bucket : Aws::s3Bucket( $module );
        $bucket = $bucket !== '' ? $bucket : self::newBucketName();
        $out    = [ 'ok' => false, 'error' => '', 'bucket' => $bucket, 'created' => false, 'rule' => '', 'at' => time() ];

        if ( $folder === null ) {

            $out['error'] = sprintf( 'Module %s keeps no files in the S3 working area (no s3_folder in its config/aws.php), or is not active.', $module );

            return $out;
        }

        if ( $region === '' ) {

            $out['error'] = 'No AWS region is set: give one, or set it on the AWS page.';

            return self::record( $module, $out );
        }

        if ( ( $problem = self::nameProblem( $bucket ) ) !== '' ) {

            $out['error'] = $problem;

            return self::record( $module, $out );
        }

        try {

            $s3 = self::client( $region );

            if ( ! self::exists( $s3, $bucket ) ) {

                if ( ! $create ) {

                    $out['error'] = sprintf( 'Bucket %s does not exist.', $bucket );

                    return self::record( $module, $out );
                }

                $s3->createBucket( [ 'Bucket' => $bucket ] + ( $region === 'us-east-1' ? []
                    : [ 'CreateBucketConfiguration' => [ 'LocationConstraint' => $region ] ] ) );

                $out['created'] = true;
            }

            self::saveBucket( $module, $bucket, $region );

            $ours     = [ self::ruleFor( $module, $folder ) ];
            $existing = self::rules( $s3, $bucket );
            $merged   = self::merge( $existing, $ours );

            if ( $merged !== $existing ) {

                $s3->putBucketLifecycleConfiguration( [ 'Bucket' => $bucket, 'LifecycleConfiguration' => [ 'Rules' => $merged ] ] );
            }

            $out['rule'] = self::ruleId( $module );

        } catch ( \Throwable $t ) {

            $out['error'] = self::problem( $t, $bucket );

            return self::record( $module, $out );
        }

        $out['ok'] = true;

        return self::record( $module, $out );
    }

    /**
     * Each module's last setUp(), by module.
     *
     * @return array<string, SetupResult>
     */
    public static function setUps() {

        $saved = CoreAPI::getSetting( 'base', 'aws_s3_setup' );

        return is_array( $saved ) ? array_filter( $saved, 'is_array' ) : [];
    }

    /**
     * The folders their module has set up in the bucket each uses now.
     *
     * @return array<string, SetupResult> by module
     */
    public static function setUpFolders() {

        $out = [];

        foreach ( self::setUps() as $module => $setup ) {

            if ( ! empty( $setup['ok'] ) && isset( Aws::s3Folders()[ $module ] )
                && (string) ( $setup['bucket'] ?? '' ) === Aws::s3Bucket( (string) $module ) ) {

                $out[ (string) $module ] = $setup;
            }
        }

        return $out;
    }

    /**
     * The statements the AWS credentials need while the working area is set
     * up. Nothing in IAM.
     *
     * @param string $bucket
     * @return list<array<string, mixed>>
     */
    public static function setupStatements( $bucket ) {

        $arn = sprintf( 'arn:aws:s3:::%s', $bucket !== '' ? $bucket : '<bucket>' );

        return [
            [ 'Sid' => 'OwaCreateWorkingArea', 'Effect' => 'Allow', 'Action' => [ 's3:CreateBucket', 's3:ListBucket' ], 'Resource' => $arn ],
            [ 'Sid' => 'OwaWorkingAreaLifecycle', 'Effect' => 'Allow',
              'Action' => [ 's3:GetLifecycleConfiguration', 's3:PutLifecycleConfiguration' ], 'Resource' => $arn ],
        ];
    }

    /**
     * setupStatements() as a policy.
     *
     * @param string $bucket
     * @return string JSON
     */
    public static function setupPolicy( $bucket ) {

        return (string) json_encode( [ 'Version' => '2012-10-17', 'Statement' => self::setupStatements( $bucket ) ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
    }

    /**
     * Whether the bucket exists and these credentials may use it.
     *
     * @param \Aws\S3\S3Client $s3
     * @param string           $bucket
     * @return bool false when it does not exist
     * @throws \Throwable when it exists and is not this account's to use, or S3 cannot answer
     */
    private static function exists( $s3, $bucket ) {

        try {

            $s3->headBucket( [ 'Bucket' => $bucket ] );

            return true;

        } catch ( \Aws\Exception\AwsException $e ) {

            if ( $e->getStatusCode() === 404 ) {

                return false;
            }

            throw $e;
        }
    }

    /**
     * The bucket's lifecycle rules; none when it has no configuration.
     *
     * @param \Aws\S3\S3Client $s3
     * @param string           $bucket
     * @return list<array<string, mixed>>
     */
    private static function rules( $s3, $bucket ) {

        try {

            $rules = $s3->getBucketLifecycleConfiguration( [ 'Bucket' => $bucket ] )['Rules'] ?? [];

        } catch ( \Aws\Exception\AwsException $e ) {

            if ( $e->getAwsErrorCode() === 'NoSuchLifecycleConfiguration' ) {

                return [];
            }

            throw $e;
        }

        return array_values( (array) $rules );
    }

    /**
     * Set the AWS page to the bucket, and to its region when it names none.
     * A module with a bucket of its own set (Aws::s3Bucket()) leaves the
     * shared one as it is.
     *
     * @param string $module
     * @param string $bucket
     * @param string $region
     * @return void
     */
    private static function saveBucket( $module, $bucket, $region ) {

        $c = CoreAPI::configSingleton();

        if ( Aws::s3Bucket( $module ) === Aws::s3Bucket() && Aws::s3Bucket() !== $bucket ) {

            $c->persistSetting( 'base', 'aws_s3_bucket', $bucket );
        }

        if ( (string) Aws::defaultRegion() === '' ) {

            $c->persistSetting( 'base', 'aws_region', $region );
        }

        $c->save();
    }

    /**
     * Save a module's outcome for the AWS page, and return it.
     *
     * @param string      $module
     * @param SetupResult $out
     * @return SetupResult
     */
    private static function record( $module, array $out ) {

        try {

            $all            = self::setUps();
            $all[ $module ] = $out;

            CoreAPI::persistSetting( 'base', 'aws_s3_setup', $all );
            CoreAPI::configSingleton()->save();

        } catch ( \Throwable $t ) {

            CoreAPI::warning( 'The S3 working area\'s setup could not be saved: ' . $t->getMessage() );
        }

        return $out;
    }

    /**
     * @param string $region
     * @return \Aws\S3\S3Client
     */
    private static function client( $region ) {

        $args = Aws::clientArgs( [ 'region' => $region, 'version' => '2006-03-01' ] );

        if ( self::$handler ) {

            $args['handler'] = self::$handler;
        }

        return Aws::client( \Aws\S3\S3Client::class, $args, $region );
    }

    /**
     * A refused request in the administrator's terms.
     *
     * @param \Throwable $t
     * @param string     $bucket
     * @return string
     */
    private static function problem( \Throwable $t, $bucket ) {

        if ( $t instanceof \Aws\Exception\AwsException ) {

            if ( $t->getStatusCode() === 403 ) {

                return sprintf( 'S3 refused it (%s). Bucket %s may belong to another account, or the credentials lack the setup policy.',
                    (string) ( $t->getAwsErrorCode() ?: 'AccessDenied' ), $bucket );
            }

            if ( $t->getAwsErrorCode() === 'BucketAlreadyExists' ) {

                return sprintf( 'Bucket %s belongs to another account. Choose another name.', $bucket );
            }

            return sprintf( '%s: %s', (string) ( $t->getAwsErrorCode() ?: $t->getStatusCode() ), (string) $t->getAwsErrorMessage() );
        }

        return $t->getMessage();
    }
}
