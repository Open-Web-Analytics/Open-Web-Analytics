<?php
namespace OWA\Module\Base\Classes\Cube;

/**
 * Turns the cube column definitions into steps, and owns the one map from a
 * logical source to where it actually lives.
 *
 * A definition says `session.tagged_source`. This is the only place that knows
 * it arrives as `s.s_tagged_source` off a window function -- which is what
 * keeps SQL and join aliases out of the config, and what lets the window
 * project only the values something actually references.
 */
class Columns {

    /**
     * Values taken from the session's FIRST event: logical name => the alias
     * the windowed subquery gives it.
     *
     * The window emits only the ones a definition references, so removing the
     * last definition that uses one removes it from the sort as well.
     */
    const SESSION = [
        'page_location'       => 'lp_location',
        'page_path'           => 'lp_path',
        'page_query'          => 'lp_query',
        'page_title'          => 'lp_title',
        'tagged_source'       => 's_tagged_source',
        'tagged_medium'       => 's_tagged_medium',
        'tagged_campaign'     => 's_tagged_campaign',
        'tagged_ad'           => 's_tagged_ad',
        'tagged_search_terms' => 's_tagged_search_terms',
        'referer_host'        => 's_referer_host',
        'ts'                  => 's_ts',
        // The first row's key, which a session-scoped compute step's value is
        // joined on (ComputeStep::SCOPE_SESSION).
        'id'                  => 's_id',
        'yyyymmdd'            => 's_yyyymmdd',
        'prior_touch_source'       => 'pt_source',
        'prior_touch_medium'       => 'pt_medium',
        'prior_touch_campaign'     => 'pt_campaign',
        'prior_touch_ad'           => 'pt_ad',
        'prior_touch_referer_host' => 'pt_referer_host',
        'prior_touch_ts'           => 'pt_ts',
    ];

    /**
     * What an attributed column decides between: the session's own evidence and
     * the visitor's last non-direct touch before it (AttributedStep).
     *
     * Fixed rather than configured. The definitions say how each side is READ;
     * which values make a touch non-direct, and which clock the window runs on,
     * are the definition of the model.
     */
    const ATTRIBUTION = [
        'own'   => [ 'session.tagged_source', 'session.tagged_medium', 'session.tagged_campaign',
            'session.tagged_ad', 'session.referer_host' ],
        'prior' => [ 'session.prior_touch_source', 'session.prior_touch_medium',
            'session.prior_touch_campaign', 'session.prior_touch_ad', 'session.prior_touch_referer_host' ],
        'prior_ts'   => 'session.prior_touch_ts',
        'session_ts' => 'session.ts',
    ];

    /**
     * Tests a definition may name rather than spell.
     *
     * ACQUISITION, NOT THE ROW. `v.visitor_id IS NULL` -- the LEFT JOIN found
     * nothing -- is only a proxy for "we never captured this visitor's
     * acquisition": a user property arriving for a visitor whose acquisition is
     * unknown creates the row, and acq_source would resolve to `direct` rather
     * than the sentinel.
     *
     * acq_ts is written only when an acquisition was actually captured, so it
     * says what the test means. Equivalently: stamp the acq_* columns when
     * acq_ts IS NOT NULL, sentinel otherwise.
     */
    const TESTS = [
        'acquisition.missing' => 'v.acq_ts IS NULL',
    ];

    /** @var array<string, true> logical session name => true, for the ones referenced */
    private $session_used = [];

    /** @var array<string, string> logical source => its SQL, for each host a medium is read from */
    private $listed = [];

    /** @var array<mixed> the definitions: column => its definition, as cube_columns.php gives them */
    private $definitions;

    /**
     * @param array<mixed>|null $definitions column => its definition; defaults to the shipped config
     */
    public function __construct( $definitions = null ) {

        $this->definitions = $definitions === null
            ? (array) \OWA\Core\CoreAPI::loadConf( 'cube_columns.php', 'cube.columns' )
            : (array) $definitions;
    }

