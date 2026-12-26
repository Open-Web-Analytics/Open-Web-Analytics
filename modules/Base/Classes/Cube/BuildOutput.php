<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * One built batch of a Property's cube, waiting to be loaded into its stores.
 *
 * It describes itself, with no record kept elsewhere: the Property, the days
 * and when the build began are in its name. It is held in up to two places,
 * each named the same way:
 *
 *   table  owa_co_<property>_<start>_<less_than>_<built_at, base 36>, in the
 *          database the build runs on, for a store there (Store::takesTable());
 *   files  <export dir>/<property>/<start>_<less_than>_<built_at>/, a
 *          gzipped JSON-lines file per dataset (Export), for a store
 *          elsewhere (Store::wantsFile()).
 *
 * A store that takes the table consumes it -- EXCHANGE PARTITION leaves the
 * partition's previous rows there -- so the files are written before any
 * load is queued.
 *
 * @phpstan-import-type Span from \OWA\Core\Db
 */
final class BuildOutput {

    /** Before the Property's id in an output table's name. */
    const TABLE_PREFIX = 'owa_co_';

    /** @var string */
    public $property_id;

    /** @var Span */
    public $span;

    /** @var int microseconds: when the build began, stamped on every row */
    public $built_at;

    /**
     * @param int|string                                      $property_id
     * @param array{start: int|string, less_than: int|string} $span its days; the name is made from the first
     * @param int                                             $built_at
     */
    public function __construct( $property_id, array $span, $built_at ) {

        $this->property_id = (string) $property_id;
        $this->span        = [ 'name' => 'p' . (int) $span['start'], 'start' => (string) (int) $span['start'],
                               'less_than' => (string) (int) $span['less_than'] ];
        $this->built_at    = (int) $built_at;
    }

    /** @return string the name both places share, after the Property */
    public function key() {

        return sprintf( '%d_%d_%s', (int) $this->span['start'], (int) $this->span['less_than'], base_convert( (string) $this->built_at, 10, 36 ) );
    }

    /** @return string */
    public function table() {

        return self::TABLE_PREFIX . $this->property_id . '_' . $this->key();
    }

    /** @return string the directory of its files, ending in '/' */
    public function dir() {

        return Export::root() . $this->property_id . '/' . $this->key() . '/';
    }

    /**
     * Whether another output's days include all of this one's.
     *
     * @param BuildOutput $other
     * @return bool
     */
    public function isWithin( BuildOutput $other ) {

        return (int) $other->span['start'] <= (int) $this->span['start']
            && (int) $other->span['less_than'] >= (int) $this->span['less_than'];
    }

    /**
     * The output a key names, or null.
     *
     * @param string $property_id
     * @param string $key <start>_<less_than>_<built_at, base 36>
     * @return BuildOutput|null
     */
    public static function fromKey( $property_id, $key ) {

        if ( ! preg_match( '/^(\d{8})_(\d{8})_([0-9a-z]{1,13})$/', (string) $key, $m ) || (int) $m[1] >= (int) $m[2] ) {

            return null;
        }

        return new self( $property_id, [ 'start' => $m[1], 'less_than' => $m[2] ], (int) base_convert( $m[3], 36, 10 ) );
    }
}
