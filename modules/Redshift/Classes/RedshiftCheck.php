<?php

namespace OWA\Module\Redshift\Classes;

use OWA\Core\Aws;
use OWA\Core\AwsWorkingArea;
use OWA\Core\CoreAPI;

/**
 * The Redshift page's readiness check: what a build and a report do, done
 * once on a scratch table and a scratch file, each step kept with what it
 * needs when it fails.
 *
 *   settings     the connection settings are complete (Redshift::problem())
 *   reports      the reports login runs a statement through the Data API
 *   collation    the database compares text without regard to case
 *   s3_folder    the S3 working folder owa/redshift/ is set up
 *                (cmd=redshift-setup-storage, AwsWorkingArea::setUp())
 *   s3_files     OWA writes a file there and deletes it
 *   build        the build login creates a table
 *   load         the build login loads a row into it: by COPY from the file,
 *                read with OWA's own credentials (CopyAccess), or by INSERT
 *                when there is no bucket
 *   read_back    the reports login reads the row back
 *
 * A step that cannot run because an earlier one failed is not run (null).
 * Ready when every step passed. Run by the scheduler (cmd=redshift-check),
 * with the credentials a build uses. It wakes a Serverless workgroup, so it
 * runs only when asked for.
 *
 * @phpstan-type Step array{ok: bool|null, detail: string}
 * @phpstan-type Result array{ok: bool, error: string|null, load: string, at: int, steps: array<string, Step>}
 */
class RedshiftCheck {

    /** The scratch table's name before its random part. */
    const TABLE = 'owa_redshift_check_';

    /** The steps, in the order they run. */
    const STEPS = [ 'settings', 'reports', 'collation', 's3_folder', 's3_files', 'build', 'load', 'read_back' ];

    /**
     * What the page calls each step.
     *
     * @return array<string, string>
     */
    public static function labels() {

        return [
            'settings'  => CoreAPI::t( 'Connection settings are complete' ),
            'reports'   => CoreAPI::t( 'The reports login runs statements' ),
            'collation' => CoreAPI::t( 'The database compares text without regard to case' ),
            's3_folder' => CoreAPI::t( 'The S3 working folder is set up' ),
            's3_files'  => CoreAPI::t( 'OWA writes and deletes files in it' ),
            'build'     => CoreAPI::t( 'The build login creates tables' ),
            'load'      => CoreAPI::t( 'The build login loads a day' ),
            'read_back' => CoreAPI::t( 'The reports login reads what the build creates' ),
        ];
    }

    /**
     * Check, and keep the outcome for the page.
     *
     * @return Result
     */
    public static function run() {

        $result = self::check();

        try {

            CoreAPI::persistSetting( Redshift::MODULE, 'check', $result );
            CoreAPI::configSingleton()->save();

        } catch ( \Throwable $t ) {

            CoreAPI::warning( 'The Redshift readiness check could not be saved: ' . $t->getMessage() );
        }

        return $result;
    }

