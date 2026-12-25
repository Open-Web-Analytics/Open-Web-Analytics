<?php

namespace OWA\Module\Base\Classes;

use OWA\Core\Aws;

/**
 * Whether OWA can use its S3 working area: writes a small file under the
 * prefix and deletes it, with the credentials of the process that runs it.
 *
 * The AWS page's Check access queues cmd=aws-check, so the scheduler runs
 * this as the install owner, the identity that writes the working files.
 * The outcome is saved as aws_s3_check for the page.
 */
final class AwsStorageCheck {

    /** What the credentials need on the prefix. */
    const ACTIONS = [ 's3:PutObject', 's3:DeleteObject' ];

    /** @var callable|null a test's handler for the SDK client */
    public static $handler;

    /**
     * Run the check, save its outcome, and return it.
     *
     * @return array{ok: bool, error: string|null, bucket: string, prefix: string, region: string, at: int}
     */
    public static function run() {

        $result = self::check();

        try {

            \OWA\Core\CoreAPI::persistSetting( 'base', 'aws_s3_check', $result );
            \OWA\Core\CoreAPI::configSingleton()->save();

        } catch ( \Throwable $t ) {

            \OWA\Core\CoreAPI::warning( 'The S3 access check could not be saved: ' . $t->getMessage() );
        }

        return $result;
    }

    /**
     * The check, without saving it.
     *
     * @return array{ok: bool, error: string|null, bucket: string, prefix: string, region: string, at: int}
     */
    public static function check() {

        $bucket = Aws::s3Bucket();
        $region = (string) Aws::defaultRegion();
        $result = [ 'ok' => false, 'error' => null, 'bucket' => $bucket, 'prefix' => Aws::s3Prefix(),
            'region' => $region, 'at' => time() ];

        if ( $bucket === '' ) {

            $result['error'] = 'No S3 bucket is set.';

            return $result;
        }

        if ( $region === '' ) {

            $result['error'] = 'No AWS region is set.';

            return $result;
        }

        $args = Aws::clientArgs( [ 'region' => $region, 'version' => '2006-03-01' ] );

        if ( self::$handler ) {

            $args['handler'] = self::$handler;
        }

        $key = Aws::s3Key( 'base', 'access-check/' . bin2hex( random_bytes( 8 ) ) . '.txt' );

        try {

            /** @var \Aws\S3\S3Client $client */
            $client = Aws::client( \Aws\S3\S3Client::class, $args, $region );

        } catch ( \Throwable $t ) {

            $result['error'] = $t->getMessage();

            return $result;
        }

        foreach ( [ 's3:PutObject' => 'putObject', 's3:DeleteObject' => 'deleteObject' ] as $action => $call ) {

            $request = [ 'Bucket' => $bucket, 'Key' => $key ];

            if ( $call === 'putObject' ) {

                $request['Body'] = 'Written by Open Web Analytics to check access; deleted at once.';
            }

            try {

                $client->$call( $request );

            } catch ( \Throwable $t ) {

                $result['error'] = self::problem( $t, $action, $bucket, $key, $region );

                return $result;
            }
        }

        $result['ok'] = true;

        return $result;
    }

    /**
     * What a refused request means, in the administrator's terms.
     *
     * @param \Throwable $t
     * @param string     $action the IAM action the request needed
     * @param string     $bucket
     * @param string     $key
     * @param string     $region
     * @return string
     */
    private static function problem( \Throwable $t, $action, $bucket, $key, $region ) {

        if ( $t instanceof \Aws\Exception\CredentialsException ) {

            return 'No AWS credentials: ' . $t->getMessage();
        }

        if ( ! $t instanceof \Aws\Exception\AwsException ) {

            return $t->getMessage();
        }

        $code   = (string) $t->getAwsErrorCode();
        $actual = (string) ( $t->getResponse() ? $t->getResponse()->getHeaderLine( 'x-amz-bucket-region' ) : '' );

        if ( $code === 'AccessDenied' ) {

            return sprintf( 'Access denied: the credentials need %s on arn:aws:s3:::%s/%s.', $action, $bucket, $key );
        }

        if ( $code === 'NoSuchBucket' ) {

            return sprintf( 'There is no bucket %s.', $bucket );
        }

        if ( $actual !== '' && $actual !== $region ) {

            return sprintf( 'The bucket %s is in %s, not %s. Set the region to %s, or use a bucket in %s.',
                $bucket, $actual, $region, $actual, $region );
        }

        return trim( $code . ': ' . (string) $t->getAwsErrorMessage(), ': ' ) ?: $t->getMessage();
    }
}
