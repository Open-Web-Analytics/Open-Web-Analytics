<?php
namespace OWA\Module\Sqs\Classes;

/**
 * The tracking intake on AWS SQS, mirroring the file queue
 * (Base\Classes\FileEventQueue): a main queue with a dead-letter queue, a
 * receive limit the queue enforces (here, the redrive policy itself), and
 * one-time replay through the contract.
 *
 *   send        SendMessage; a delay past 900 s is cut to 900, SQS's longest
 *   receive     ReceiveMessage, ten at a time, until $max or nothing comes
 *   ack         DeleteMessage
 *   release     ChangeMessageVisibility, at most 12 hours
 *   deadLetter  SendMessage to the dead-letter queue, then DeleteMessage
 *
 * One difference from the file queue: RETENTION. SQS keeps a message at most
 * fourteen days, and both queues are set to that; the file queue keeps one
 * until it is ingested. A dead letter that is not replayed within fourteen
 * days is deleted by SQS.
 *
 * A queue's URL holds the account id -- SQS names are unique per account and
 * region -- so it comes from what is known before asking: OWA_SQS_QUEUE_URL,
 * the install that provisioned it has it in the sqs.provisioned setting, and
 * credentials that carry their account id let it be built locally
 * (Sqs::urlFromCredentials()). Otherwise GetQueueUrl, once per process.
 *
 * Queues are created by the install that drains them, never by log.php: on a
 * collector a missing queue is a failed send, and the beacon goes to the
 * file intake (TrackerIngest::send()).
 */
class SqsQueue implements \OWA\Core\IntakeQueue {

    /** SQS's longest retention, for both queues. */
    const RETENTION = 1209600;

    /** SQS's longest delay on SendMessage. */
    const MAX_DELAY = 900;

    /** SQS's longest visibility timeout. */
    const MAX_VISIBILITY = 43200;

    /** How long a received message is hidden by default: longer than a drain runs. */
    const VISIBILITY = 300;

    /**
     * The largest body sent: SQS's 256 KiB message limit, less room for the
     * message attributes, which count towards it.
     */
    const MAX_BODY_BYTES = 261120;

    /** @var string */
    private $name;

    /** @var int|null */
    private $max_receives;

    /** @var bool */
    private $is_dead_letter;

    /** @var SqsQueue|null */
    private $dlq;

    /** @var string|null */
    private $url;

    /** @var string|null */
    private $last_error;

    /**
     * @param  array{is_dead_letter?: bool, name?: string, max_receives?: int} $map
     */
    public function __construct( $map = [] ) {

        $this->is_dead_letter = ! empty( $map['is_dead_letter'] );
        $this->name           = (string) ( $map['name'] ?? Sqs::queueName() );
        $this->max_receives   = $this->is_dead_letter ? null
            : max( 1, (int) ( $map['max_receives'] ?? \OWA\Module\Base\Classes\TrackerIngest::MAX_RECEIVES ) );
    }

    /** @return string */
    public function name() {

        return $this->name;
    }

    /** @return string|null what the last call that failed said */
    public function lastError() {

        return $this->last_error;
    }

    /**
     * Forget the last failure, so lastError() speaks for what follows.
     *
     * @return void
     */
    public function clearLastError() {

        $this->last_error = null;
    }

    /** @return int the largest envelope, JSON-encoded, that send() accepts */
    public function maxMessageBytes() {

        return self::MAX_BODY_BYTES;
    }

    // ---------------------------------------------------------------------
    // The contract
    // ---------------------------------------------------------------------

    /**
     * Create the dead-letter queue, then the main queue with its redrive
     * policy pointing there. CreateQueue returns the queue that exists when
     * the attributes match; when they do not -- a limit changed -- they are
     * set on it instead.
     */
    public function provision() {

        $dlq = $this->deadLetterQueue();

        if ( $dlq && ! $dlq->provision() ) {

            $this->last_error = $dlq->lastError();

            return false;
        }

        $attributes = [
            'MessageRetentionPeriod' => (string) self::RETENTION,
            'VisibilityTimeout'      => (string) self::VISIBILITY,
        ];

        if ( $dlq ) {

            $arn = $this->call( function ( $c ) use ( $dlq ) {
                return $c->getQueueAttributes( [ 'QueueUrl' => $dlq->url( false ), 'AttributeNames' => [ 'QueueArn' ] ] );
            }, false );

            if ( ! $arn ) {

                return false;
            }

            $attributes['RedrivePolicy'] = json_encode( [
                'deadLetterTargetArn' => $arn['Attributes']['QueueArn'],
                'maxReceiveCount'     => $this->max_receives,
            ] );
        }

        $created = $this->call( function ( $c ) use ( $attributes ) {

            try {

                return $c->createQueue( [ 'QueueName' => $this->name, 'Attributes' => $attributes ] );

            } catch ( \Aws\Sqs\Exception\SqsException $e ) {

                if ( $e->getAwsErrorCode() !== 'QueueAlreadyExists' && $e->getAwsErrorCode() !== 'QueueNameExists' ) {

                    throw $e;
                }

                $url = $c->getQueueUrl( [ 'QueueName' => $this->name ] )['QueueUrl'];
                $c->setQueueAttributes( [ 'QueueUrl' => $url, 'Attributes' => $attributes ] );

                return [ 'QueueUrl' => $url ];
            }
        }, false );

        if ( ! $created ) {

            return false;
        }

        $this->remember( $created['QueueUrl'] );

        return true;
    }