    /**
     * The steps, keyed by column, validated against the entity.
     *
     * @param string[] $expected the cube's derived columns
     * @return Step[]
     * @throws \RuntimeException on a column with no definition, or one naming a
     *                           column the cube does not have
     */
    public function steps( array $expected ) {

        $unknown = array_diff( array_keys( $this->definitions ), $expected );

        if ( $unknown ) {

            throw new \RuntimeException( sprintf(
                'cube_columns defines %s, which the cube does not have. Config says how a '
              . 'declared column is filled; it cannot add one.', implode( ', ', $unknown ) ) );
        }

        $missing = array_diff( $expected, array_keys( $this->definitions ) );

        if ( $missing ) {

            throw new \RuntimeException( sprintf(
                'cube_columns has no definition for %s. A column was added to the entity '
              . 'without saying how a build fills it.', implode( ', ', $missing ) ) );
        }

        $steps = [];

        foreach ( $expected as $column ) {

            $steps[ $column ] = $this->step( $column, (array) $this->definitions[ $column ] );
        }

        return $steps;
    }

    /**
     * The hosts a medium is read from, which the site lists classify: logical
     * source => its SQL in the build statement.
     *
     * The builder collects each one's values from raw or the visitor store
     * before the build statement runs (Builder::writeLists()).
     *
     * @return array<string, string>
     */
    public function listedSources() {

        return $this->listed;
    }

    /**
     * Which session values the definitions referenced.
     *
     * @return array<string, string> logical name => window alias
     */
    public function sessionSources() {

        $used = [];

        foreach ( array_keys( $this->session_used ) as $name ) {

            $used[ $name ] = self::SESSION[ $name ];
        }

        return $used;
    }

    /**
     * @param string $column
     * @param array<mixed> $definition  one column's definition: kind and what that kind reads
     * @return Step
     * @throws \RuntimeException
     */
    private function step( $column, array $definition ) {

        $kind = isset( $definition['kind'] ) ? (string) $definition['kind'] : '';

        switch ( $kind ) {

            case 'copy':
                return new CopyStep( $column,
                    $this->resolve( $definition['from'] ),
                    $this->join( $definition['from'] ),
                    ! empty( $definition['text'] ),
                    $this->test( $definition ) );

            case 'source':
                return new SourceStep( $column,
                    $this->resolve( $definition['tag'] ),
                    $this->resolve( $definition['host'] ),
                    $this->join( $definition['tag'] ),
                    $this->test( $definition ) );

            case 'medium':
                return new MediumStep( $column,
                    $this->resolve( $definition['tag'] ),
                    $this->listed( $definition['host'] ),
                    $this->join( $definition['tag'] ),
                    $this->test( $definition ) );

            case 'campaign':
                return new CampaignStep( $column,
                    $this->resolve( $definition['tag'] ),
                    array_map( [ $this, 'resolve' ], (array) $definition['tags'] ),
                    // The same medium as the column beside it, for the placeholder.
                    new MediumStep( $column,
                        $this->resolve( $definition['medium']['tag'] ),
                        $this->listed( $definition['medium']['host'] ),
                        $this->join( $definition['medium']['tag'] ) ),
                    $this->join( $definition['tag'] ),
                    $this->test( $definition ) );

            // The session's own reading, or the visitor's last touch within the
            // lookback; each side read by an ordinary step.
            case 'attributed':
                return new AttributedStep( $column,
                    $this->step( $column, (array) $definition['own'] ),
                    $this->step( $column, (array) $definition['prior'] ),
                    array_map( [ $this, 'resolve' ], self::ATTRIBUTION['own'] ),
                    array_map( [ $this, 'resolve' ], self::ATTRIBUTION['prior'] ),
                    $this->resolve( self::ATTRIBUTION['prior_ts'] ),
                    $this->resolve( self::ATTRIBUTION['session_ts'] ) );

            // From the row's own columns, after the build statement.
            case 'channel':
                return new ChannelStep( $column,
                    (string) $definition['source'], (string) $definition['medium'],
                    (string) $definition['campaign'] );

            case 'is_exit':
                return new IsExitStep( $column );

            case 'is_entrance':
                return new IsEntranceStep( $column );

            case 'new_vs_returning':
                return new NewVsReturningStep( $column );

            case 'page_depth':
                return new PageDepthStep( $column );

            case 'previous_page':
                return new PreviousPageStep( $column );

            case 'next_page':
                return new NextPageStep( $column );

            case 'is_engaged_session':
                return new IsEngagedSessionStep( $column );

            case 'is_deepest_scroll':
                return new IsDeepestScrollStep( $column );

            case 'literal':
                return new LiteralStep( $column, [ $this, 'literalValue' ] );

            case 'compute':
                return $this->computeStep( $column, $definition );
        }

        throw new \RuntimeException( sprintf(
            '%s names cube column kind "%s", which does not exist', $column, $kind ) );
    }

