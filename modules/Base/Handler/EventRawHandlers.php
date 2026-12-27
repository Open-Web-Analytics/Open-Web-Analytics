<?php
namespace OWA\Module\Base\Handler;

/**
 * v2 ingest: one beacon becomes its rows in owa_event_raw.
 *
 * Registered on the tracking events, for EVERY site.
 *
 * WHAT IT DOES
 *
 *   - Writes owa_event_raw, and the visitor store: a first session's
 *     acquisition, user-scoped properties and the last non-direct touch. No
 *     session upsert, no dimension check-and-create, no foreign keys. Its one
 *     lookup is alreadyIngested(), which finds a redelivered beacon.
 *   - Derives the row id from the event's own content (Classes\V2Event::id),
 *     so a redelivered beacon derives the same ids instead of a second random
 *     one.
 *   - MATERIALIZES events from the beacon. The client sends one event carrying
 *     flags; callbacks on Ingest::TRACKING_EVENTS_PRE_SAVE raise session_start
 *     and first_visit from them, and all of them are saved together. The test
 *     for which side a derivation falls on is whether it is a pure function of
 *     ONE beacon: these are, so they happen at ingest. Acquisition
 *     and session finalisation need other events, so they are the build's.
 *   - Records EVIDENCE and stops. The tagged values are transcribed; whether a
 *     referring host counts as organic search, a social network or a plain
 *     referral is a table that grows and gets corrected, so the reading is
 *     written by a build onto the cube row where a fix can be
 *     re-applied. A verdict is never written where it cannot be corrected.
 */
class EventRawHandlers extends \OWA\Core\Observer {

    /**
     * Whether the event is migrated from a 1.x row (migratedRowFor()): its ids
     * may be negative, and all five of its custom variable slots are kept.
     *
     * @var bool
     */
    private $migrated = false;

    /**
     * The wire prefixes that carry scope, matching the tracker's.
     *
     * Scope lives in the NAME so ingest never has to infer which bag a value
     * belongs to, and the same name in two scopes stays two different things.
     * See Tracker.EVENT_PROPERTY_PREFIX / USER_PROPERTY_PREFIX.
     */
    const EVENT_PROPERTY_PREFIX = 'eps_';

    /** The custom variable slots a 1.x row has. */
    const V1_CUSTOM_VARS = 5;
    const USER_PROPERTY_PREFIX  = 'vps_';

    /**
     * The numeric halves, `epn_` and `vpn_`.
     *
     * A query string carries no types, so a value arrives as text whatever the
     * site set. The prefix is the tracker saying which it meant, and it is the
     * only way to tell 42 from a string that merely looks like one -- a
     * version, a postcode, an order id with leading zeros.
     */
    const EVENT_PROPERTY_NUMBER_PREFIX = 'epn_';
    const USER_PROPERTY_NUMBER_PREFIX  = 'vpn_';

    /**
     * How many custom properties one event may carry, per scope.
     *
     * Kept here and only here: the tracker sets no limit, as it is not the
     * only thing that can post to the endpoint. Those past it are dropped.
     * params is one JSON column on a row already using most of MySQL's
     * 65,535-byte limit, where an over-long row is refused outright rather
     * than truncated.
     */
    const MAX_CUSTOM_PROPERTIES = 25;


    /**
     * @param object $event
     * @return int an OWA_EHS_ handler status
     */
    public function notify( $event ) {

        /*
         * THE SPAM SCORE FIRST, before the set is built. A beacon at or over the
         * install's spam_threshold writes nothing: no row, no session_start or
         * first_visit, no goal event, no visitor store. One under it carries its
         * score, and every event built from it below copies the score. See
         * Classes\Spam\Score.
         */
        if ( ! \OWA\Module\Base\Classes\Spam\Score::admit( $event ) ) {

            return OWA_EHS_EVENT_HANDLED;
        }

        /*
         * The events this beacon will be saved as, the incoming one first. The
         * callbacks decide: materializers append session_start and first_visit,
         * goal marking a goal event per definition met. See Ingest.
         */
        $events = \OWA\Module\Base\Classes\Ingest::at(
            \OWA\Module\Base\Classes\Ingest::TRACKING_EVENTS_PRE_SAVE, [ $event ] );

        return $this->saveTrackingEvents( array_values( (array) $events ), $event );
    }

    /**
     * Save the events one beacon became, in one transaction.
     *
     * @param  list<object> $events    incoming event first
     * @param  object       $incoming  the event as it arrived at this handler
     * @return int an OWA_EHS_ handler status
     */
    protected function saveTrackingEvents( array $events, $incoming ) {

        $rows = [];

        foreach ( $events as $event ) {

            $row = $this->row( $event,
                (string) $event->getEventType() );

            /*
             * An event that cannot say which site, visitor, session or instant it
             * belongs to is dropped by row(). The incoming one dropped means there
             * is nothing to save; a materialized one dropped cannot happen without
             * the incoming one being dropped too, since it holds the same values.
             */
            if ( $row ) {

                $rows[] = $row;
            }
        }

        if ( ! $rows ) {

            return OWA_EHS_EVENT_HANDLED;
        }

        /*
         * IDEMPOTENCE, CHECKED ONCE, BEFORE ANY WRITE.
         *
         * A redelivered beacon derives the same ids, so every insert below
         * would fail on the primary key -- benignly, but indistinguishably from
         * an insert that failed for a real reason. Since the whole set has to
         * land together or not at all, "some inserts failed" cannot be the
         * signal to roll back unless duplicates are excluded first.
         *
         * So ask about the first row. Every row of one beacon is written in one
         * transaction, so the first one being present means all of them are,
         * and the beacon is already ingested. One lookup per beacon.
         */
        if ( $this->alreadyIngested( $rows[0] ) ) {

            \OWA\Core\CoreAPI::debug( 'v2 ingest: beacon already stored, nothing to do.' );

            return OWA_EHS_EVENT_HANDLED;
        }

        return $this->store( $rows, $incoming );
    }

    /**
     * The row one event will be stored as, before anything is written.
     *
     * For a callback on Ingest::TRACKING_EVENTS_PRE_SAVE that decides on what a
     * row WILL hold. Goal conditions name columns, and row() is where a value
     * becomes what its column stores -- `(not set)` becomes NULL, a count
     * becomes an integer -- so a condition tested against the raw property would
     * disagree with the row it describes.
     *
     * @param  object $event
     * @return array<string, mixed>|null  column => value; null when the event cannot be identified
     */
    public static function rowFor( $event ) {

        return ( new self() )->row( $event,
            (string) $event->getEventType() );
    }

