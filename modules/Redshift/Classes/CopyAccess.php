<?php

namespace OWA\Module\Redshift\Classes;

use OWA\Core\Aws;

/**
 * The credentials a COPY reads the build's files from S3 with: OWA's own,
 * the ones its S3 client uploads them with, written into the statement.
 *
 * ALWAYS TEMPORARY. An instance or task role's credentials are temporary
 * already. A long-term key (an IAM user's) is exchanged for a session token
 * by STS GetSessionToken, which needs no permission, so the key itself never
 * goes into SQL. A token is renewed when less than RENEW_SECONDS of it is
 * left.
 *
 * Redshift masks them in its query history and its errors. OWA's own log of
 * a statement goes through redact().
 */
final class CopyAccess {

    /** How long a session token from a long-term key lasts. */
    const SESSION_SECONDS = 3600;

    /** Renewed when less than this is left: a COPY must finish with it. */
    const RENEW_SECONDS = 900;

    /** @var callable|null a test's handler for the STS client */
    public static $sts_handler;

    /** @var array{key: string, secret: string, token: string, expires: int}|null from a long-term key */
    private static $session;

    /**
     * The credentials clause of a COPY: ACCESS_KEY_ID, SECRET_ACCESS_KEY and
     * SESSION_TOKEN, as the S3 client holds them.
     *
     * @param \Aws\S3\S3Client $client
     * @param callable         $literal the dialect's literal(), quoting a value
     * @return string
     * @throws \Throwable when no credentials can be had
     */
    public static function clause( $client, callable $literal ) {

        $c = self::temporary( $client );

        return sprintf( 'ACCESS_KEY_ID %s SECRET_ACCESS_KEY %s SESSION_TOKEN %s',
            $literal( $c['key'] ), $literal( $c['secret'] ), $literal( $c['token'] ) );
    }

    /**
     * SQL with the values of any credentials clause replaced by ***, for a log.
     *
     * @param string $sql
     * @return string
     */
    public static function redact( $sql ) {

        return (string) preg_replace( "/\\b(ACCESS_KEY_ID|SECRET_ACCESS_KEY|SESSION_TOKEN|CREDENTIALS)\\s+'(?:[^']|'')*'/i",
            "$1 '***'", (string) $sql );
    }

    /**
     * Forget a session token, as a test needs.
     *
     * @return void
     */
    public static function forget() {

        self::$session = null;
    }

    /**
     * @param \Aws\S3\S3Client $client
     * @return array{key: string, secret: string, token: string}
     */
    private static function temporary( $client ) {

        /** @var \Aws\Credentials\CredentialsInterface $own */
        $own   = $client->getCredentials()->wait();
        $token = (string) $own->getSecurityToken();

        if ( $token !== '' ) {

            return [ 'key' => (string) $own->getAccessKeyId(), 'secret' => (string) $own->getSecretKey(), 'token' => $token ];
        }

        if ( self::$session === null || self::$session['expires'] - time() < self::RENEW_SECONDS ) {

            $args = [
                'region'      => $client->getRegion(),
                'version'     => '2011-06-15',
                'credentials' => [ 'key' => (string) $own->getAccessKeyId(), 'secret' => (string) $own->getSecretKey() ],
            ];

            if ( self::$sts_handler ) {

                $args['handler'] = self::$sts_handler;
            }

            /** @var \Aws\Sts\StsClient $sts */
            $sts    = Aws::client( \Aws\Sts\StsClient::class, $args, 'copy' );
            $issued = $sts->getSessionToken( [ 'DurationSeconds' => self::SESSION_SECONDS ] )['Credentials'];

            self::$session = [
                'key'     => (string) $issued['AccessKeyId'],
                'secret'  => (string) $issued['SecretAccessKey'],
                'token'   => (string) $issued['SessionToken'],
                'expires' => $issued['Expiration'] instanceof \DateTimeInterface
                    ? $issued['Expiration']->getTimestamp() : (int) strtotime( (string) $issued['Expiration'] ),
            ];
        }

        return [ 'key' => self::$session['key'], 'secret' => self::$session['secret'], 'token' => self::$session['token'] ];
    }
}
