<?php

/**
 * A one-off probe, run by .github/workflows/redshift.yml with probe=true
 * against the run's own workgroup, and deleted once it has answered:
 *
 *   1. Does COPY load a file with the caller's own temporary credentials
 *      written into the statement, with no COPY role?
 *   2. Are those credentials hidden in Redshift's query history, in the
 *      statement text the Data API returns, and in a failed COPY's error?
 *   3. Can the IAM identity log in with no secret, and create, load (by
 *      COPY with its own credentials), read and drop a table?
 *
 * It prints findings only: never a statement's text, a credential, a user
 * name or an ARN. Any 12-digit number in an error is masked.
 */

require __DIR__ . '/../../vendor/autoload.php';

use Aws\Credentials\CredentialProvider;
use Aws\RedshiftDataAPIService\RedshiftDataAPIServiceClient;
use Aws\S3\S3Client;

$env = [];

foreach ( [ 'WORKGROUP', 'DATABASE', 'SECRET', 'BUCKET', 'REGION' ] as $name ) {

    $env[ $name ] = (string) getenv( 'OWA_TEST_REDSHIFT_' . $name );

    if ( $env[ $name ] === '' ) {

        fwrite( STDERR, "OWA_TEST_REDSHIFT_$name is not set.\n" );
        exit( 1 );
    }
}

$creds  = CredentialProvider::defaultProvider()()->wait();
$secret = (string) $creds->getSecretKey();
$token  = (string) $creds->getSecurityToken();
$keyId  = (string) $creds->getAccessKeyId();

$data = new RedshiftDataAPIServiceClient( [ 'region' => $env['REGION'], 'version' => 'latest' ] );
$s3   = new S3Client( [ 'region' => $env['REGION'], 'version' => 'latest' ] );

$lines = [];

/** Whether $text shows any part of the credentials worth hiding. */
$shows = function ( $text ) use ( $secret, $token ) {

    return ( $secret !== '' && strpos( $text, $secret ) !== false )
        || ( $token !== '' && strpos( $text, substr( $token, 0, 40 ) ) !== false );
};

$report = function ( $question, $answer ) use ( &$lines, $shows ) {

    if ( $shows( (string) $answer ) ) {

        $answer = '(withheld: it shows the credentials)';
    }

    $answer  = preg_replace( [ '/arn:aws[^\s"\']*/', '/\bIAMR?:[^\s"\']+/', '/\d{12}/' ],
        [ '<arn>', '<iam user>', '<12 digits>' ], (string) $answer );
    $lines[] = sprintf( '| %s | %s |', $question, str_replace( [ '|', "\n" ], [ '/', ' ' ], $answer ) );
    echo "$question: $answer\n";
};

/**
 * Run one statement and wait for it.
 *
 * @return array{status: string, error: string, id: string, query: string}
 */
$run = function ( $sql, $asAdmin = true ) use ( $data, $env ) {

    $params = [ 'WorkgroupName' => $env['WORKGROUP'], 'Database' => $env['DATABASE'], 'Sql' => $sql ];

    if ( $asAdmin ) {

        $params['SecretArn'] = $env['SECRET'];
    }

    try {

        $id = $data->executeStatement( $params )['Id'];

    } catch ( \Exception $e ) {

        return [ 'status' => 'REFUSED', 'error' => $e->getMessage(), 'id' => '', 'query' => '' ];
    }

    for ( $i = 0; $i < 120; $i++ ) {

        $d = $data->describeStatement( [ 'Id' => $id ] );

        if ( in_array( $d['Status'], [ 'FINISHED', 'FAILED', 'ABORTED' ], true ) ) {

            return [ 'status' => $d['Status'], 'error' => (string) ( $d['Error'] ?? '' ),
                'id' => $id, 'query' => (string) ( $d['QueryString'] ?? '' ) ];
        }

        sleep( 2 );
    }

    return [ 'status' => 'TIMEOUT', 'error' => '', 'id' => $id, 'query' => '' ];
};

/** @return list<list<string|null>> */
$rows = function ( $id ) use ( $data ) {

    $out = [];

    foreach ( $data->getStatementResult( [ 'Id' => $id ] )['Records'] as $record ) {

        $out[] = array_map( function ( $field ) {

            return isset( $field['isNull'] ) && $field['isNull'] ? null : (string) reset( $field );
        }, $record );
    }

    return $out;
};

$copy = function ( $table, $key ) use ( $env, $keyId, $secret, $token ) {

    return sprintf( "COPY %s FROM 's3://%s/%s' ACCESS_KEY_ID '%s' SECRET_ACCESS_KEY '%s' SESSION_TOKEN '%s' FORMAT JSON 'auto' GZIP REGION '%s'",
        $table, $env['BUCKET'], $key, $keyId, $secret, $token, $env['REGION'] );
};

$key = 'probe/rows.json.gz';
$s3->putObject( [ 'Bucket' => $env['BUCKET'], 'Key' => $key,
    'Body' => gzencode( "{\"a\": 1, \"b\": \"one\"}\n{\"a\": 2, \"b\": \"two\"}\n" ) ] );

$report( 'Credentials', strpos( $keyId, 'ASIA' ) === 0 && $token !== '' ? 'temporary, with a session token' : 'not temporary' );