    /**
     * @return Result
     */
    public static function check() {

        $bucket = Aws::s3Bucket( RedshiftStore::S3_MODULE );
        $steps  = array_fill_keys( self::STEPS, [ 'ok' => null, 'detail' => '' ] );
        $done   = function () use ( &$steps, $bucket ) {

            return self::result( $steps, $bucket !== '' ? 'copy' : 'insert' );
        };

        $problem = Redshift::problem();

        if ( $problem !== '' ) {

            $steps['settings'] = self::failed( ucfirst( $problem ) );

            return $done();
        }

        $steps['settings'] = self::passed();

        $read = Redshift::connection( 'read' );
        $load = Redshift::connection( 'load' );
        $row  = $read->get_row( 'SELECT DB_COLLATION() AS collation' );

        if ( ! is_array( $row ) ) {

            $steps['reports'] = self::failed( sprintf( 'The reports login could not run a statement: %s The AWS credentials need the policy on this page.',
                self::sentence( $read->lastQueryError() ) ) );

            return $done();
        }

        $steps['reports']   = self::passed();
        $steps['collation'] = strtolower( (string) ( $row['collation'] ?? '' ) ) === 'case_insensitive'
            ? self::passed()
            : self::failed( sprintf( 'The database %s tells text apart by case. Create it with COLLATE CASE_INSENSITIVE, '
                . 'so reports group and filter text as they do from MySQL.', Redshift::setting( 'database' ) ) );

        $table = self::TABLE . bin2hex( random_bytes( 6 ) );
        $file  = null;

        if ( $bucket === '' ) {

            $steps['s3_folder'] = self::failed( 'No S3 bucket is set for Redshift\'s working files. Run cli.php cmd=redshift-setup-storage, '
                . 'which creates one and sets up owa/redshift/ in it.' );

        } else {

            $steps['s3_folder'] = isset( AwsWorkingArea::setUpFolders()[ RedshiftStore::S3_MODULE ] )
                ? self::passed()
                : self::failed( sprintf( 'The folder %s in the bucket %s is not set up, so nothing deletes the files a build leaves there. '
                    . 'Run cli.php cmd=redshift-setup-storage.', Aws::s3Key( RedshiftStore::S3_MODULE, '' ), $bucket ) );

            [ $steps['s3_files'], $file ] = self::putFile( $bucket, $table );
        }

        if ( ! $load->query( sprintf( 'CREATE TABLE %s (n INTEGER)', $table ) ) ) {

            $steps['build'] = self::failed( sprintf( 'The build login could not create a table: %s', self::sentence( $load->lastQueryError() ) ) );

            self::deleteFile( $steps, $file );

            return $done();
        }

        $steps['build'] = self::passed();

        try {

            if ( $bucket === '' ) {

                $steps['load'] = $load->query( sprintf( 'INSERT INTO %s (n) VALUES (1)', $table ) )
                    ? self::passed()
                    : self::failed( sprintf( 'The build login could not insert a row: %s', self::sentence( $load->lastQueryError() ) ) );

            } elseif ( $file ) {

                $steps['load'] = self::copyInto( $load, $table, $file );
            }

            if ( $steps['load']['ok'] ) {

                $steps['read_back'] = self::readBack( $read, $table );
            }

        } finally {

            self::deleteFile( $steps, $file );

            if ( ! $load->query( sprintf( 'DROP TABLE IF EXISTS %s', $table ) ) ) {

                CoreAPI::notice( sprintf( 'Redshift check: dropping %s failed: %s', $table, $load->lastQueryError() ) );
            }
        }

        return $done();
    }

    /**
     * The outcome: ready when every step passed; the first failure as the error.
     *
     * @param array<string, Step> $steps
     * @param string              $load
     * @return Result
     */
    private static function result( array $steps, $load ) {

        $error = null;

        foreach ( $steps as $step ) {

            if ( $step['ok'] === false ) {

                $error = $step['detail'];

                break;
            }
        }

        $ok = $error === null && ! in_array( null, array_column( $steps, 'ok' ), true );

        return [ 'ok' => $ok, 'error' => $error, 'load' => $load, 'at' => time(), 'steps' => $steps ];
    }

    /** @return Step */
    private static function passed() {

        return [ 'ok' => true, 'detail' => '' ];
    }

    /**
     * @param string $what what is wrong and what to do
     * @return Step
     */
    private static function failed( $what ) {

        return [ 'ok' => false, 'detail' => (string) $what ];
    }

    /**
     * An error as a sentence: ends with a full stop.
     *
     * @param string|null $error
     * @return string
     */
    private static function sentence( $error ) {

        $error = rtrim( trim( (string) $error ), '.' );

        return ( $error !== '' ? $error : 'no error was given' ) . '.';
    }

    /**
     * The S3 client the build uploads with.
     *
     * @return \Aws\S3\S3Client
     */
    private static function s3() {

        $region = (string) Aws::defaultRegion();
        $args   = Aws::clientArgs( [ 'region' => $region, 'version' => '2006-03-01' ] );

        if ( Redshift::$s3_handler ) {

            $args['handler'] = Redshift::$s3_handler;
        }

        /** @var \Aws\S3\S3Client */
        return Aws::client( \Aws\S3\S3Client::class, $args, $region );
    }

