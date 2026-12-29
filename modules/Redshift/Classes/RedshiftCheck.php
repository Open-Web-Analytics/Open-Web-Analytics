<?php

namespace OWA\Module\Redshift\Classes;

use OWA\Core\Aws;
use OWA\Core\CoreAPI;

/**
 * The Redshift page's Check access: what a build and a report do, done once
 * on a scratch table.
 *
 *   1. The reports login reads the database's collation, which must be
 *      case-insensitive.
 *   2. The build login creates a one-column table and loads a row into it:
 *      by COPY from a file under <prefix>redshift/check/ when there is a
 *      bucket, read with OWA's own credentials (CopyAccess), else by INSERT.
 *   3. The reports login reads the row back: it can read what the build
 *      creates.
 *   4. The build login drops the table, and the file is deleted.
 *
 * Run by the scheduler (cmd=redshift-check), with the credentials a build
 * uses. It wakes a Serverless workgroup, so it runs only when asked for.
 */
class RedshiftCheck {

    /** The scratch table's name before its random part. */
    const TABLE = 'owa_redshift_check_';

    /**
     * Check, and keep the outcome for the page.
     *
     * @return array{ok: bool, error: string|null, load: string, at: int}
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
     * @return array{ok: bool, error: string|null, load: string, at: int}
     */
    public static function check() {

        $result  = [ 'ok' => false, 'error' => null, 'load' => Redshift::loadMethod(), 'at' => time() ];
        $problem = Redshift::problem();

        if ( $problem !== '' ) {

            $result['error'] = 'Not checked: ' . $problem;

            return $result;
        }

        $read = Redshift::connection( 'read' );
        $load = Redshift::connection( 'load' );
        $row  = $read->get_row( 'SELECT DB_COLLATION() AS collation' );

        if ( ! is_array( $row ) ) {

            $result['error'] = 'The reports login could not run a statement: ' . $read->lastQueryError();

            return $result;
        }

        if ( strtolower( (string) ( $row['collation'] ?? '' ) ) !== 'case_insensitive' ) {

            $result['error'] = sprintf( 'The database %s tells text apart by case. Create it with COLLATE CASE_INSENSITIVE, '
                . 'so reports group and filter text as they do from MySQL.', Redshift::setting( 'database' ) );

            return $result;
        }

        $table = self::TABLE . bin2hex( random_bytes( 6 ) );

        if ( ! $load->query( sprintf( 'CREATE TABLE %s (n INTEGER)', $table ) ) ) {

            $result['error'] = 'The build login could not create a table: ' . $load->lastQueryError();

            return $result;
        }

        try {

            $loaded = $result['load'] === 'copy' ? self::copyInto( $load, $table ) : self::insertInto( $load, $table );

            if ( $loaded !== '' ) {

                $result['error'] = $loaded;

                return $result;
            }

            $row = $read->get_row( sprintf( 'SELECT COUNT(*) AS n FROM %s', $table ) );

            if ( ! is_array( $row ) ) {

                $result['error'] = sprintf( 'The reports login cannot read the tables the build login creates (%s). '
                    . 'Grant it SELECT on them, for those to come too: ALTER DEFAULT PRIVILEGES FOR USER <build user> '
                    . 'IN SCHEMA <schema> GRANT SELECT ON TABLES TO <reports user>.', $read->lastQueryError() );

                return $result;
            }

            if ( (int) ( $row['n'] ?? 0 ) !== 1 ) {

                $result['error'] = sprintf( 'A row was loaded but %d came back.', (int) ( $row['n'] ?? 0 ) );

                return $result;
            }

            $result['ok'] = true;

            return $result;

        } finally {

            if ( ! $load->query( sprintf( 'DROP TABLE IF EXISTS %s', $table ) ) ) {

                CoreAPI::notice( sprintf( 'Redshift check: dropping %s failed: %s', $table, $load->lastQueryError() ) );
            }
        }
    }

    /**
     * @param DataApiDb $load
     * @param string    $table
     * @return string what failed, or ''
     */
    private static function insertInto( DataApiDb $load, $table ) {

        return $load->query( sprintf( 'INSERT INTO %s (n) VALUES (1)', $table ) )
            ? '' : 'The build login could not insert a row: ' . $load->lastQueryError();
    }

    /**
     * Upload a one-row file, COPY it in, delete it.
     *
     * @param DataApiDb $load
     * @param string    $table
     * @return string what failed, or ''
     */
    private static function copyInto( DataApiDb $load, $table ) {

        $bucket = Aws::s3Bucket( RedshiftStore::S3_MODULE );
        $key    = Aws::s3Key( RedshiftStore::S3_MODULE, sprintf( 'check/%s.json.gz', $table ) );
        $region = (string) Aws::defaultRegion();
        $args   = Aws::clientArgs( [ 'region' => $region, 'version' => '2006-03-01' ] );

        if ( Redshift::$s3_handler ) {

            $args['handler'] = Redshift::$s3_handler;
        }

        /** @var \Aws\S3\S3Client $client */
        $client = Aws::client( \Aws\S3\S3Client::class, $args, $region );

        try {

            $client->putObject( [ 'Bucket' => $bucket, 'Key' => $key, 'Body' => (string) gzencode( "{\"n\":\"1\"}\n" ) ] );

        } catch ( \Throwable $t ) {

            return sprintf( 'Uploading s3://%s/%s failed: %s', $bucket, $key, $t->getMessage() );
        }

        try {

            try {

                $access = CopyAccess::clause( $client, [ $load->dialect(), 'literal' ] );

            } catch ( \Throwable $t ) {

                return sprintf( 'No credentials for COPY to read S3 with: %s', $t->getMessage() );
            }

            $copied = $load->query( sprintf( "COPY %s (n) FROM %s %s FORMAT AS JSON 'auto' GZIP", $table,
                $load->dialect()->literal( sprintf( 's3://%s/%s', $bucket, $key ) ), $access ) );

            return $copied ? '' : sprintf( 'COPY from s3://%s/%s failed: %s', $bucket, $key, $load->lastQueryError() );

        } finally {

            try {

                $client->deleteObject( [ 'Bucket' => $bucket, 'Key' => $key ] );

            } catch ( \Throwable $t ) {

                CoreAPI::notice( sprintf( 'Redshift check: deleting s3://%s/%s failed: %s', $bucket, $key, $t->getMessage() ) );
            }
        }
    }
}
