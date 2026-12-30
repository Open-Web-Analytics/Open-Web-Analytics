<?php

namespace OWA\Module\Redshift\Classes;

use OWA\Core\Aws;
use OWA\Core\CoreAPI;

/**
 * The Redshift page's access check: whether the configuration and the AWS
 * credentials reach Redshift as a build and a report do, done once on a
 * scratch table and a scratch file, each step kept with what it needs when
 * it fails. Creating Redshift is cmd=redshift-provision's, not this.
 *
 *   settings     the connection settings are complete (Redshift::problem())
 *   login        OWA's login runs a statement through the Data API
 *   collation    the database compares text without regard to case
 *   s3_files     OWA writes a file under owa/redshift/ in the bucket and
 *                deletes it. Only with a bucket: without one there is no S3
 *                step, and days are loaded by INSERT
 *   create       the login creates a table
 *   load         the login loads a row into it, by COPY from the file read
 *                with OWA's own credentials (CopyAccess) or by INSERT when
 *                there is no bucket, and reads it back
 *
 * A step that cannot run because an earlier one failed is not run (null).
 * Access is good when every step passed. Run by the scheduler (cmd=redshift-check),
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
    const STEPS = [ 'settings', 'login', 'collation', 's3_files', 'create', 'load' ];

    /**
     * What the page calls each step.
     *
     * @return array<string, string>
     */
    public static function labels() {

        return [
            'settings'  => CoreAPI::t( 'Connection settings are complete' ),
            'login'     => CoreAPI::t( 'OWA logs in to the database' ),
            'collation' => CoreAPI::t( 'The database compares text without regard to case' ),
            's3_files'  => CoreAPI::t( 'OWA writes and deletes files in the S3 bucket' ),
            'create'    => CoreAPI::t( 'OWA creates tables' ),
            'load'      => CoreAPI::t( 'OWA loads a day and reads it back' ),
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

            CoreAPI::warning( 'The Redshift access check could not be saved: ' . $t->getMessage() );
        }

        return $result;
    }

    /**
     * @return Result
     */
    public static function check() {

        $bucket = Aws::s3Bucket( RedshiftStore::S3_MODULE );
        $steps  = array_fill_keys( self::STEPS, [ 'ok' => null, 'detail' => '' ] );

        if ( $bucket === '' ) {

            unset( $steps['s3_files'] );
        }

        $done = function () use ( &$steps, $bucket ) {

            return self::result( $steps, $bucket !== '' ? 'copy' : 'insert' );
        };

        $problem = Redshift::problem();

        if ( $problem !== '' ) {

            $steps['settings'] = self::failed( ucfirst( $problem ) );

            return $done();
        }

        $steps['settings'] = self::passed();

        $db  = Redshift::connection();
        $row = $db->get_row( 'SELECT DB_COLLATION() AS collation' );

        if ( ! is_array( $row ) ) {

            $steps['login'] = self::failed( sprintf( 'OWA could not run a statement: %s The AWS credentials need the policy on this page.',
                self::sentence( $db->lastQueryError() ) ) );

            return $done();
        }

        $steps['login']     = self::passed();
        $steps['collation'] = strtolower( (string) ( $row['collation'] ?? '' ) ) === 'case_insensitive'
            ? self::passed()
            : self::failed( sprintf( 'The database %s tells text apart by case. Create it with COLLATE CASE_INSENSITIVE, '
                . 'so reports group and filter text as they do from MySQL.', Redshift::setting( 'database' ) ) );

        $table = self::TABLE . bin2hex( random_bytes( 6 ) );
        $file  = null;

        if ( $bucket !== '' ) {

            [ $steps['s3_files'], $file ] = self::putFile( $bucket, $table );
        }

        if ( ! $db->query( sprintf( 'CREATE TABLE %s (n INTEGER)', $table ) ) ) {

            $steps['create'] = self::failed( sprintf( 'OWA could not create a table: %s', self::sentence( $db->lastQueryError() ) ) );

            self::deleteFile( $steps, $file );

            return $done();
        }

        $steps['create'] = self::passed();

        try {

            if ( $bucket === '' ) {

                $steps['load'] = $db->query( sprintf( 'INSERT INTO %s (n) VALUES (1)', $table ) )
                    ? self::passed()
                    : self::failed( sprintf( 'OWA could not insert a row: %s', self::sentence( $db->lastQueryError() ) ) );

            } elseif ( $file ) {

                $steps['load'] = self::copyInto( $db, $table, $file );
            }

            if ( $steps['load']['ok'] ) {

                $steps['load'] = self::readBack( $db, $table );
            }

        } finally {

            self::deleteFile( $steps, $file );

            if ( ! $db->query( sprintf( 'DROP TABLE IF EXISTS %s', $table ) ) ) {

                CoreAPI::notice( sprintf( 'Redshift check: dropping %s failed: %s', $table, $db->lastQueryError() ) );
            }
        }

        return $done();
    }

    /**
     * The outcome: good when every step passed; the first failure as the error.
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
     * @param DataApiDb                          $db
     * @param string                             $table
     * @param array{bucket: string, key: string} $file
     * @return Step
     */
    private static function copyInto( DataApiDb $db, $table, array $file ) {

        $from = sprintf( 's3://%s/%s', $file['bucket'], $file['key'] );

        try {

            $access = CopyAccess::clause( self::s3(), [ $db->dialect(), 'literal' ] );

        } catch ( \Throwable $t ) {

            return self::failed( sprintf( 'No credentials for COPY to read S3 with: %s', self::sentence( $t->getMessage() ) ) );
        }

        return $db->query( sprintf( "COPY %s (n) FROM %s %s FORMAT AS JSON 'auto' GZIP", $table, $db->dialect()->literal( $from ), $access ) )
            ? self::passed()
            : self::failed( sprintf( 'Redshift could not load %s by COPY: %s The AWS credentials need s3:GetObject there, as the policy on this page grants.',
                $from, self::sentence( $db->lastQueryError() ) ) );
    }

    /**
     * Read back the row just loaded.
     *
     * @param DataApiDb $db
     * @param string    $table
     * @return Step
     */
    private static function readBack( DataApiDb $db, $table ) {

        $row = $db->get_row( sprintf( 'SELECT COUNT(*) AS n FROM %s', $table ) );

        if ( ! is_array( $row ) ) {

            return self::failed( sprintf( 'OWA loaded a row but could not read it back: %s', self::sentence( $db->lastQueryError() ) ) );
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
