<?php
namespace OWA\Module\Redshift\Controller;

use OWA\Module\Redshift\Classes\Provision;
use OWA\Module\Redshift\Classes\Redshift;

/**
 * Create a Redshift Serverless namespace, workgroup and database for OWA,
 * and set the Redshift page to them (Classes\Provision).
 *
 *   cli.php cmd=redshift-provision [step=answer ...] [--dry-run]
 *
 * EVERY STEP CAN BE GIVEN. Given all of them, it prints the plan and creates
 * it. In a terminal with some missing, it asks each missing one, showing its
 * default, then prints the plan and asks "Create them? [no]". With no
 * terminal and some missing, it stops before creating anything and names
 * them. --dry-run prints the plan, its cost and the policy the run needs,
 * with the defaults for missing steps, and creates nothing.
 */
class RedshiftProvisionCli extends \OWA\Core\Controller\Cli {

    /** @var resource|null where answers are read from; STDIN when null */
    public static $input_stream = null;

    /** @var bool|null whether answers can be asked; the terminal decides when null */
    public static $interactive = null;

    /** See \OWA\Core\Controller\Cli::usage(). */
    public static function usage() {

        // Provision::STEPS, in its order.
        $args = [
            'region'         => self::step( 'region' ),
            'namespace'      => self::step( 'namespace' ),
            'workgroup'      => self::step( 'workgroup' ),
            'database'       => self::step( 'database' ),
            'capacity'       => self::step( 'capacity' ),
            'max-capacity'   => self::step( 'max-capacity' ),
            'subnets'        => self::step( 'subnets' ),
            'security-group' => self::step( 'security-group' ),
            'limit'          => self::step( 'limit' ),
            'bucket'         => self::step( 'bucket' ),
        ];

        $args['--dry-run'] = [
            'type'        => 'flag',
            'description' => 'Print the plan, its cost and the policy the AWS credentials need to create it, using the default for each step not given. Creates nothing.',
        ];

        return [
            'description' => 'Creates a Redshift Serverless namespace, workgroup and case-insensitive database with the AWS credentials OWA runs with, and sets the Redshift page to them, logging in as OWA\'s AWS identity. In a terminal it asks each step not given, then asks before creating anything; with no terminal every step must be given.',
            'arguments'   => $args,
        ];
    }

    /**
     * A step's declaration: its question and default.
     *
     * @param string $step
     * @return array{type: string, description: string}
     */
    private static function step( $step ) {

        // The bucket's default depends on the AWS page; the usage says how.
        $default = $step === 'bucket' ? 'keep when the AWS page names a bucket, else create' : Provision::defaults()[ $step ];

        return [
            'type'        => 'string',
            'description' => sprintf( '%s. Default: %s.', Provision::question( $step ), $default !== '' ? $default : 'none' ),
        ];
    }

    public function __construct( $params ) {

        $this->setRequiredCapability( 'edit_settings' );

        parent::__construct( $params );
    }

