<?php
namespace OWA\Module\Domstream\Controller;

/**
 * GET domstream/v1/domstreams: one recording, for the player, signed in by
 * the player's overlay token alone (PlayerLauncher).
 *
 * Its chunks' samples in seq order, as one list, with the viewport of the
 * first chunk. The report builds the list of recordings itself; this serves
 * only playback, from the overlay session on the recorded page.
 */
class DomstreamsRestController extends \OWA\Core\AdminController {

    // view_reports, and access to the Property of the Profile the request names.
    use \OWA\Core\PropertyScopedAccess;

    public function __construct( $params ) {

        parent::__construct( $params );
        $this->setRequiredCapability( 'view_reports' );

        // The player runs on the recorded page, which holds no OWA session.
        $this->setAuthMethods( [ 'overlay_token' ] );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function params() {

        return [
            'siteId' => [
                'type'        => 'profile',
                'required'    => true,
                'description' => 'The Profile the recording was made on.',
            ],
            'recording_id' => [
                'type'        => 'string',
                'value'       => '<id>',
                'pattern'     => '/^[1-9][0-9]{0,18}$/',
                'pattern_problem' => \OWA\Core\CoreAPI::t( 'A recording id is a whole number.' ),
                'required'    => true,
                'description' => 'The recording.',
            ],
            'propertyId' => [
                'type'        => 'property',
                'description' => 'siteId\'s Property. A Profile of another Property is refused.',
            ],
            'overlayToken' => [
                'type'        => 'string',
                'value'       => '<token>',
                'description' => 'The credential of a recording player\'s link.',
            ],
        ];
    }

    /**
     * The reporting period the player's link carries (Template::makeOverlayApiLink()
     * adds the report's state), which a recording does not depend on.
     *
     * @return array<string, string>
     */
    public static function passThroughParams() {

        $carried = array_diff( \OWA\Core\View::LINK_STATE_KEYS, array_keys( self::params() ) );

        return array_fill_keys( $carried, 'Carried by the recording player\'s link, with the report\'s period.' );
    }

    public function action() {

        $this->set( 'response', self::recording( (string) $this->param( 'siteId' ), (string) $this->param( 'recording_id' ) ) );
    }

    /** Chunks read in one statement. */
    const READ_BATCH = 200;

    /** The most samples a playback holds; a longer recording is cut there, with `truncated`. */
    const MAX_SAMPLES = 50000;

    /**
     * A recording's samples, read a batch of chunks at a time, up to
     * Chunk::MAX_SEQ chunks and MAX_SAMPLES samples.
     *
     * @param  string $site_id
     * @param  string $recording_id
     * @return array{recording_id: string, viewport_w: int|null, viewport_h: int|null, samples: list<mixed>, truncated: bool}
     */
    public static function recording( $site_id, $recording_id ) {

        $out = [
            'recording_id' => $recording_id,
            'viewport_w'   => null,
            'viewport_h'   => null,
            'samples'      => [],
            'truncated'    => false,
        ];

        if ( ! preg_match( '/^[1-9][0-9]{0,18}$/', $recording_id ) ) {

            return $out;
        }

        $chunk   = \OWA\Core\CoreAPI::entityFactory( 'domstream.domstream_chunk' );
        $payload = \OWA\Core\CoreAPI::entityFactory( 'domstream.domstream_payload' );

        /*
         * The chunk table's composite index finds the recording; the join
         * repeats yyyymmdd so each payload lookup prunes to its partition.
         * Chunks past Chunk::MAX_SEQ, stored before ingest refused them, are
         * not read.
         */
        $sql = sprintf(
            'SELECT c.seq, c.viewport_w, c.viewport_h, p.payload FROM %s c'
            . ' JOIN %s p ON p.id = c.id AND p.yyyymmdd = c.yyyymmdd'
            . ' WHERE c.site_id = ? AND c.recording_id = ? AND c.seq > ? AND c.seq <= %d ORDER BY c.seq ASC LIMIT %d',
            $chunk->getTableName(), $payload->getTableName(),
            \OWA\Module\Domstream\Classes\Chunk::MAX_SEQ, static::READ_BATCH );

        $after = 0;

        do {

            $rows = (array) \OWA\Core\CoreAPI::dbSingleton()->get_results( $sql, [ $site_id, $recording_id, $after ] );

            foreach ( $rows as $row ) {

                $row   = (array) $row;
                $after = (int) $row['seq'];

                if ( $out['viewport_w'] === null ) {

                    $out['viewport_w'] = $row['viewport_w'] === null ? null : (int) $row['viewport_w'];
                    $out['viewport_h'] = $row['viewport_h'] === null ? null : (int) $row['viewport_h'];
                }

                $json    = @gzdecode( (string) $row['payload'] );
                $samples = $json === false ? null : json_decode( $json, true );

                if ( ! is_array( $samples ) ) {

                    continue;
                }

                foreach ( $samples as $sample ) {

                    if ( count( $out['samples'] ) >= static::MAX_SAMPLES ) {

                        $out['truncated'] = true;

                        return $out;
                    }

                    $out['samples'][] = $sample;
                }
            }

        } while ( count( $rows ) === static::READ_BATCH );

        return $out;
    }

    public function success() {

        $this->restResponse( 200, 'response' );
    }

    public function errorAction() {

        $this->restResponse( 422, 'response' );
    }
}
