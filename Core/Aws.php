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
 * Those and the S3 working area are settings too (Base's aws_region and
 * aws_s3_bucket, edited on the AWS page); a constant wins:
 *
 *   OWA_AWS_S3_BUCKET  the bucket modules keep working files in; each module
 *                      writes in owa/<module>/ in it (S3_FOLDER)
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
     * The folder in the bucket OWA writes under. Fixed: the lifecycle rules,
     * and the IAM policies OWA prints, name it.
     */
    const S3_FOLDER = 'owa/';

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
     * Test seams: what resolves the default chain's credentials, and what
     * asks STS whose they are. Null in production.
     *
     * @var (callable(): \Aws\Credentials\CredentialsInterface)|null
     */
    public static $chain = null;

    /** @var (callable(\Aws\Credentials\CredentialsInterface|array<string, string>): string)|null */
    public static $whoami = null;

    /** Each kind of credentials, as the AWS page's pill names it (Strings::VALUE_TABLES). */
    const CREDENTIAL_TYPES = [
        'config'       => 'owa-config.php keys',
        'env'          => 'Environment',
        'ec2'          => 'EC2 instance role',
        'ecs'          => 'ECS task role',
        'web_identity' => 'Web identity',
        'assumed_role' => 'Assumed role',
        'profile'      => 'AWS profile',
        'sdk'          => 'AWS SDK',
        'none'         => 'None',
    ];

    /** Where each kind comes from; %s is the profile, or the SDK's name for the source. */
    const CREDENTIAL_SOURCES = [
        'config'       => 'OWA_AWS_KEY and OWA_AWS_SECRET in owa-config.php',
        'env'          => 'AWS_ACCESS_KEY_ID and AWS_SECRET_ACCESS_KEY in the environment',
        'ec2'          => 'the IAM role of the EC2 instance OWA runs on',
        'ecs'          => 'the IAM role of the ECS task OWA runs in',
        'web_identity' => 'the token in AWS_WEB_IDENTITY_TOKEN_FILE',
        'assumed_role' => 'a role the %s profile in ~/.aws assumes',
        'profile'      => 'the %s profile in ~/.aws',
        'sdk'          => 'the AWS SDK (%s)',
    ];

    /** What can be wrong with them; %s is what AWS said. */
    const CREDENTIAL_PROBLEMS = [
        'none'    => 'No credentials found. Set OWA_AWS_KEY and OWA_AWS_SECRET in owa-config.php, or give this server an IAM role.',
        'refused' => 'AWS did not accept them: %s',
    ];

    /** Where the default region comes from (defaultRegionSource()). */
    const REGION_SOURCES = [
        'config'             => 'OWA_AWS_REGION in owa-config.php',
        'saved'              => 'this page',
        'AWS_REGION'         => 'AWS_REGION in the environment',
        'AWS_DEFAULT_REGION' => 'AWS_DEFAULT_REGION in the environment',
    ];

    /**
     * The credentials OWA uses now, for the AWS page: their kind (a key of
     * CREDENTIAL_TYPES), the profile or SDK source the kind's wording names,
     * whose they are, and a problem (a key of CREDENTIAL_PROBLEMS) with what
     * AWS said. Resolves them as a client would (the instance role and an ECS
     * task role by asking the metadata service), and asks STS
     * GetCallerIdentity, which needs no permission. Never the secret.
     *
     * @return array{kind: string, arg: string, identity: string, problem: string, detail: string}
     */
    public static function credentialsInUse() {

        $out = [ 'kind' => 'config', 'arg' => '', 'identity' => '', 'problem' => '', 'detail' => '' ];

        if ( ( $credentials = self::credentials() ) === null ) {

            try {

                $credentials = self::$chain
                    ? ( self::$chain )()
                    : \Aws\Credentials\CredentialProvider::defaultProvider()()->wait();

            } catch ( \Throwable $t ) {

                return [ 'kind' => 'none', 'problem' => 'none' ] + $out;
            }

            list( $out['kind'], $out['arg'] ) = self::sourceKind( (string) $credentials->getSource() );
        }

        try {

            $out['identity'] = self::$whoami ? ( self::$whoami )( $credentials ) : (string) self::client( \Aws\Sts\StsClient::class, [
                'region'      => self::defaultRegion() ?: 'us-east-1',
                'version'     => '2011-06-15',
                'credentials' => $credentials,
            ], 'whoami' )->getCallerIdentity()['Arn'];

        } catch ( \Throwable $t ) {

            $out['problem'] = 'refused';
            $out['detail']  = self::firstLine( $t->getMessage() );
        }

        return $out;
    }

    /**
     * A credential source (Aws\Credentials\CredentialSources) as a kind of
     * CREDENTIAL_TYPES, and what its wording names.
     *
     * @param string $source
     * @return array{0: string, 1: string} kind, profile or source
     */
    public static function sourceKind( $source ) {

        $profile = getenv( 'AWS_PROFILE' ) ?: 'default';

        switch ( $source ) {

            case \Aws\Credentials\CredentialSources::ENVIRONMENT:
                return [ 'env', '' ];

            case \Aws\Credentials\CredentialSources::IMDS:
                return [ 'ec2', '' ];

            case \Aws\Credentials\CredentialSources::ECS:
                return [ 'ecs', '' ];

            case \Aws\Credentials\CredentialSources::STS_WEB_ID_TOKEN:
            case \Aws\Credentials\CredentialSources::ENVIRONMENT_STS_WEB_ID_TOKEN:
            case \Aws\Credentials\CredentialSources::PROFILE_STS_WEB_ID_TOKEN:
                return [ 'web_identity', '' ];

            case \Aws\Credentials\CredentialSources::STS_ASSUME_ROLE:
                return [ 'assumed_role', $profile ];

            case \Aws\Credentials\CredentialSources::PROFILE:
            case \Aws\Credentials\CredentialSources::PROFILE_SSO:
            case \Aws\Credentials\CredentialSources::PROFILE_SSO_LEGACY:
            case \Aws\Credentials\CredentialSources::PROFILE_PROCESS:
            case \Aws\Credentials\CredentialSources::PROFILE_LOGIN:
                return [ 'profile', $profile ];
        }

        return [ 'sdk', $source !== '' ? $source : 'unknown' ];
    }

    /**
     * Where the default region comes from now, for the AWS page.
     *
     * @return array{region: string, from: string} from: a key of REGION_SOURCES, '' when none is set
     */
    public static function defaultRegionSource() {

        if ( defined( 'OWA_AWS_REGION' ) && OWA_AWS_REGION ) {

            return [ 'region' => (string) OWA_AWS_REGION, 'from' => 'config' ];
        }

        if ( ( $saved = self::setting( 'aws_region' ) ) !== '' ) {

            return [ 'region' => $saved, 'from' => 'saved' ];
        }

        foreach ( [ 'AWS_REGION', 'AWS_DEFAULT_REGION' ] as $name ) {

            if ( ( $value = getenv( $name ) ) ) {

                return [ 'region' => (string) $value, 'from' => $name ];
            }
        }

        return [ 'region' => '', 'from' => '' ];
    }

    /**
     * @param string $message
     * @return string
     */
    private static function firstLine( $message ) {

        return trim( strtok( (string) $message, "\n" ) ?: (string) $message );
    }

    /**
     * The region for a module with none of its own: OWA_AWS_REGION, else the
     * one saved on the AWS page, else AWS_REGION or AWS_DEFAULT_REGION in the
     * environment. The region in an AWS profile (~/.aws/config) is not read.
     *
     * @return string|null
     */
    public static function defaultRegion() {

        if ( defined( 'OWA_AWS_REGION' ) && OWA_AWS_REGION ) {

            return (string) OWA_AWS_REGION;
        }

        $saved = self::setting( 'aws_region' );

        if ( $saved !== '' ) {

            return $saved;
        }

        return getenv( 'AWS_REGION' ) ?: ( getenv( 'AWS_DEFAULT_REGION' ) ?: null );
    }

    /**
     * The bucket a module keeps its working files in; '' for none.
     *
     * The shared bucket on the AWS page, unless the module declares an
     * s3_bucket setting of its own and it names one. Only here is that
     * decided: a module asks, and creates no bucket.
     *
     * @param string $module the module's name; '' for the shared bucket
     * @return string
     */
    public static function s3Bucket( $module = '' ) {

        if ( (string) $module !== '' ) {

            $own = \OWA\Core\CoreAPI::configSingleton()->isRegistered( (string) $module, 's3_bucket' )
                ? (string) \OWA\Core\CoreAPI::getSetting( (string) $module, 's3_bucket' ) : '';

            if ( $own !== '' ) {

                return $own;
            }
        }

        return self::setting( 'aws_s3_bucket' );
    }

    /**
     * The active modules that use AWS, by module: their name, what they do,
     * and the AWS services they use (Module::registerAws()).
     *
     * @return array<string, array{display_name: string, description: string, services: list<string>}>
     */
    public static function modules() {

        $modules = \OWA\Core\CoreAPI::serviceSingleton()->getMap( 'aws_modules' );

        return is_array( $modules ) ? $modules : [];
    }

    /**
     * The folders modules keep files in, by module: how many days each
     * file is kept, and what they are (Module::registerAws()).
     *
     * @return array<string, array{expire_days: int, description: string}>
     */
    public static function s3Folders() {

        $folders = \OWA\Core\CoreAPI::serviceSingleton()->getMap( 's3_folders' );

        return is_array( $folders ) ? $folders : [];
    }

    /**
     * Where a module's file goes: owa/<module>/<name>.
     *
     * @param string $module the module's name, such as redshift
     * @param string $name   the file's path in the module's folder
     * @return string
     */
    public static function s3Key( $module, $name ) {

        return self::S3_FOLDER . trim( (string) $module, '/' ) . '/' . ltrim( (string) $name, '/' );
    }

    /**
     * An IAM policy granting $actions (such as s3:PutObject) on everything
     * in OWA's folder.
     *
     * @param list<string> $actions
     * @return string the policy, as JSON
     */
    public static function s3Policy( array $actions ) {

        $policy = [
            'Version'   => '2012-10-17',
            'Statement' => [ [
                'Effect'   => 'Allow',
                'Action'   => array_values( $actions ),
                'Resource' => sprintf( 'arn:aws:s3:::%s/%s*', self::s3Bucket() ?: '<bucket>', self::S3_FOLDER ),
            ] ],
        ];

        return (string) json_encode( $policy, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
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
     * A Base AWS setting as text: its constant when defined, else what is
     * saved, else ''. '' too on a boot that cannot read settings.
     *
     * @param string $name
     * @return string
     */
    private static function setting( $name ) {

        try {

            return (string) \OWA\Core\CoreAPI::getSetting( 'base', $name );

        } catch ( \Throwable $t ) {

            return '';
        }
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
