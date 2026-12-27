<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * The store of a Property whose cube has nowhere to be read from: no store is
 * active for it, or none that is can be reached. It holds no cube, so the
 * Property's reports say they are not ready, and it accepts no writes.
 *
 * @phpstan-import-type Span from \OWA\Core\Db
 */
class UnavailableStore implements Store {

    /** @var string */
    protected $property_id;

    /**
     * @param int|string $property_id
     */
    public function __construct( $property_id ) {

        $this->property_id = (string) $property_id;
    }

    public function propertyId() {

        return $this->property_id;
    }

    public function table() {

        return Cubes::tableFor( $this->property_id );
    }

    public function reader() {

        return \OWA\Core\CoreAPI::dbSingleton();
    }

    public function exists() {

        return false;
    }

    public function create() {

        return false;
    }

    public function replaceRefusal() {

        return sprintf( 'Property %s has no cube store that is active and can be reached.', $this->property_id );
    }

    public function spans() {

        return [];
    }

    public function coverFrom( $day ) {

        return [ 'added' => [], 'start' => null, 'covered' => false ];
    }

    public function builtAt( array $span ) {

        return null;
    }

    public function holdsDaysBefore( array $span, $day ) {

        return false;
    }

    public function firstDay( array $sites ) {

        return null;
    }

    public function countsByDay( $from, $to ) {

        return [];
    }

    public function outsideSpans() {

        return [ 'name' => '', 'rows' => 0 ];
    }

    public function createStaging( $name ) {

        return false;
    }

    public function takesTable() {

        return false;
    }

    public function wantsFile() {

        return false;
    }

    public function load( BuildOutput $output ) {

        return $this->replaceRefusal();
    }

    /** Nothing is ever kept. */
    public function finish() {

        return self::REPLACED;
    }

    public function columns( $prefix = '' ) {

        return [];
    }

    public function alterColumns( array $add, array $drop ) {

        return false;
    }

    /** Nothing to keep in shape. */
    public function optimize( array $options, callable $report ) {

        return true;
    }

    public function pruneBefore( $day ) {

        return 0;
    }
}
