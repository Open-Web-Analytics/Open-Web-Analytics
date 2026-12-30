<?php
namespace OWA\Module\Redshift\Controller;

use OWA\Module\Redshift\Classes\Provision;
use OWA\Module\Redshift\Classes\Redshift;

/**
 * Set up Redshift for OWA (Classes\Provision): create a Redshift Serverless
 * namespace, workgroup and database (use=new), or take a workgroup or
 * cluster that exists (use=workgroup, use=cluster); set up the S3 bucket
 * builds load from by COPY; and set the Redshift page to them.
 *
 *   cli.php cmd=redshift-provision [use=new|workgroup|cluster] [step=answer ...] [--dry-run]
 *
 * EVERY STEP CAN BE GIVEN. Given all of its use's, it prints the plan and
 * sets it up. In a terminal with some missing, it asks each missing one,
 * showing its default, then prints the plan and asks "Set it up? [no]".
 * With no terminal and some missing, it stops before setting anything up
 * and names them. use= is new unless given or asked. --dry-run prints the
 * plan and the policy the run needs, with the defaults for missing steps,
 * and sets up nothing.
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
            'use'            => self::step( 'use' ),
            'region'         => self::step( 'region' ),
            'namespace'      => self::step( 'namespace' ),
            'workgroup'      => self::step( 'workgroup' ),
            'cluster'        => self::step( 'cluster' ),
            'login'          => self::step( 'login' ),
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
            'description' => 'Print the plan and the policy the AWS credentials need to set it up, using the default for each step not given. Sets up nothing.',
        ];

        return [
            'description' => 'Sets up Redshift for OWA with the AWS credentials OWA runs with: creates a Redshift Serverless namespace, workgroup and case-insensitive database (use=new), or takes a workgroup or cluster that exists (use=workgroup, use=cluster); sets up the S3 bucket builds load from by COPY; and sets the Redshift page to them. use=new logs in as OWA\'s AWS identity. Steps by use: new: region namespace workgroup database capacity max-capacity subnets security-group limit bucket; workgroup: region workgroup login database bucket; cluster: region cluster login database bucket. In a terminal it asks each step not given, then asks before setting anything up; with no terminal every step of the use must be given.',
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

        // These defaults depend on the AWS page or the use; the usage says how.
        $default = [
            'bucket' => 'keep when the AWS page names a bucket, else create',
            'login'  => 'iam for a workgroup; a cluster has none',
        ][ $step ] ?? Provision::defaults()[ $step ];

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

        $dry   = (bool) $this->param( 'dry-run' );
        $given = [];

        foreach ( Provision::STEPS as $step ) {

            $value = $this->param( $step );

            if ( $value !== null && (string) $value !== '' ) {

                $given[ $step ] = trim( (string) $value );
            }
        }

        // use= is not required: new unless given, or asked when other steps are.
        $use     = in_array( $given['use'] ?? '', Provision::USES, true ) ? $given['use'] : 'new';
        $missing = array_values( array_diff( Provision::steps( $use ), array_keys( $given ), [ 'use' ] ) );
        $ask     = $missing && ! $dry && $this->interactive();

        if ( $missing && ! $dry && ! $ask ) {

            return $this->usageError( sprintf( 'Nothing was set up. With no terminal to ask in, give every step of use=%s: %s.',
                $use, implode( ' ', array_map( static fn ( $step ) => $step . '=', $missing ) ) ) );
        }

        $answers   = [];
        $problems  = [];
        $provision = null;
        $steps     = Provision::steps( $use );

        for ( $i = 0; $i < count( $steps ); $i++ ) {

            $step     = $steps[ $i ];
            $defaults = Provision::defaults( $answers['use'] ?? 'new' );

            while ( true ) {

                $value = $given[ $step ] ?? ( $ask ? $this->ask( $step, $defaults[ $step ] ) : $defaults[ $step ] );

                if ( $value === null ) {

                    return $this->fail( 'Nothing was set up: no answer was given.' );
                }

                $problem = $value === '' ? 'An answer is needed.' : Provision::formProblem( $step, $value, $answers );

                // A database is checked by logging in to it: not with a login already refused.
                if ( $problem === '' && $step !== 'use' && ! ( $problems && $step === 'database' ) ) {

                    $provision ??= new Provision( $step === 'region' ? $value : $answers['region'] );
                    $problem     = $provision->awsProblem( $step, $value, $answers );
                }

                if ( $problem === '' ) {

                    $answers[ $step ] = $value;

                    break;
                }

                if ( ! $ask || isset( $given[ $step ] ) ) {

                    $problems[] = sprintf( '%s=%s: %s', $step, $value, $problem );

                    if ( in_array( $step, [ 'use', 'region', 'subnets' ], true ) ) {

                        // What follows is asked in, or of, what this would have found.
                        return $this->problems( $problems, $answers );
                    }

                    $answers[ $step ] = $value;

                    break;
                }

                $this->say( $problem );
            }

            if ( $step === 'use' ) {

                $steps = Provision::steps( $answers['use'] );
                $other = array_values( array_diff( array_keys( $given ), $steps ) );

                if ( $other ) {

                    return $this->usageError( sprintf( 'Nothing was set up. use=%s takes no %s.', $answers['use'],
                        implode( ' ', array_map( static fn ( $step ) => $step . '=', $other ) ) ) );
                }
            }
        }

        if ( $problems ) {

            return $this->problems( $problems, $answers );
        }

        $this->write( $provision->plan( $answers ) );

        if ( $dry ) {

            $this->write( [ '', 'Nothing was set up (--dry-run). While it runs, the AWS credentials need this policy, which grants nothing in IAM:',
                Provision::policy( $answers, $provision->bucketName( $answers ) ) ] );

            return;
        }

        if ( $ask && ! $this->confirm() ) {

            $this->write( 'Nothing was set up.' );

            return;
        }

        $result = $provision->create( $answers, function ( $line ) {

            $this->write( $line );
        } );

        if ( ! $result['ok'] ) {

            $lines = [ sprintf( 'Setting it up failed: %s', $result['error'] ) ];

            if ( Provision::needsServiceLinkedRole( $result['error'] ) ) {

                $lines[] = 'This account has no service-linked role for Redshift yet. Someone allowed to create IAM roles runs, once:';
                $lines[] = '  ' . Provision::SERVICE_LINKED_ROLE;

            } elseif ( self::awsRefused( $result['error'] ) ) {

                $lines[] = 'While it runs, the AWS credentials need this policy, which grants nothing in IAM:';
                $lines[] = Provision::policy( $answers, $provision->bucketName( $answers ) );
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

        $bucket = $provision->bucketName( $answers );

        $this->write( [
            $answers['use'] === 'new'
                ? sprintf( 'Created namespace %s, workgroup %s and database %s in %s, set up the S3 working area in %s, and set the Redshift page to them.',
                    $answers['namespace'], $answers['workgroup'], $answers['database'], $answers['region'], $bucket )
                : sprintf( 'Set up the S3 working area in %s, and set the Redshift page to %s %s, database %s, in %s.', $bucket,
                    $answers['use'], $answers[ $answers['use'] ], $answers['database'], $answers['region'] ),
            $queued ? 'The access check is queued; the Redshift page shows its outcome.' : 'Run cmd=redshift-check to check access.',
            '',
            'Reports and builds need this policy on OWA\'s AWS identity. The policy this run needed can be removed:',
            Redshift::dataApiPolicy( $result['workgroup_arn'] ),
        ], 'notice' );
    }

    /**
     * Stop with the answers' problems; with the policy the run needs when
     * AWS refused a check.
     *
     * @param list<string>          $problems
     * @param array<string, string> $answers
     * @return mixed
     */
    private function problems( array $problems, array $answers ) {

        $lines = array_merge( [ 'Nothing was set up.' ], $problems );

        if ( self::awsRefused( implode( "\n", $problems ) ) && isset( $answers['region'] ) ) {

            $lines[] = 'While it runs, the AWS credentials need this policy, which grants nothing in IAM:';
            $lines[] = Provision::policy( $answers, (string) \OWA\Core\Aws::s3Bucket( \OWA\Module\Redshift\Classes\RedshiftStore::S3_MODULE ) );
        }

        return $this->usageError( implode( "\n", $lines ) );
    }

    /**
     * Whether AWS refused for want of a permission.
     *
     * @param string $error
     * @return bool
     */
    private static function awsRefused( $error ) {

        foreach ( [ 'AccessDenied', 'not authorized', 'S3 refused it' ] as $sign ) {

            if ( stripos( (string) $error, $sign ) !== false ) {

                return true;
            }
        }

        return false;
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
     * "Set it up? [no]": only yes or y sets it up.
     *
     * @return bool
     */
    protected function confirm() {

        $this->prompt( 'Set it up? [no]: ' );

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