    /**
     * rowFor() for an event migrated from a 1.x row.
     *
     * Before 1.x's 64-bit ids (January 2012) a visitor or session id was a
     * crc32, which the tracker and 32-bit PHP stored signed, so half of them
     * are negative. A signed BIGINT holds them, so they are kept: any id
     * FactMigrator::isId() accepts, where a beacon's must be positive. Its
     * five custom variable slots are all kept, whatever maxCustomVars says.
     *
     * @param  object $event
     * @return array<string, mixed>|null  as rowFor()
     */
    public static function migratedRowFor( $event ) {

        $self         = new self();
        $self->migrated = true;

        return $self->row( $event, (string) $event->getEventType() );
    }

    /**
     * Build one raw row -- A MAPPING, NOT A DERIVATION.
     *
     * Every column is one property read off a formed event and coerced to what
     * the column stores. Nothing here works a value out: the registry declares
     * how each property is set and a callback sets it, so this method's whole
     * job is property name -> column name.
     *
     * The rule, and RowIsAMappingTest holds it: if a column exists, a property
     * backs it, and the property's value is what lands there. Two things follow.
     * A column cannot read a property the registry does not declare, which
     * would store NULL on every row. And every event in the
     * set handed to Ingest::TRACKING_EVENTS_PRE_SAVE is complete, so anything
     * wanting to decide something about one listens there rather than being a
     * step in here.
     *
     * Three columns are not a property read, and RowIsAMappingTest lists each
     * with its reason: `id`, a hash OF the properties; `event_type`, the v2 name
     * of the event's type, which the `event_type` property -- what the beacon
     * SENT -- need not be; and `params`, which is by definition everything with
     * no column.
     *
     * @param object $event
     * @param string $name  the v2 event name
     * @return array<string, mixed>|null   column => value; null when the event cannot be identified
     */
    protected function row( $event, $name ) {

        $site_id    = (string) $event->get( 'site_id' );
        $visitor_id = $event->get( 'visitor_id' );
        $session_id = $event->get( 'session_id' );
        $ts         = $event->get( 'ts' );

        /*
         * A row that cannot say which site, visitor, session or instant it
         * belongs to is not an observation. Refused rather than stored with
         * gaps, because the id is derived from exactly these and a missing one
         * would silently collide every such event onto one id.
         */
        if ( ! $site_id || ! $visitor_id || ! $session_id || ! $ts || ! $name ) {

            \OWA\Core\CoreAPI::notice( sprintf(
                'v2 ingest: dropping an event, it carries no %s.',
                ! $site_id ? 'site id' : ( ! $visitor_id ? 'visitor id'
                    : ( ! $session_id ? 'session id'
                    : ( ! $ts ? 'timestamp' : 'event name' ) ) ) ) );

            return null;
        }

        /*
         * The ids are BIGINT columns: a beacon's value that is not a positive
         * integer they hold fails the insert, and the queue retries it until it
         * is dead-lettered. Dropped here instead. A migrated 1.x id may also be
         * negative (migratedRowFor()).
         */
        foreach ( [ 'visitor id' => $visitor_id, 'session id' => $session_id ] as $what => $id ) {

            $valid = $this->migrated
                ? \OWA\Module\Base\Classes\Migration\FactMigrator::isId( $id )
                : \OWA\Module\Base\Classes\V2Event::isId( $id );

            if ( ! $valid ) {

                \OWA\Core\CoreAPI::notice( sprintf(
                    'v2 ingest: dropping an event, its %s is not a positive integer.', $what ) );

                return null;
            }
        }

        /*
         * getSiteId() prefers `siteId` over `site_id`, where the guard above reads
         * `site_id`. The id hash and the stored column agree with each other, which is
         * the part that matters.
         */
        $site_id = $event->getSiteId();

        $row = [

            'id' => \OWA\Module\Base\Classes\V2Event::id(
                $site_id, $visitor_id, $session_id, $ts, $name, $this->number( $event->get( 'event_seq' ) ) ),

            'event_type' => $name,
            'site_id'    => $site_id,
            'visitor_id' => $visitor_id,
            'session_id' => $session_id,
            'user_id'    => $this->text( $event->get( 'user_id' ) ),

            'ts'                => $ts,
            'yyyymmdd'          => $event->get( 'yyyymmdd' ),
            'hhmm'              => $this->number( $event->get( 'hhmm' ) ),

            'visitor_fsts'   => $this->number( $event->get( 'fsts' ) ),
            'prior_sessions' => $this->number( $event->get( 'num_prior_sessions' ) ),
            'session_start_ts'       => $this->number( $event->get( 'sts' ) ),
            'event_seq'      => $this->number( $event->get( 'event_seq' ) ),
            'beacon_version' => $this->number( $event->get( 'beacon_version' ) ),

            'page_location' => $this->text( $event->get( 'page_location' ) ),
            'page_path'     => $this->text( $event->get( 'page_path' ) ),
            'page_query'    => $this->text( $event->get( 'page_query' ) ),
            'page_title'    => $this->text( $event->get( 'page_title' ) ),
            'content_group' => $this->text( $event->get( 'content_group' ) ),
            'referer_url'   => $this->text( $event->get( 'HTTP_REFERER' ) ),
            'referer_host'  => $this->text( $event->get( 'referer_host' ) ),
            'referer_query' => $this->text( $event->get( 'referer_query' ) ),

            'browser_type'    => $this->text( $event->get( 'browser_type' ) ),
            'browser_version' => $this->text( $event->get( 'browser_version' ) ),
            'os_version'      => $this->text( $event->get( 'os_version' ) ),
            'device_type'     => $this->text( $event->get( 'device_type' ) ),
            'device_brand'    => $this->text( $event->get( 'device_brand' ) ),
            'device_model'    => $this->text( $event->get( 'device_model' ) ),
            'os'              => $this->text( $event->get( 'os' ) ),
            'language'        => $this->text( $event->get( 'language' ) ),
            'screen_resolution' => $this->text( $event->get( 'screen_resolution' ) ),

            'country'      => $this->text( $event->get( 'country' ) ),
            'country_code' => $this->text( $event->get( 'country_code' ) ),
            'city'         => $this->text( $event->get( 'city' ) ),
            'region'       => $this->text( $event->get( 'state' ) ),

            'host'          => $this->text( $event->get( 'host' ) ),
            'ip_address'    => $this->text( $event->get( 'ip_address' ) ),
            'consent_state' => $this->text( $event->get( 'consent_state' ) ),

            'click_x'     => $this->number( $event->get( 'click_x' ) ),
            'click_y'     => $this->number( $event->get( 'click_y' ) ),
            'page_width'  => $this->number( $event->get( 'page_width' ) ),
            'page_height' => $this->number( $event->get( 'page_height' ) ),

            'element_anchor' => $this->number( $event->get( 'element_anchor' ) ),
            'anchor_x'       => $this->number( $event->get( 'anchor_x' ) ),
            'anchor_y'       => $this->number( $event->get( 'anchor_y' ) ),

            'tagged_source'       => $this->text( $event->get( 'tagged_source' ) ),
            'tagged_medium'       => $this->text( $event->get( 'tagged_medium' ) ),
            'tagged_campaign'     => $this->text( $event->get( 'tagged_campaign' ) ),
            'tagged_ad'           => $this->text( $event->get( 'tagged_ad' ) ),
            'tagged_search_terms' => $this->text( $event->get( 'tagged_terms' ) ),

            'target_url'  => $this->text( $event->get( 'target_url' ) ),
            'target_host' => $this->text( $event->get( 'target_host' ) ),

            'element_tag'  => $this->text( $event->get( 'dom_element_tag' ) ),
            'element_id'   => $this->text( $event->get( 'dom_element_id' ) ),

            /*
             * Whether the click left the site, as the tracker decided it
             * (OWATracker.isOutboundUrl()).
             *
             * flag() rather than number(). Where the property is absent --
             * any event but a click, or one built in process -- Event::get()
             * answers false, and number() would hand NULL to a NOT NULL column,
             * which strict mode aborts the whole insert over.
             */
            'is_outbound' => $this->flag( $event->get( 'is_outbound' ) ),

            'file_name'      => $this->text( $event->get( 'file_name' ) ),
            'file_extension' => $this->text( $event->get( 'file_extension' ) ),
            'search_term'    => $this->text( $event->get( 'search_term' ) ),

            'scroll_depth'    => $this->number( $event->get( 'scroll_depth' ) ),
            'engagement_msec' => $this->number( $event->get( 'engagement_msec' ) ),

            /*
             * Whether this row is a goal event, set by Classes\GoalMarking on the
             * tracking_events_pre_save filter. flag(),
             * because the column is NOT NULL: an event the marking never saw
             * stores 0.
             */
            'is_goal_event' => $this->flag( $event->get( 'is_goal_event' ) ),

            /*
             * ct_total, ct_tax and ct_shipping are the names the wire has
             * carried since 1.x and the ones the registry declares for the
             * purchase event; the columns are minor units, and toMinorUnits()
             * has already converted each property to what its column stores.
             */
            'revenue'  => $this->number( $event->get( 'revenue' ) ),
            'tax'      => $this->number( $event->get( 'ct_tax' ) ),
            'shipping' => $this->number( $event->get( 'ct_shipping' ) ),
            'currency' => $this->text( $event->get( 'currency' ) ),

            // What a goal event is worth, set by Classes\GoalMarking: NULL on every other row.
            'value'    => $this->number( $event->get( 'value' ) ),

            // The event type of the event that met the goal, set by Classes\GoalMarking: NULL on every other row.
            'goal_trigger_event_name' => $this->text( $event->get( 'goal_trigger_event_name' ) ),

            /*
             * The order's own id, under the name v2 reports it by. Nothing
             * derived: it is the merchant's identifier and the only thing that
             * makes one purchase countable once.
             */
            'transaction_id' => $this->text( $event->get( 'ct_order_id' ) ),

            // The visitor's last touch before this session; see priorTouch().
            'prior_touch_source'       => $this->text( $event->get( 'prior_touch_source' ) ),
            'prior_touch_medium'       => $this->text( $event->get( 'prior_touch_medium' ) ),
            'prior_touch_campaign'     => $this->text( $event->get( 'prior_touch_campaign' ) ),
            'prior_touch_ad'           => $this->text( $event->get( 'prior_touch_ad' ) ),
            'prior_touch_referer_host' => $this->text( $event->get( 'prior_touch_referer_host' ) ),
            'prior_touch_ts'           => $this->number( $event->get( 'prior_touch_ts' ) ),

            // The beacon's spam score and the rules behind it, set by Spam\Score::admit().
            'spam_score' => $this->decimal( $event->get( 'spam_score' ) ),
            'spam_rules' => $this->text( $event->get( 'spam_rules' ) ),

            'raw_ua'      => $this->text( $event->get( 'HTTP_USER_AGENT' ) ),
            'params' => $this->params( $event ),
        ];

        return $this->withinColumnRanges( $row );
    }