    /**
     * @param  array<string, mixed> $envelope
     * @param  int                  $delay
     * @param  bool                 $replayed
     * @return bool
     */
    public function send( array $envelope, $delay = 0, $replayed = false ) {

        $body = json_encode( $envelope, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );

        if ( $body === false ) {

            return false;
        }

        if ( strlen( $body ) > self::MAX_BODY_BYTES ) {

            $this->last_error = sprintf( 'A message of %d bytes is over the %d-byte limit.', strlen( $body ), self::MAX_BODY_BYTES );

            return false;
        }

        $attributes = $replayed ? [ 'owa_replayed' => '1' ] : [];

        return $this->sendBody( $body, (int) $delay, $attributes );
    }

    public function receive( $max, $visibility ) {

        $max        = max( 1, (int) $max );
        $visibility = min( self::MAX_VISIBILITY, max( 0, (int) $visibility ) );
        $messages   = [];

        while ( count( $messages ) < $max ) {

            $got = $this->call( function ( $c ) use ( $max, $messages, $visibility ) {
                return $c->receiveMessage( [
                    'QueueUrl'              => $this->url(),
                    'MaxNumberOfMessages'   => min( 10, $max - count( $messages ) ),
                    'VisibilityTimeout'     => $visibility,
                    'WaitTimeSeconds'       => 0,
                    'AttributeNames'        => [ 'ApproximateReceiveCount' ],
                    'MessageAttributeNames' => [ 'All' ],
                ] );
            } );

            $batch = $got ? (array) ( $got['Messages'] ?? [] ) : [];

            if ( ! $batch ) {

                break;
            }

            foreach ( $batch as $m ) {

                $messages[] = self::message( $m );
            }
        }

        return $messages;
    }

    /**
     * @return bool
     */
    public function ack( \OWA\Core\IntakeMessage $message ) {

        return (bool) $this->call( fn ( $c ) => $c->deleteMessage(
            [ 'QueueUrl' => $this->url(), 'ReceiptHandle' => $message->receipt ] ) );
    }

    /**
     * @param  int $delay seconds
     * @return bool
     */
    public function release( \OWA\Core\IntakeMessage $message, $delay ) {

        return (bool) $this->call( fn ( $c ) => $c->changeMessageVisibility( [
            'QueueUrl'          => $this->url(),
            'ReceiptHandle'     => $message->receipt,
            'VisibilityTimeout' => min( self::MAX_VISIBILITY, max( 0, (int) $delay ) ),
        ] ) );
    }

    /**
     * @param  string $reason
     * @return bool
     */
    public function deadLetter( \OWA\Core\IntakeMessage $message, $reason ) {

        $dlq = $this->deadLetterQueue();

        if ( ! $dlq ) {

            return false;
        }

        $attributes = [ 'owa_reason' => (string) $reason, 'owa_dead_at' => (string) time() ];

        if ( $message->replayed ) {

            $attributes['owa_replayed'] = '1';
        }

        // The body as it was: an envelope, or a message that never decoded.
        $body = $message->envelope !== null
            ? json_encode( $message->envelope, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE )
            : $message->raw;

        if ( ! $dlq->sendBody( (string) $body, 0, $attributes ) ) {

            $this->last_error = $dlq->lastError();

            return false;
        }

        return $this->ack( $message );
    }

    /** @return self|null */
    public function deadLetterQueue() {

        if ( $this->is_dead_letter ) {

            return null;
        }

        if ( ! $this->dlq ) {

            $this->dlq = new self( [ 'name' => Sqs::deadLetterName( $this->name ), 'is_dead_letter' => true ] );
        }

        return $this->dlq;
    }

