<?php

namespace OWA\Core;

/**
 * What every module that talks to AWS needs the same way: the credentials,
 * a default region, and an SDK client built from them.
 *
 * Core does not use AWS and does not require the SDK. A module that does
 * requires aws/aws-sdk-php in its own composer.json, and passes its client's
 * class here. The SDK's types appear in docblocks only, so this file runs
 * without it.
 *
 * CREDENTIALS ARE NEVER STORED. They come from owa-config.php or from the
 * SDK's default chain (environment, ~/.aws, then the instance or task role):
 *
 *   OWA_AWS_KEY,
 *   OWA_AWS_SECRET   a long-term key for every module; else the default chain
 *   OWA_AWS_REGION   the region a module uses when it has none of its own
 *
 * NO SHARED SESSION TOKEN. Temporary credentials expire and nothing here
 * renews them. The default chain holds them instead: an instance or task
 * role or a profile, which the SDK renews, or AWS_SESSION_TOKEN in the
 * environment of the process they were issued to.
 *
 * A module may honour its own constants first: it reads them and passes
 * them in (credentials( $own )), so a module's existing configuration keeps
 * working. Every constant is read by its literal name, so a search for one
 * finds where it is read.
 */
final class Aws {

    /**
     * Key, secret and any session token from owa-config.php: the module's own
     * constants when its key and secret are both set, else OWA_AWS_KEY and
     * OWA_AWS_SECRET. A token comes only from the module's own.
     *
     * @param array<string, string> $own a module's own constants, name => value, in the
     *                                   order key, secret, token (Sqs::ownConstants())
     * @return array{key: string, secret: string, token?: string}|null null for the default chain
     */
    public static function credentials( array $own = [] ) {

        $set = self::constantsUsed( $own );

        if ( $set === null ) {

            return null;
        }

        $values      = array_values( $set );
        $credentials = [ 'key' => $values[0], 'secret' => $values[1] ];

        if ( ( $values[2] ?? '' ) !== '' ) {

            $credentials['token'] = $values[2];
        }

        return $credentials;
    }

    /**
     * Where the credentials come from, for a settings screen. Never the secret.
     *
     * @param array<string, string> $own as credentials()
     * @return string
     */
    public static function credentialSource( array $own = [] ) {

        $set = self::constantsUsed( $own );

        if ( $set === null ) {

            return 'the AWS default chain: environment, ~/.aws, then the instance or task role';
        }

        $names = array_keys( array_filter( $set, static fn ( $value ) => $value !== '' ) );
        $last  = array_pop( $names );

        return sprintf( '%s and %s in owa-config.php', implode( ', ', $names ), $last );
    }

    /**
     * The region for a module with none of its own: OWA_AWS_REGION, else
     * AWS_REGION or AWS_DEFAULT_REGION in the environment. The region in an
     * AWS profile (~/.aws/config) is not read.
     *
     * @return string|null
     */
    public static function defaultRegion() {

        if ( defined( 'OWA_AWS_REGION' ) && OWA_AWS_REGION ) {

            return (string) OWA_AWS_REGION;
        }

        return getenv( 'AWS_REGION' ) ?: ( getenv( 'AWS_DEFAULT_REGION' ) ?: null );
    }

    /**
     * An SDK client's constructor arguments: the module's, with the
     * credentials from owa-config.php when it gives any.
     *
     * @param array<string, mixed>  $args region, version, http, retries, ...
     * @param array<string, string> $own  as credentials()
     * @return array<string, mixed>
     */
    public static function clientArgs( array $args, array $own = [] ) {

        $credentials = self::credentials( $own );

        if ( $credentials ) {

            $args['credentials'] = $credentials;
        }

        return $args;
    }

    /**
     * An SDK client, one per class and key per process.
     *
     * With a 'handler' in $args (a test's Aws\MockHandler) a fresh client each
     * time, with dummy credentials unless some are given, so none are looked up.
     *
     * @template T of \Aws\AwsClientInterface
     * @param class-string<T>      $class the SDK client class, such as \Aws\Sqs\SqsClient::class
     * @param array<string, mixed> $args  its constructor arguments (clientArgs())
     * @param string               $key   what else makes two clients of the class differ
     * @return T
     */
    public static function client( $class, array $args, $key = '' ) {

        static $clients = [];

        if ( isset( $args['handler'] ) ) {

            $args['credentials'] ??= [ 'key' => 'test', 'secret' => 'test' ];

            return new $class( $args );
        }

        return $clients[ $class . '|' . $key ] ??= new $class( $args );
    }

    /**
     * The account the client's credentials belong to, when they say: from
     * AWS_ACCOUNT_ID, aws_account_id in a profile, SSO, an ECS task role, or
     * an instance role whose metadata service reports it.
     *
     * @param \Aws\AwsClientInterface $client
     * @return string|null
     */
    public static function accountId( $client ) {

        try {

            $account = $client->getCredentials()->wait()->getAccountId();

        } catch ( \Throwable $t ) {

            return null;
        }

        return $account ? (string) $account : null;
    }

    /**
     * The constants the credentials come from: the module's when its key and
     * secret are both set, else the shared ones when theirs are, else null.
     *
     * @param array<string, string> $own
     * @return array<string, string>|null name => value
     */
    private static function constantsUsed( array $own ) {

        $shared = [
            'OWA_AWS_KEY'    => defined( 'OWA_AWS_KEY' ) ? (string) OWA_AWS_KEY : '',
            'OWA_AWS_SECRET' => defined( 'OWA_AWS_SECRET' ) ? (string) OWA_AWS_SECRET : '',
        ];

        foreach ( [ $own, $shared ] as $set ) {

            $values = array_values( $set );

            if ( count( $values ) >= 2 && $values[0] !== '' && $values[1] !== '' ) {

                return $set;
            }
        }

        return null;
    }
}