    /** @var array<string, array{0: int, 1: int}>|null integer column => [ min, max ], once read */
    private static $integer_ranges = null;

    /**
     * The row with each integer its column cannot hold set to NULL.
     *
     * A value outside a column's range fails the INSERT under a strict
     * sql_mode, and with it every row of the beacon, which is then retried
     * until it is dead-lettered.
     *
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function withinColumnRanges( array $row ) {

        if ( self::$integer_ranges === null ) {

            self::$integer_ranges = [];
            $entity = \OWA\Core\CoreAPI::entityFactory( 'base.event_raw' );

            foreach ( $entity->getColumns() as $column ) {

                $range = $entity->getColumn( $column )->integerRange();

                if ( $range ) {

                    self::$integer_ranges[ $column ] = $range;
                }
            }
        }

        foreach ( self::$integer_ranges as $column => [ $min, $max ] ) {

            if ( is_int( $row[ $column ] ?? null ) && ( $row[ $column ] < $min || $row[ $column ] > $max ) ) {

                \OWA\Core\CoreAPI::debug( sprintf( 'v2 ingest: %s %d is outside its column\'s range; stored as empty.',
                    $column, $row[ $column ] ) );

                $row[ $column ] = null;
            }
        }

        return $row;
    }

    /**
     * Names and string values converted to UTF-8 (Lib::utf8Encode()), so json_encode() keeps them.
     *
     * @param  array<mixed> $params name => value, nested to any depth
     * @return array<mixed>
     */
    protected static function utf8Params( array $params ) {

        $out = [];

        foreach ( $params as $name => $value ) {

            if ( is_array( $value ) ) {

                $value = self::utf8Params( $value );

            } elseif ( is_string( $value ) ) {

                $value = \OWA\Core\Lib::utf8Encode( $value );
            }

            $out[ is_string( $name ) ? \OWA\Core\Lib::utf8Encode( $name ) : $name ] = $value;
        }

        return $out;
    }