    public function action() {

        $dry      = (bool) $this->param( 'dry-run' );
        $defaults = Provision::defaults();
        $given    = [];

        foreach ( Provision::STEPS as $step ) {

            $value = $this->param( $step );

            if ( $value !== null && (string) $value !== '' ) {

                $given[ $step ] = trim( (string) $value );
            }
        }

        $missing = array_values( array_diff( Provision::STEPS, array_keys( $given ) ) );
        $ask     = $missing && ! $dry && $this->interactive();

        if ( $missing && ! $dry && ! $ask ) {

            return $this->usageError( sprintf( 'Nothing was created. With no terminal to ask in, give every step: %s.',
                implode( ' ', array_map( static fn ( $step ) => $step . '=', $missing ) ) ) );
        }

        $answers   = [];
        $problems  = [];
        $provision = null;

        foreach ( Provision::STEPS as $step ) {

            while ( true ) {

                $value = $given[ $step ] ?? ( $ask ? $this->ask( $step, $defaults[ $step ] ) : $defaults[ $step ] );

                if ( $value === null ) {

                    return $this->fail( 'Nothing was created: no answer was given.' );
                }

                $problem = $value === '' ? 'An answer is needed.' : Provision::formProblem( $step, $value, $answers );

                if ( $problem === '' ) {

                    $provision ??= new Provision( $step === 'region' ? $value : $answers['region'] );
                    $problem     = $provision->awsProblem( $step, $value, $answers );
                }

                if ( $problem === '' ) {

                    $answers[ $step ] = $value;

                    break;
                }

                if ( ! $ask || isset( $given[ $step ] ) ) {

                    $problems[] = sprintf( '%s=%s: %s', $step, $value, $problem );

                    if ( $step === 'region' || $step === 'subnets' ) {

                        // What follows is asked in, or of, what this would have found.
                        return $this->usageError( "Nothing was created.\n" . implode( "\n", $problems ) );
                    }

                    $answers[ $step ] = $value;

                    break;
                }

                $this->say( $problem );
            }
        }

        if ( $problems ) {

            return $this->usageError( "Nothing was created.\n" . implode( "\n", $problems ) );
        }

        $this->write( $provision->plan( $answers ) );

        if ( $dry ) {

            $this->write( [ '', 'Nothing was created (--dry-run). While it runs, the AWS credentials need this policy, which grants nothing in IAM:',
                Provision::setupPolicy( $answers['region'], $answers['namespace'], '', $provision->bucketName( $answers ) ) ] );

            return;
        }

        if ( $ask && ! $this->confirm() ) {

            $this->write( 'Nothing was created.' );

            return;
        }

        $result = $provision->create( $answers, function ( $line ) {

            $this->write( $line );
        } );

        if ( ! $result['ok'] ) {

            $lines = [ sprintf( 'Creating them failed: %s', $result['error'] ) ];

            if ( Provision::needsServiceLinkedRole( $result['error'] ) ) {

                $lines[] = 'This account has no service-linked role for Redshift yet. Someone allowed to create IAM roles runs, once:';
                $lines[] = '  ' . Provision::SERVICE_LINKED_ROLE;

            } elseif ( stripos( $result['error'], 'AccessDenied' ) !== false || stripos( $result['error'], 'not authorized' ) !== false
                       || stripos( $result['error'], 'S3 refused it' ) !== false ) {

                $lines[] = 'While it runs, the AWS credentials need this policy, which grants nothing in IAM:';
                $lines[] = Provision::setupPolicy( $answers['region'], $answers['namespace'], '', $provision->bucketName( $answers ) );
            }

            $cleanup = Provision::cleanup( $answers, $result['created'] );

            if ( $cleanup ) {

                $lines[] = 'What was created is kept. To delete it before running this again:';

                foreach ( $cleanup as $command ) {

                    $lines[] = '  ' . $command;
                }
            }

            $this->write( $lines );

            return $this->fail( sprintf( 'Redshift was not set up: %s', $result['error'] ) );
        }

        Provision::save( $answers );

        $queued = \OWA\Module\Base\Classes\JobQueue::enqueue( 'redshift-check', [], 'redshift-provision:check' );

        $this->write( [
            sprintf( 'Created namespace %s, workgroup %s and database %s in %s, and set the Redshift page to them.',
                $answers['namespace'], $answers['workgroup'], $answers['database'], $answers['region'] ),
            $queued ? 'The readiness check is queued; the Redshift page shows its outcome.' : 'Run cmd=redshift-check to check readiness.',
            '',
            'Reports and builds need this policy on OWA\'s AWS identity. The policy this run needed can be removed:',
            Redshift::dataApiPolicy( $result['workgroup_arn'] ),
        ], 'notice' );

        if ( \OWA\Core\Aws::s3Bucket( \OWA\Module\Redshift\Classes\RedshiftStore::S3_MODULE ) !== '' ) {

            $this->write( [ '', 'And this one, to write and delete the files COPY loads:',
                \OWA\Core\Aws::s3Policy( \OWA\Module\Base\Classes\AwsStorageCheck::ACTIONS ) ], 'notice' );
        }
    }

    /**
     * Ask one step, showing its default. Enter takes the default.
     *
     * @param string $step
     * @param string $default
     * @return string|null null at the end of the input
     */
    protected function ask( $step, $default ) {

        $this->prompt( $default !== '' ? sprintf( '%s [%s]: ', Provision::question( $step ), $default ) : Provision::question( $step ) . ': ' );

        $line = fgets( self::$input_stream ?? STDIN );

        if ( $line === false ) {

            return null;
        }

        $line = trim( $line );

        return $line === '' ? $default : $line;
    }

    /**
     * "Create them? [no]": only yes or y creates.
     *
     * @return bool
     */
    protected function confirm() {

        $this->prompt( 'Create them? [no]: ' );

        $line = fgets( self::$input_stream ?? STDIN );

        return $line !== false && in_array( strtolower( trim( $line ) ), [ 'y', 'yes' ], true );
    }

    /**
     * @return bool
     */
    protected function interactive() {

        if ( self::$interactive !== null ) {

            return self::$interactive;
        }

        return defined( 'STDIN' ) && function_exists( 'stream_isatty' ) && @stream_isatty( STDIN );
    }

    /**
     * A line of the conversation: printed, never logged.
     *
     * @param string $line
     * @return void
     */
    protected function say( $line ) {

        $this->write( $line );
    }

    /**
     * Text with no line end, for an answer on the same line.
     *
     * @param string $text
     * @return void
     */
    protected function prompt( $text ) {

        // As write(): STDOUT is the CLI SAPI's own; a test sets the stream.
        $out = self::$output_stream ?? ( defined( 'STDOUT' ) ? STDOUT : null );

        if ( $out ) {

            fwrite( $out, $text );
        }
    }
}