// 1. COPY with the caller's own credentials, as the admin.

$run( 'DROP TABLE IF EXISTS probe_copy' );
$run( 'CREATE TABLE probe_copy (a INT, b VARCHAR(16))' );

$loaded = $run( $copy( 'probe_copy', $key ) );
$report( '1. COPY with own credentials', $loaded['status'] === 'FINISHED' ? 'loaded' : $loaded['status'] . ': ' . $loaded['error'] );

$count = $run( 'SELECT COUNT(*) FROM probe_copy' );
$report( '1. Rows loaded', $count['status'] === 'FINISHED' ? ( $rows( $count['id'] )[0][0] ?? '?' ) . ' of 2' : $count['error'] );

// 2. Where the statement's text can be read back.

$report( '2. Data API statement text (describe-statement)', $loaded['query'] === '' ? 'empty' : ( $shows( $loaded['query'] ) ? 'VISIBLE' : 'masked' ) );

$failed = $run( $copy( 'probe_copy', 'probe/missing.json.gz' ) );
$report( '2. Failed COPY: status', $failed['status'] );
$report( '2. Failed COPY: error text', $shows( $failed['error'] ) ? 'VISIBLE' : 'masked' );
$report( '2. Failed COPY: Data API statement text', $failed['query'] === '' ? 'empty' : ( $shows( $failed['query'] ) ? 'VISIBLE' : 'masked' ) );

foreach ( [
    'SYS_QUERY_HISTORY' => "SELECT query_text FROM sys_query_history WHERE query_text ILIKE '%probe_copy%' AND query_text ILIKE 'COPY%'",
    'SYS_QUERY_TEXT'    => "SELECT text FROM sys_query_text WHERE text ILIKE '%probe_copy%' ORDER BY query_id, sequence",
    'STL_QUERY'         => "SELECT querytxt FROM stl_query WHERE querytxt ILIKE '%probe_copy%'",
    'SYS_LOAD_ERROR_DETAIL' => "SELECT error_message FROM sys_load_error_detail",
] as $view => $sql ) {

    $history = $run( $sql );

    if ( $history['status'] !== 'FINISHED' ) {

        $report( "2. $view", 'not readable: ' . $history['error'] );
        continue;
    }

    $text = '';

    foreach ( $rows( $history['id'] ) as $row ) {

        $text .= implode( '', array_map( 'strval', $row ) );
    }

    $found = $view === 'SYS_LOAD_ERROR_DETAIL' ? count( $rows( $history['id'] ) ) . ' rows' : ( $text === '' ? 'no matching rows' : 'rows found' );
    $report( "2. $view", ( $shows( $text ) ? 'VISIBLE' : 'masked' ) . " ($found)" );
}

// 3. The IAM identity, no secret.

$who = $run( 'SELECT current_user', false );

if ( $who['status'] !== 'FINISHED' ) {

    $report( '3. IAM login', $who['status'] . ': ' . $who['error'] );

} else {

    $user = (string) ( $rows( $who['id'] )[0][0] ?? '' );
    $report( '3. IAM login', 'connected as ' . ( strpos( $user, 'IAMR:' ) === 0 ? 'the role\'s own database user' : ( strpos( $user, 'IAM:' ) === 0 ? 'the IAM user\'s own database user' : 'another kind of user' ) ) );

    $steps = [
        'drop leftover'   => 'DROP TABLE IF EXISTS probe_iam',
        'create table'    => 'CREATE TABLE probe_iam (a INT, b VARCHAR(16)) DISTSTYLE AUTO SORTKEY (a)',
        'insert'          => "INSERT INTO probe_iam VALUES (3, 'three')",
        'COPY, own credentials' => $copy( 'probe_iam', $key ),
        'alter (add column)' => 'ALTER TABLE probe_iam ADD COLUMN c VARCHAR(4) NULL',
    ];

    foreach ( $steps as $step => $sql ) {

        $r = $run( $sql, false );
        $report( "3. IAM: $step", $r['status'] === 'FINISHED' ? 'ok' : $r['status'] . ': ' . ( $shows( $r['error'] ) ? '(error shows credentials)' : $r['error'] ) );
    }

    $read = $run( 'SELECT COUNT(*) FROM probe_iam', false );
    $report( '3. IAM: read back', $read['status'] === 'FINISHED' ? ( $rows( $read['id'] )[0][0] ?? '?' ) . ' of 3 rows' : $read['error'] );

    $drop = $run( 'DROP TABLE probe_iam', false );
    $report( '3. IAM: drop table', $drop['status'] === 'FINISHED' ? 'ok' : $drop['error'] );
}

$run( 'DROP TABLE IF EXISTS probe_copy' );
$run( 'DROP TABLE IF EXISTS probe_iam' );
$s3->deleteObject( [ 'Bucket' => $env['BUCKET'], 'Key' => $key ] );

$summary = (string) getenv( 'GITHUB_STEP_SUMMARY' );

if ( $summary !== '' ) {

    file_put_contents( $summary, "## Redshift probe\n\n| Question | Answer |\n|---|---|\n" . implode( "\n", $lines ) . "\n", FILE_APPEND );
}