    /**
     * Upload a one-row file for COPY.
     *
     * @param string $bucket
     * @param string $table
     * @return array{0: Step, 1: array{bucket: string, key: string}|null} the step, and the file when it was written
     */
    private static function putFile( $bucket, $table ) {

        $key = Aws::s3Key( RedshiftStore::S3_MODULE, sprintf( 'check/%s.json.gz', $table ) );

        try {

            self::s3()->putObject( [ 'Bucket' => $bucket, 'Key' => $key, 'Body' => (string) gzencode( "{\"n\":\"1\"}\n" ) ] );

        } catch ( \Throwable $t ) {

            return [ self::failed( sprintf( 'OWA could not write s3://%s/%s: %s The AWS credentials need s3:PutObject and s3:DeleteObject there, '
                . 'as the policy on this page grants.', $bucket, $key, self::sentence( self::awsError( $t ) ) ) ), null ];
        }

        return [ self::passed(), [ 'bucket' => $bucket, 'key' => $key ] ];
    }

    /**
     * Delete the file, and fail s3_files if it cannot be.
     *
     * @param array<string, Step>                         $steps
     * @param array{bucket: string, key: string}|null $file
     * @return void
     */
    private static function deleteFile( array &$steps, $file ) {

        if ( ! $file ) {

            return;
        }

        try {

            self::s3()->deleteObject( [ 'Bucket' => $file['bucket'], 'Key' => $file['key'] ] );

        } catch ( \Throwable $t ) {

            $steps['s3_files'] = self::failed( sprintf( 'OWA wrote s3://%s/%s but could not delete it: %s The AWS credentials need s3:DeleteObject there, '
                . 'as the policy on this page grants.', $file['bucket'], $file['key'], self::sentence( self::awsError( $t ) ) ) );
        }
    }

    /**
     * COPY the file into the table, with OWA's own credentials.
     *
     * @param DataApiDb                          $load
     * @param string                             $table
     * @param array{bucket: string, key: string} $file
     * @return Step
     */
    private static function copyInto( DataApiDb $load, $table, array $file ) {

        $from = sprintf( 's3://%s/%s', $file['bucket'], $file['key'] );

        try {

            $access = CopyAccess::clause( self::s3(), [ $load->dialect(), 'literal' ] );

        } catch ( \Throwable $t ) {

            return self::failed( sprintf( 'No credentials for COPY to read S3 with: %s', self::sentence( $t->getMessage() ) ) );
        }

        return $load->query( sprintf( "COPY %s (n) FROM %s %s FORMAT AS JSON 'auto' GZIP", $table, $load->dialect()->literal( $from ), $access ) )
            ? self::passed()
            : self::failed( sprintf( 'Redshift could not load %s by COPY: %s The AWS credentials need s3:GetObject there, as the policy on this page grants.',
                $from, self::sentence( $load->lastQueryError() ) ) );
    }

    /**
     * The reports login reads back the row the build loaded.
     *
     * @param DataApiDb $read
     * @param string    $table
     * @return Step
     */
    private static function readBack( DataApiDb $read, $table ) {

        $row = $read->get_row( sprintf( 'SELECT COUNT(*) AS n FROM %s', $table ) );

        if ( ! is_array( $row ) ) {

            return self::failed( sprintf( 'The reports login cannot read the tables the build login creates (%s). '
                . 'Grant it SELECT on them, for those to come too: ALTER DEFAULT PRIVILEGES FOR USER <build user> '
                . 'IN SCHEMA <schema> GRANT SELECT ON TABLES TO <reports user>.', rtrim( (string) $read->lastQueryError(), '.' ) ) );
        }

        return (int) ( $row['n'] ?? 0 ) === 1
            ? self::passed()
            : self::failed( sprintf( 'A row was loaded but %d came back.', (int) ( $row['n'] ?? 0 ) ) );
    }

    /**
     * An AWS error as its code and message, for a step's detail.
     *
     * @param \Throwable $t
     * @return string
     */
    private static function awsError( \Throwable $t ) {

        if ( $t instanceof \Aws\Exception\AwsException && $t->getAwsErrorCode() ) {

            return sprintf( '%s: %s', $t->getAwsErrorCode(), (string) ( $t->getAwsErrorMessage() ?: $t->getMessage() ) );
        }

        return $t->getMessage();
    }
}