    /** One GetQueueAttributes call: nothing visible. Approximate, as SQS says. */
    public function isProbablyEmpty() {

        $a = $this->attributes( [ 'ApproximateNumberOfMessages' ] );

        return $a !== null && (int) ( $a['ApproximateNumberOfMessages'] ?? 0 ) === 0;
    }

    /**
     * Messages waiting, visible or not: the sum of ApproximateNumberOfMessages,
     * ...NotVisible and ...Delayed.
     *
     * oldest_age is always null. SQS reports the oldest message's age only as
     * the CloudWatch metric ApproximateAgeOfOldestMessage, not as a queue
     * attribute, and this module talks to SQS alone; an alarm on that metric
     * is how a stalled drain is caught.
     *
     * When the attributes cannot be read, messages is null and error says why.
     *
     * @return array{messages: int|null, oldest_age: null, error: string|null}
     */
    public function stats() {

        $a = $this->attributes( [ 'ApproximateNumberOfMessages', 'ApproximateNumberOfMessagesNotVisible',
                                       'ApproximateNumberOfMessagesDelayed' ] );

        return [
            'messages'   => $a === null ? null : array_sum( array_map( 'intval', $a ) ),
            'oldest_age' => null,
            'error'      => $a === null ? (string) ( $this->last_error ?: \OWA\Core\CoreAPI::t( 'no answer' ) ) : null,
        ];
    }

    /**
     * What cmd=server-check reports, from one GetQueueAttributes call: the
     * approximate number of messages waiting, visible or not, and the
     * redrive policy. Receives nothing.
     *
     * When the attributes cannot be read, messages is null and error says
     * why. dead_letter and max_receives are null when the queue has no
     * redrive policy.
     *
     * @return array{messages: int|null, dead_letter: string|null, max_receives: int|null, error: string|null}
     */
    public function describe() {

        $a = $this->attributes( [ 'ApproximateNumberOfMessages', 'ApproximateNumberOfMessagesNotVisible',
                                  'ApproximateNumberOfMessagesDelayed', 'RedrivePolicy' ] );

        if ( $a === null ) {

            return [ 'messages' => null, 'dead_letter' => null, 'max_receives' => null,
                     'error' => (string) ( $this->last_error ?: \OWA\Core\CoreAPI::t( 'no answer' ) ) ];
        }

        $redrive = json_decode( (string) ( $a['RedrivePolicy'] ?? '' ), true );
        $arn     = is_array( $redrive ) ? (string) ( $redrive['deadLetterTargetArn'] ?? '' ) : '';

        unset( $a['RedrivePolicy'] );

        return [
            'messages'     => array_sum( array_map( 'intval', $a ) ),
            // The queue's name is the ARN's last field.
            'dead_letter'  => $arn !== '' ? substr( $arn, strrpos( $arn, ':' ) + 1 ) : null,
            'max_receives' => is_array( $redrive ) && isset( $redrive['maxReceiveCount'] ) ? (int) $redrive['maxReceiveCount'] : null,
            'error'        => null,
        ];
    }

    /** @return int|null the receive limit this queue's redrive policy is created with */
    public function maxReceives() {

        return $this->max_receives;
    }

    // ---------------------------------------------------------------------
    // The rest
    // ---------------------------------------------------------------------

    /**
     * The queue's URL: OWA_SQS_QUEUE_URL, else what provisioning recorded,
     * else built from the credentials' account id, else GetQueueUrl. A queue
     * that does not exist yet is provisioned, when $provision allows and this
     * is not log.php, as the file queue makes its directories on first use.
     *
     * @param  bool $provision
     * @return string|null
     */
    public function url( $provision = true ) {

        if ( $this->url ) {

            return $this->url;
        }

        $known = $this->knownUrl();

        if ( $known ) {

            return $this->url = $known;
        }

        try {

            $this->url = Sqs::client()->getQueueUrl( [ 'QueueName' => $this->name ] )['QueueUrl'];

        } catch ( \Aws\Sqs\Exception\SqsException $e ) {

            $missing = in_array( $e->getAwsErrorCode(),
                [ 'AWS.SimpleQueueService.NonExistentQueue', 'QueueDoesNotExist' ], true );

            if ( $missing && $provision && ! Sqs::isLogger() && $this->provision() ) {

                return $this->url;
            }

            $this->last_error = $missing && Sqs::isLogger()
                ? 'The queue does not exist. Create it with cmd=tracker-ingest-provision on the install that drains it.'
                : ( $e->getAwsErrorMessage() ?: $e->getMessage() );

            return null;

        } catch ( \Throwable $t ) {

            // The network, the credential chain: anything, on log.php's path, is a failed lookup.
            $this->last_error = $t->getMessage();

            return null;
        }

        return $this->url;
    }