    /**
     * @param string $column
     * @param array<mixed> $definition
     * @return ComputeStep
     * @throws \RuntimeException
     */
    private function computeStep( $column, array $definition ) {

        $class = isset( $definition['class'] ) ? (string) $definition['class'] : '';

        if ( ! class_exists( $class ) ) {

            throw new \RuntimeException( sprintf(
                '%s names compute class %s, which does not exist', $column, $class ) );
        }

        $step = new $class( $column );

        if ( ! $step instanceof ComputeStep ) {

            throw new \RuntimeException( sprintf(
                '%s names %s, which is not a ComputeStep', $column, $class ) );
        }

        // Its fallback may read the window; reads() names RAW columns, which
        // the candidate query projects and the window never sees. A
        // session-scoped step's value is joined on the first row's key.
        $reads = $step->sessionReads();

        if ( $step->scope() === ComputeStep::SCOPE_SESSION ) {

            $reads = array_merge( $reads, [ 'id', 'yyyymmdd' ] );
        }

        foreach ( $reads as $name ) {

            if ( ! isset( self::SESSION[ $name ] ) ) {

                throw new \RuntimeException( sprintf(
                    '%s reads session.%s, which the cube does not carry', $column, $name ) );
            }

            $this->session_used[ $name ] = true;
        }

        return $step;
    }

    /**
     * The only literal the cube has.
     *
     * @return int
     */
    public function literalValue( Context $context ) {

        return $context->built_at;
    }

    /**
     * @param array<mixed> $definition
     * @return string|null
     */
    private function test( array $definition ) {

        if ( empty( $definition['absent'] ) ) {

            return null;
        }

        $name = (string) $definition['absent'];

        if ( ! isset( self::TESTS[ $name ] ) ) {

            throw new \RuntimeException( sprintf( 'unknown cube test "%s"', $name ) );
        }

        return self::TESTS[ $name ];
    }

    /**
     * A logical source to the SQL that reads it.
     *
     * @param string $source
     * @return string
     * @throws \RuntimeException
     */
    private function resolve( $source ) {

        list( $scope, $name ) = $this->split( $source );

        if ( $scope === 'session' ) {

            if ( ! isset( self::SESSION[ $name ] ) ) {

                throw new \RuntimeException( sprintf(
                    'session.%s is not a value the cube carries from a session\'s first event',
                    $name ) );
            }

            $this->session_used[ $name ] = true;

            return Context::SESSION . '.' . self::SESSION[ $name ];
        }

        return ( $scope === 'profile' ? Context::PROFILE : Context::VISITOR ) . '.' . $name;
    }

    /**
     * resolve(), for a host the site lists classify: recorded for
     * listedSources().
     *
     * @param string $source
     * @return string
     * @throws \RuntimeException
     */
    private function listed( $source ) {

        $sql = $this->resolve( $source );

        $this->listed[ (string) $source ] = $sql;

        return $sql;
    }

    /**
     * @param string $source
     * @return string the join alias it lives on
     */
    private function join( $source ) {

        list( $scope, ) = $this->split( $source );

        if ( $scope === 'session' ) {

            return Context::SESSION;
        }

        return $scope === 'profile' ? Context::PROFILE : Context::VISITOR;
    }

    /**
     * @param string $source
     * @return array{string, string} (scope, name)
     * @throws \RuntimeException
     */
    private function split( $source ) {

        $parts = explode( '.', (string) $source, 2 );

        if ( count( $parts ) !== 2 || ! in_array( $parts[0], [ 'session', 'visitor', 'profile' ], true ) ) {

            throw new \RuntimeException( sprintf(
                '"%s" is not a cube source. Name one as session.<value>, visitor.<column> or profile.<column>.',
                $source ) );
        }

        if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $parts[1] ) ) {

            throw new \RuntimeException( sprintf( '"%s" is not a column name', $parts[1] ) );
        }

        return $parts;
    }
}