    /**
     * The params JSON -- what cannot be a column.
     *
     * Site-defined keys unknown at release time, and the per-event-type values
     * that are too narrow to earn a column of their own. Every field whose name
     * the release knows gets a column instead: storage is a wash, and JSON
     * extraction is slower than a column.
     *
     * Returns null rather than '{}' for an event with nothing to carry, so
     * COUNT(params) answers how many events carried any.
     *
     * @param object $event
     * @return string|null JSON
     */
    protected function params( $event ) {

        $params = [];

        // Custom variables, by NAME. 1.x stores them in five numbered slots and
        // then has to report cv3 as a dimension whose meaning differs per site;
        // keyed by name they are ordinary param paths. A beacon's up to
        // maxCustomVars; a migrated row's all five (FactMigrator copies five).
        $max = $this->migrated ? self::V1_CUSTOM_VARS : (int) \OWA\Core\CoreAPI::getSetting( 'base', 'maxCustomVars' );

        for ( $i = 1; $i <= $max; $i++ ) {

            $name  = $event->get( 'cv' . $i . '_name' );
            $value = $event->get( 'cv' . $i . '_value' );

            if ( $name && $name !== \OWA\Module\Base\Classes\TrackingEventHelpers::ABSENT_VALUE_LABEL ) {

                $params[ (string) $name ] = $value;
            }
        }

        /*
         * Custom event properties, by name, with the `eps_` or `epn_` prefix stripped.
         *
         * The prefix is how the beacon says which scope a value belongs to
         * (Tracker.setEventProperty), so this needs no allowlist and no
         * knowledge of the site's keys -- unlike the per-event-type params
         * below, which are names the release knows. `vps_` is the other half and
         * goes to the visitor store, not here.
         */
        $custom  = 0;
        $refused = [ 'over the cap' => [], 'declared numeric and not' => [], 'named as a param of OWA\'s' => [] ];
        $owas    = self::owaParamKeys();

        foreach ( (array) $event->getProperties() as $key => $value ) {

            $key = (string) $key;

            // The four prefixes are the same length and none begins another,
            // so the order of these tests does not matter.
            if ( strpos( $key, self::EVENT_PROPERTY_NUMBER_PREFIX ) === 0 ) {

                $name    = substr( $key, strlen( self::EVENT_PROPERTY_NUMBER_PREFIX ) );
                $numeric = true;

            } elseif ( strpos( $key, self::EVENT_PROPERTY_PREFIX ) === 0 ) {

                $name    = substr( $key, strlen( self::EVENT_PROPERTY_PREFIX ) );
                $numeric = false;

            } else {

                continue;
            }

            if ( $name === '' || $value === null || $value === false || $value === '' ) {

                continue;
            }

            /*
             * A name OWA stores a param under -- coupon, items, form_id -- is
             * refused: written first, the custom value would be replaced by OWA's
             * own on an event that carries it, and read as OWA's on one that does
             * not.
             */
            if ( isset( $owas[ $name ] ) ) {

                $refused['named as a param of OWA\'s'][] = $name;

                continue;
            }

            if ( $custom >= self::MAX_CUSTOM_PROPERTIES ) {

                $refused['over the cap'][] = $name;

                continue;
            }

            $custom++;

            /*
             * A declared number that will not convert is DROPPED, not stored as
             * text: the prefix is a claim about the type, and storing a string
             * under it would make the claim unreliable for every reader that
             * trusted it.
             */
            if ( $numeric ) {

                if ( ! is_numeric( $value ) ) {

                    $refused['declared numeric and not'][] = $name;

                    continue;
                }

                $value = $value + 0;
            }

            $params[ $name ] = $value;
        }

        self::noticeRefused( 'event', $refused );

        /*
         * Event params the release knows by name but which belong to ONE event
         * type each. A column for them would be a column that is NULL on every
         * other row; these are what the dimension vocabulary reaches as
         * params.<name> paths.
         *
         * KEYED BY EVENT TYPE, not one flat list. A flat list collects any
         * property that happens to exist on the event with a falsy-but-real
         * value -- numeric_value is registered with a default of 0, so every
         * page_view would carry {"numeric_value": 0}.
         */
        foreach ( $this->declaredParams( $event ) as $wire => $key ) {

            $value = $event->get( $wire );

            if ( $value === null || $value === false || $value === '' ) {

                continue;
            }

            /*
             * A `json` PROPERTY IS DECODED BEFORE IT IS NESTED, or it lands as a
             * string inside a string.
             *
             * ct_line_items arrives from the wire as JSON TEXT, and Sanitize::
             * cleanJson() validates it and hands the text back. Assigned as is,
             * json_encode() would escape it again, and JSON_TABLE over
             * '$.items[*]' would see one string rather than a row per line item.
             *
             * Decoded, so the document nests: {"items": [{"sku": ...}]}.
             *
             * A document that will not decode keeps its raw text rather than being
             * dropped -- evidence a site sent something is worth more than a tidy
             * column -- and says so once per beacon.
             */
            if ( \OWA\Module\Base\Classes\TrackingEventHelpers::dataTypeFor( $wire ) === 'json'
                 && is_string( $value ) ) {

                $decoded = json_decode( $value, true );

                if ( is_array( $decoded ) ) {

                    $value = $decoded;

                } else {

                    \OWA\Core\CoreAPI::notice( sprintf(
                        'v2 ingest: %s did not decode as JSON; stored as text.', $wire ) );
                }
            }

            $params[ $key ] = $value;
        }

        if ( ! $params ) {

            return null;
        }

        /*
         * JSON_UNESCAPED_UNICODE keeps the column readable and, more to the
         * point, keeps it the same size as the value: escaping every non-ASCII
         * character to \uXXXX triples a Japanese page title for no gain.
         */
        $json = json_encode( self::utf8Params( $params ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

        // json_encode returns false on malformed UTF-8. A JSON column refuses
        // an invalid value outright under a strict sql_mode, so the row would
        // be LOST rather than truncated. Dropping the params keeps the event.
        if ( $json === false ) {

            \OWA\Core\CoreAPI::notice(
                'v2 ingest: event params could not be encoded as JSON and were dropped.' );

            return null;
        }

        return $json;
    }

    /**
     * Every params key the property registry declares, for any event, as
     * key => true.
     *
     * @return array<string, true>
     */
    public static function owaParamKeys() {

        $keys = [];

        foreach ( \OWA\Module\Base\Classes\TrackingEventHelpers::allProperties() as $definition ) {

            if ( ! empty( $definition['param'] ) ) {

                $keys[ (string) $definition['param'] ] = true;
            }
        }

        return $keys;
    }

    /**
     * The params this event type may carry, as wire name => params key.
     *
     * READ FROM THE REGISTRY, which holds which events carry a property, what
     * the wire calls it, and what key it is reached by -- so the three cannot
     * drift apart.
     *
     * @param object $event
     * @return array<string, string>  wire name => params key
     */
    protected function declaredParams( $event ) {

        return \OWA\Module\Base\Classes\TrackingEventHelpers::paramsForEvent(
            (string) $event->getEventType() );
    }

    /**
     * Has this beacon already been written?
     *
     * Looked for on its own day and the days either side (Entity::existsWithin()):
     * a redelivered beacon derives the same id and, from the time it carries,
     * the same yyyymmdd; a day either way covers the timezone setting changed
     * between the two. Three seeks, where factDateConstraint()'s range -- a
     * session's, with a month of slack for rows dated before it -- was about
     * thirty-three on every beacon. A row with no usable date is looked for
     * everywhere.
     *
     * @param array<string, mixed> $row
     * @return bool
     */
    protected function alreadyIngested( $row ) {

        $day  = \DateTimeImmutable::createFromFormat( 'Ymd|', (string) ( $row['yyyymmdd'] ?? '' ) );
        $days = $day && $day->format( 'Ymd' ) === (string) $row['yyyymmdd']
            ? [ (int) $day->modify( '-1 day' )->format( 'Ymd' ), (int) $day->format( 'Ymd' ), (int) $day->modify( '+1 day' )->format( 'Ymd' ) ]
            : [];

        return \OWA\Core\CoreAPI::entityFactory( 'base.event_raw' )->existsWithin( 'id', $row['id'],
            $days ? [ 'yyyymmdd' => [ 'value' => $days, 'operator' => 'in' ] ] : [] );
    }

    /**
     * Write the rows, and the visitor store row if this is a first session.
     *
     * ONE ATOMIC WRITE OF EVERYTHING THE BEACON BECOMES, whether that is one
     * event or several: a single event writes its row, the visitor acquisition
     * and the user properties together. A page_view that landed without its
     * session_start is not something a later build can repair: the flag was on
     * the beacon that half-wrote, so re-reading raw reproduces the same partial
     * state. The guarantee has to be made where the rows are created.
     *
     * @param list<array<string, mixed>> $rows
     * @param object                     $event
     * @return int an OWA_EHS_ handler status
     */
    protected function store( $rows, $event ) {

        $db = \OWA\Core\CoreAPI::dbSingleton();

        $db->beginTransaction();

        foreach ( $rows as $row ) {

            $entity = \OWA\Core\CoreAPI::entityFactory( 'base.event_raw' );
            $entity->setProperties( $row );

            if ( $entity->create() !== true ) {

                $db->rollbackTransaction();

                \OWA\Core\CoreAPI::error( sprintf(
                    'v2 ingest: writing %s failed; the whole beacon was rolled back.',
                    $row['event_type'] ) );

                return OWA_EHS_EVENT_FAILED;
            }
        }

        // The beacon that raised first_visit is the landing of the visitor's
        // first session: the one event that carries that session's tags.
        $landing = in_array( 'first_visit', array_column( $rows, 'event_type' ), true );

        if ( ! $this->writeVisitorAcquisition( $event, $rows[0], $landing ) ) {

            $db->rollbackTransaction();

            return OWA_EHS_EVENT_FAILED;
        }

        if ( ! $this->writeUserProperties( $event, $rows[0] ) ) {

            $db->rollbackTransaction();

            return OWA_EHS_EVENT_FAILED;
        }

        if ( ! $this->writeLastTouch( $event, $rows[0] ) ) {

            $db->rollbackTransaction();

            return OWA_EHS_EVENT_FAILED;
        }

        // A COMMIT the database refuses (a deadlock, a lost connection) has
        // written nothing: the beacon failed, and is retried.
        if ( $db->endTransaction() === false ) {

            $db->rollbackTransaction();

            \OWA\Core\CoreAPI::error( 'v2 ingest: the commit was refused; nothing of the beacon was written.' );

            return OWA_EHS_EVENT_FAILED;
        }

        $this->queueLateRebuilds( $rows );

        $this->announce( $event, $rows );

        return OWA_EHS_EVENT_HANDLED;
    }

    /** Seconds a late day's rebuild waits, so a burst of late beacons builds once. */
    const LATE_REBUILD_DELAY = 300;

    /**
     * Queue a cube rebuild of each day these rows landed in that the routine
     * build no longer covers.
     *
     * The routine build covers yesterday and today, and a day before that is
     * not built again once it is settled. A beacon can arrive later than that:
     * retried for hours, replayed from the dead letters, or sent by a device
     * whose clock was off. Without this its row would sit in raw, never
     * reported, while the cube's status read green. One job per Property and day; a
     * pending one absorbs the rest.
     *
     * After the commit, as JobQueue::enqueue() asks.
     *
     * @param  list<array<string, mixed>> $rows
     * @return void
     */
    protected function queueLateRebuilds( array $rows ) {

        $before = (int) date( 'Ymd', strtotime( '-1 day' ) );
        $queued = [];

        foreach ( $rows as $row ) {

            $day = (int) ( $row['yyyymmdd'] ?? 0 );

            if ( ! $day || $day >= $before ) {

                continue;
            }

            $property = \OWA\Module\Base\Classes\Cube\Cubes::propertyIdForSite( $row['site_id'] ?? '' );
            $key      = 'cube-late:' . $property . ':' . $day;

            if ( $property === '' || isset( $queued[ $key ] ) ) {

                continue;
            }

            $queued[ $key ] = true;

            // Not queued, the settled day never takes the row in: said so, with what rebuilds it by hand.
            if ( ! \OWA\Core\CoreAPI::enqueueJob( 'storage-reporting-build',
                    [ 'property' => $property, 'from' => (string) $day, 'to' => (string) $day ],
                    $key, self::LATE_REBUILD_DELAY ) ) {

                \OWA\Core\CoreAPI::error( sprintf(
                    'v2 ingest: a late row for %1$d was stored, but its cube rebuild could not be queued. '
                  . 'Run php cli.php cmd=storage-reporting-build property=%2$s from=%1$d to=%1$d.', $day, $property ) );
            }
        }
    }

    /**
     * Tell anything that cares what just happened.
     *
     * AFTER THE COMMIT, deliberately. Raised inside the transaction, a beacon
     * that then rolled back would still have announced a session that does not
     * exist.
     *
     * SYNCHRONOUS, and it needs nothing else. EventDispatch::notify() calls the
     * listeners in-process and logs "no listeners registered" when there are
     * none, so an event nobody wants costs a array_key_exists and stops.
     *
     * NOTHING IS QUEUED. A listener that fails marks the event failed
     * (notify()); a failed announcement is not retried, since the raw rows it
     * announces are already written.
     *
     * HERE because ingest knows all three facts: it is what materialises the
     * marker rows.
     *
     * The event carries the BEACON's properties.
     *
     * @param object  $event the incoming tracking event
     * @param list<array<string, mixed>> $rows  the rows just written, primary first
     * @return void
     */
    protected function announce( $event, array $rows ) {

        $names = [];

        foreach ( $rows as $row ) {

            $names[ (string) $row['event_type'] ] = true;
        }

        $dispatch = \OWA\Core\CoreAPI::getEventDispatch();

        $announcements = [
            \OWA\Module\Base\Classes\V2Event::MARKER_SESSION_START => 'base.new_session',
            \OWA\Module\Base\Classes\V2Event::MARKER_FIRST_VISIT   => 'base.new_visitor',
            'page_view'                                             => 'base.new_page_view',
        ];

        foreach ( $announcements as $marker => $announcement ) {

            if ( ! isset( $names[ $marker ] ) ) {

                continue;
            }

            $notice = $dispatch->makeEvent( $announcement );
            $notice->setProperties( $event->getProperties() );

            $dispatch->notify( $notice );
        }
    }

    /**
     * User-scoped custom properties, onto the visitor store.
     *
     * LAST VALUE WINS, which is the opposite discipline from the acquisition
     * columns beside them: acq_* is write-once evidence captured at the first
     * visit, and a property is mutable state a site sets whenever it likes.
     *
     * EACH CARRIES WHEN IT WAS SET, and the timestamp is a guard as well as a
     * record. The build stamps the CURRENT value onto every event row, so
     * without it a row says what the value is and not whether it applied yet;
     * and comparing it is what stops an out-of-order queue drain overwriting a
     * newer value with an older beacon.
     *
     *   {"plan": {"v": "enterprise", "ts": 1790000000000000}}
     *
     * IN THE CALLER'S TRANSACTION, alongside the raw rows, so a visitor never
     * carries a property for an event that was not stored.
     *
     * @param object               $event
     * @param array<string, mixed> $row  the primary row, already built
     * @return bool
     */
    protected function writeUserProperties( $event, $row ) {

        $incoming = [];
        $refused  = [ 'over the cap' => [], 'declared numeric and not' => [] ];

        foreach ( (array) $event->getProperties() as $key => $value ) {

            $key = (string) $key;

            if ( strpos( $key, self::USER_PROPERTY_NUMBER_PREFIX ) === 0 ) {

                $name    = substr( $key, strlen( self::USER_PROPERTY_NUMBER_PREFIX ) );
                $numeric = true;

            } elseif ( strpos( $key, self::USER_PROPERTY_PREFIX ) === 0 ) {

                $name    = substr( $key, strlen( self::USER_PROPERTY_PREFIX ) );
                $numeric = false;

            } else {

                continue;
            }

            if ( $name === '' || $value === null || $value === false || $value === '' ) {

                continue;
            }

            if ( count( $incoming ) >= self::MAX_CUSTOM_PROPERTIES ) {

                $refused['over the cap'][] = $name;

                continue;
            }

            if ( $numeric && ! is_numeric( $value ) ) {

                $refused['declared numeric and not'][] = $name;

                continue;
            }

            $incoming[ $name ] = $numeric ? $value + 0 : (string) $value;
        }

        self::noticeRefused( 'user', $refused );

        // Nothing set on this beacon, which is almost every beacon.
        if ( ! $incoming ) {

            return true;
        }

        $ts     = (int) $row['ts'];
        $entity = \OWA\Core\CoreAPI::entityFactory( 'base.visitor_acquisition' );

        $entity->load( $row['visitor_id'], 'visitor_id' );

        $existing = $entity->wasPersisted()
            ? (array) json_decode( (string) $entity->get( 'properties' ), true )
            : [];

        $merged  = $existing;
        $changed = false;

        foreach ( $incoming as $name => $value ) {

            // An older beacon never displaces a newer value. A queue drain can
            // deliver events out of order, and without this the last one
            // WRITTEN would win rather than the last one SET.
            if ( isset( $merged[ $name ]['ts'] ) && (int) $merged[ $name ]['ts'] > $ts ) {

                continue;
            }

            if ( isset( $merged[ $name ]['v'] ) && $merged[ $name ]['v'] === $value ) {

                continue;
            }

            $merged[ $name ] = [ 'v' => $value, 'ts' => $ts ];
            $changed = true;
        }

        if ( ! $changed ) {

            return true;
        }

        $json = json_encode( $merged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

        // json_encode answers false on malformed UTF-8, and a JSON column
        // refuses an invalid value outright under a strict sql_mode -- so the
        // row would be LOST rather than the properties dropped. Keeping the
        // event is worth more than the properties.
        if ( $json === false ) {

            return true;
        }

        if ( $entity->wasPersisted() ) {

            $entity->setProperties( [ 'properties' => $json ] );

            // update('visitor_id'): the no-argument form keys on an `id`
            // column and this table has none.
            if ( $entity->update( 'visitor_id' ) === false ) {

                \OWA\Core\CoreAPI::error( 'v2 ingest: writing user properties failed.' );

                return false;
            }

            return true;
        }

        $entity->setProperties( [
            'visitor_id' => $row['visitor_id'],
            'site_id'    => $row['site_id'],
            'properties' => $json,
            'last_seen'  => (int) substr( (string) $row['yyyymmdd'], 0, 6 ),
        ] );

        /*
         * No acq_ts. The row exists to hold a property, and the acquisition is
         * still unknown -- which is exactly why the cube's sentinel tests
         * acq_ts rather than the row (2.26.6). A racing insert is benign: the
         * other writer put the row there, and the next beacon merges into it.
         */
        if ( $entity->create() !== true ) {

            $check = \OWA\Core\CoreAPI::entityFactory( 'base.visitor_acquisition' );
            $check->load( $row['visitor_id'], 'visitor_id' );

            if ( $check->wasPersisted() ) {

                return true;
            }

            \OWA\Core\CoreAPI::error( 'v2 ingest: creating the row for user properties failed.' );

            return false;
        }

        return true;
    }

    /**
     * Record a session that arrived with tags or a referrer as the visitor's
     * last non-direct touch.
     *
     * ON THE LANDING BEACON ONLY: the one beacon carrying the session's tags.
     * A direct arrival writes nothing; it is what reads the touch
     * (TrackingEventHelpers::priorTouch()).
     *
     * THE GUARD IS IN THE STATEMENT. `last_touch_ts IS NULL OR last_touch_ts < ?`
     * makes the comparison and the write one statement under the row lock, so
     * two beacons for one visitor cannot both read the old value, and a late
     * beacon for an older session cannot displace a newer touch. No read here.
     *
     * A visitor with no row yet gets one. The UPDATE changing nothing means the
     * row is absent, or present and newer, or already holding this touch; the
     * INSERT then either creates it or fails on the unique key, and in that
     * case a racing insert may have just landed, so the UPDATE runs once more.
     *
     * @param object               $event the incoming event
     * @param array<string, mixed> $row   the primary row, already built
     * @return bool
     */
    protected function writeLastTouch( $event, $row ) {

        if ( ! $event->get( 'is_new_session_start' ) ) {

            return true;
        }

        $touch = [
            'last_touch_source'       => $row['tagged_source'],
            'last_touch_medium'       => $row['tagged_medium'],
            'last_touch_campaign'     => $row['tagged_campaign'],
            'last_touch_ad'           => $row['tagged_ad'],
            'last_touch_referer_host' => $row['referer_host'],
        ];

        if ( ! array_filter( $touch, function ( $v ) { return $v !== null && trim( (string) $v ) !== ''; } ) ) {

            return true;
        }

        $touch['last_touch_ts'] = (int) $row['ts'];

        $db    = \OWA\Core\CoreAPI::dbSingleton();
        $table = \OWA\Core\CoreAPI::entityFactory( 'base.visitor_acquisition' )->getTableName();

        $update = function () use ( $db, $table, $touch, $row ) {

            $set = implode( ', ', array_map( function ( $c ) { return $c . ' = ?'; }, array_keys( $touch ) ) );

            $ok = $db->query( sprintf(
                'UPDATE %s SET %s WHERE visitor_id = ? AND (last_touch_ts IS NULL OR last_touch_ts < ?)',
                $table, $set ),
                array_merge( array_values( $touch ), [ $row['visitor_id'], $touch['last_touch_ts'] ] ) );

            return $ok === false ? false : (int) $db->getAffectedRows();
        };

        $changed = $update();

        if ( $changed === false ) {

            \OWA\Core\CoreAPI::error( 'v2 ingest: writing the last touch failed.' );

            return false;
        }

        if ( $changed > 0 ) {

            return true;
        }

        $columns = array_merge( [
            'visitor_id' => $row['visitor_id'],
            'site_id'    => $row['site_id'],
            'last_seen'  => (int) substr( (string) $row['yyyymmdd'], 0, 6 ),
        ], $touch );

        $inserted = $db->query( sprintf( 'INSERT INTO %s (%s) VALUES (%s)',
            $table, implode( ', ', array_keys( $columns ) ),
            implode( ', ', array_fill( 0, count( $columns ), '?' ) ) ), array_values( $columns ) );

        if ( $inserted !== false ) {

            return true;
        }

        // The row exists: guarded out, unchanged, or inserted by a racing writer.
        return $update() !== false;
    }

    /**
     * Insert-if-absent into the visitor store, from the landing of a visitor's
     * first session.
     *
     * ONLY THE LANDING WRITES IT. The tags ride the landing beacon alone (the
     * session's first event, event_seq 1), and a later event's referrer is the
     * site's own page or a mid-session return, neither of which says how the
     * visitor arrived. Written from a later event, the row read as direct and
     * blocked the tagged landing when beacons arrived out of order. A landing
     * that never arrives leaves no row, and the build stamps its sentinel.
     *
     * A VISITOR WITH NO KNOWN ACQUISITION GETS NO ROW. A placeholder would be
     * found present when the real first_visit arrived late on a queue drain and
     * would block the real value permanently and silently.
     *
     * A LANDING WITH NEITHER TAGS NOR A REFERRER IS DIRECT, and is written as
     * one: an acquisition with nothing in it and acq_ts set, which the build
     * reads as direct (Cube\SourceStep) rather than as the sentinel.
     *
     * @param object               $event
     * @param array<string, mixed> $row     the primary row, already built
     * @param bool                 $landing whether this beacon raised first_visit
     * @return bool
     */
    protected function writeVisitorAcquisition( $event, $row, $landing = false ) {

        $is_first_session = (string) $event->get( 'num_prior_sessions' ) === '0';

        if ( ! $landing || ! $is_first_session ) {

            return true;
        }

        $acquisition = [
            'acq_source'       => $row['tagged_source'],
            'acq_medium'       => $row['tagged_medium'],
            'acq_campaign'     => $row['tagged_campaign'],
            'acq_ad'           => $row['tagged_ad'],
            // The tag, else what the referring engine put in its URL, as the
            // cube reads a session's (Cube\SearchTermsStep).
            'acq_search_terms' => $row['tagged_search_terms'] ?? \OWA\Module\Base\Classes\Cube\SearchTermsStep::fromReferrer(
                (string) ( $row['referer_host'] ?? '' ), (string) ( $row['referer_query'] ?? '' ) ),
            'acq_referer_url'  => $row['referer_url'],
            'acq_referer_host' => $row['referer_host'],
        ];

        $entity = \OWA\Core\CoreAPI::entityFactory( 'base.visitor_acquisition' );

        $entity->load( $row['visitor_id'], 'visitor_id' );

        /*
         * A ROW MAY EXIST WITHOUT AN ACQUISITION. A user property can create
         * one for a visitor whose acquisition is still unknown, so "the row is
         * there" no longer means "this is already captured" -- acq_ts does.
         *
         * Filling the columns of an acquisition-less row rather than skipping
         * it is what keeps write-once true across a late first_visit: a queue
         * drain that delivers it after a property write still lands, where
         * skipping on row-presence would lose it. Once acq_ts is set nothing
         * here touches it again.
         */
        if ( $entity->wasPersisted() ) {

            if ( $entity->get( 'acq_ts' ) ) {

                return true;
            }

            $entity->setProperties( $acquisition + [ 'acq_ts' => $row['ts'] ] );

            // update('visitor_id'), not update(): the no-argument form keys on
            // an `id` column, and this table has none -- its primary key is
            // visitor_id. Called bare it builds WHERE id = NULL, matches
            // nothing, and reports failure having written nothing.
            if ( $entity->update( 'visitor_id' ) === false ) {

                \OWA\Core\CoreAPI::error(
                    'v2 ingest: filling the visitor acquisition row failed.' );

                return false;
            }

            return true;
        }

        $entity->setProperties( $acquisition + [
            'visitor_id' => $row['visitor_id'],
            'site_id'    => $row['site_id'],
            'acq_ts'     => $row['ts'],
            // A PERIOD, yyyymm. A build advances it from there; ingest writes
            // the one it is creating the row in so expiry has something to
            // read before a pass has ever run.
            'last_seen'  => (int) substr( (string) $row['yyyymmdd'], 0, 6 ),
        ] );

        if ( $entity->create() !== true ) {

            $raced = \OWA\Core\CoreAPI::dbSingleton()->lastQueryWasConstraintViolation();

            /*
             * A duplicate key here is the benign case -- two events of the same
             * first session racing, which is exactly what insert-if-absent
             * expects. Re-reading settles it when the re-read can see the other
             * row: if it is there, someone else wrote it and there is nothing to
             * fix.
             *
             * It cannot always see it. This runs inside store()'s transaction,
             * and under REPEATABLE READ a row another worker committed after
             * this transaction's first read is invisible to its reads while
             * still blocking its insert. Then the beacon is rolled back and
             * retried, and the retry's fresh transaction finds the row. That is
             * the expected race, so a notice; anything else is a fault.
             */
            $check = \OWA\Core\CoreAPI::entityFactory( 'base.visitor_acquisition' );
            $check->load( $row['visitor_id'], 'visitor_id' );

            if ( $check->wasPersisted() ) {

                return true;
            }

            if ( $raced ) {

                \OWA\Core\CoreAPI::notice(
                    'v2 ingest: a concurrent beacon wrote the visitor acquisition row first; this beacon is retried.' );

                return false;
            }

            \OWA\Core\CoreAPI::error(
                'v2 ingest: writing the visitor acquisition row failed.' );

            return false;
        }

        return true;
    }

    /**
     * A text value, or null when it is absent.
     *
     * Absence is NULL in v2 -- no '(not set)' reaches a column. The label is
     * applied when a value is RENDERED, so a null groups with the other nulls
     * and is labelled once, at the edge.
     *
     * Control bytes are removed on the way in. The pass's unresolved sentinel
     * is one (Classes\V2Event::UNRESOLVED), and it only means anything if a
     * visitor cannot write it: a campaign tag carrying \x1A would otherwise
     * produce a row claiming OUR pipeline had failed to resolve it. Stripping
     * here keeps the two alphabets disjoint, and a VARCHAR wants it anyway.
     *
     * The strip happens BEFORE the emptiness tests below, so a value that was
     * nothing but control bytes lands as NULL rather than as ''.
     *
     * @param mixed $value
     * @return string|null
     */

    protected function text( $value ) {

        if ( $value === null || $value === false || $value === '' ) {

            return null;
        }

        // Text that is not UTF-8 fails the insert under a strict sql_mode.
        // Converted here, it lands.
        $value = \OWA\Core\Lib::utf8Encode( (string) $value );
        $value = \OWA\Module\Base\Classes\V2Event::strip( $value );

        if ( trim( $value ) === ''
             || $value === \OWA\Module\Base\Classes\TrackingEventHelpers::ABSENT_VALUE_LABEL
             || $value === '(unknown)' ) {

            return null;
        }

        return $value;
    }

    /**
     * A numeric value, or null when it is absent or beyond PHP's integer range.
     *
     * Kept apart from text() because 0 is a real number and an empty string is
     * not a zero -- collapsing the two is how a falsy check turns a legitimate
     * 0 into NULL.
     *
     * Beyond the range, (int) answers PHP_INT_MAX for a string and an
     * undefined value for a float, either one a wrong number.
     *
     * @param mixed $value
     * @return int|null
     */
    protected function number( $value ) {

        if ( $value === null || $value === false || $value === '' || ! is_numeric( $value ) ) {

            return null;
        }

        $number = $value + 0;

        // 2^63 is the first float past PHP_INT_MAX; -2^63 is PHP_INT_MIN.
        if ( is_float( $number ) && ( ! is_finite( $number ) || $number >= 9.2233720368547758E18 || $number < -9.2233720368547758E18 ) ) {

            return null;
        }

        return (int) $number;
    }

    /**
     * A one-decimal value, or null when it is absent.
     *
     * number() casts to an integer, which would store a score of 7.5 as 7.
     *
     * @param mixed $value
     * @return float|null
     */
    protected function decimal( $value ) {

        if ( $value === null || $value === false || $value === '' || ! is_numeric( $value ) ) {

            return null;
        }

        return round( (float) $value, 1 );
    }

    /**
     * A boolean column's value: 1 or 0, never null.
     *
     * Kept apart from number(), which answers null for an absent value. These
     * columns are NOT NULL because a boolean holding three values groups as
     * three things, so absence has to resolve to a reading -- and for a flag
     * asked of every row, "no" is that reading. Event::get() answers false for a
     * property the event does not carry, which is exactly the input this has to
     * turn into 0 rather than into a strict-mode abort.
     *
     * @param mixed $value
     * @return int
     */
    protected function flag( $value ) {

        return $value ? 1 : 0;
    }

    /** The most refused names one notice lists. */
    const NOTICE_NAMES = 5;

    /**
     * One notice for the custom properties of one event that were refused,
     * however many: a beacon over the cap would otherwise write a line for
     * each.
     *
     * @param  string                      $scope   event or user
     * @param  array<string, list<string>> $refused why => the names refused for it
     * @return void
     */
    protected static function noticeRefused( $scope, array $refused ) {

        $parts = [];

        foreach ( $refused as $why => $names ) {

            if ( ! $names ) {

                continue;
            }

            $shown = array_slice( $names, 0, self::NOTICE_NAMES );

            $parts[] = sprintf( '%d %s (%s%s)', count( $names ), $why,
                '"' . implode( '", "', $shown ) . '"', count( $names ) > count( $shown ) ? ', ...' : '' );
        }

        if ( $parts ) {

            \OWA\Core\CoreAPI::notice( sprintf(
                'v2 ingest: refused custom %s properties: %s; the cap is %d.',
                $scope, implode( '; ', $parts ), self::MAX_CUSTOM_PROPERTIES ) );
        }
    }
}