    /**
     * The URL without asking SQS: OWA_SQS_QUEUE_URL, the provisioning record when it names this queue, else from the credentials.
     *
     * @return string|null
     */
    private function knownUrl() {

        $configured = Sqs::configuredUrlFor( $this->name );

        if ( $configured !== null ) {

            return $configured;
        }

        $record = (array) \OWA\Core\CoreAPI::getSetting( 'sqs', 'provisioned' );

        if ( ! empty( $record['ok'] ) ) {

            foreach ( [ $record['main'] ?? null, $record['dlq'] ?? null ] as $url ) {

                if ( $url && basename( (string) parse_url( $url, PHP_URL_PATH ) ) === $this->name ) {

                    return $url;
                }
            }
        }

        return Sqs::urlFromCredentials( $this->name );
    }

    /**
     * Keep the URL provisioning returned, for this object.
     *
     * @param  string $url
     * @return void
     */
    private function remember( $url ) {

        $this->url = (string) $url;
    }

    /**
     * @param  list<string> $names
     * @return array<string, string>|null attribute => value
     */
    private function attributes( array $names ) {

        $got = $this->call( fn ( $c ) => $c->getQueueAttributes(
            [ 'QueueUrl' => $this->url(), 'AttributeNames' => $names ] ) );

        return $got ? (array) ( $got['Attributes'] ?? [] ) : null;
    }

    /**
     * SendMessage with a body as it stands.
     *
     * @param  string                $body
     * @param  int                   $delay seconds
     * @param  array<string, string> $attributes name => value
     * @return bool
     */
    private function sendBody( $body, $delay, array $attributes ) {

        $args = [
            'MessageBody'  => (string) $body,
            'DelaySeconds' => min( self::MAX_DELAY, max( 0, (int) $delay ) ),
        ];

        foreach ( $attributes as $k => $v ) {

            $args['MessageAttributes'][ $k ] = [ 'DataType' => 'String', 'StringValue' => (string) $v ];
        }

        // The URL inside the call, which has already resolved it or given up.
        return (bool) $this->call( fn ( $c ) => $c->sendMessage( [ 'QueueUrl' => $this->url ] + $args ) );
    }

    /**
     * A received SQS message as the contract's.
     *
     * @param  array<string, mixed> $m a message as ReceiveMessage gives it
     * @return \OWA\Core\IntakeMessage
     */
    private static function message( array $m ) {

        $attr = function ( $name ) use ( $m ) {
            return $m['MessageAttributes'][ $name ]['StringValue'] ?? null;
        };

        $envelope = json_decode( (string) ( $m['Body'] ?? '' ), true );

        return new \OWA\Core\IntakeMessage(
            (string) $m['ReceiptHandle'],
            is_array( $envelope ) ? $envelope : null,
            (int) ( $m['Attributes']['ApproximateReceiveCount'] ?? 1 ),
            (string) ( $m['Body'] ?? '' ),
            $attr( 'owa_replayed' ) === '1',
            $attr( 'owa_reason' ),
            $attr( 'owa_dead_at' ) );
    }

    /**
     * One SDK call, its failure recorded rather than thrown: a beacon that
     * cannot be queued must not take log.php down with it.
     *
     * @param  callable $fn
     * @param  bool     $needs_url  false for provision()'s own calls, which make the queue
     * @return (\Aws\Result&iterable<string, mixed>)|array<string, mixed>|null what $fn returned: the SDK's result,
     *         or provision()'s own array; null on failure
     */
    private function call( callable $fn, $needs_url = true ) {

        try {

            if ( $needs_url && $this->url === null && ! $this->url() ) {

                \OWA\Core\CoreAPI::warning( sprintf( 'SQS %s: %s', $this->name, $this->last_error ?: 'no queue URL' ) );

                return null;
            }

            return $fn( Sqs::client() );

        } catch ( \Aws\Exception\AwsException $e ) {

            $this->last_error = $e->getAwsErrorMessage() ?: $e->getMessage();

        } catch ( \Throwable $t ) {

            $this->last_error = $t->getMessage();
        }

        \OWA\Core\CoreAPI::warning( sprintf( 'SQS %s: %s', $this->name, $this->last_error ) );

        return null;
    }
}
