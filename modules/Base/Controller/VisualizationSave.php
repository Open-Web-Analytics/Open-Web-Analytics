<?php
namespace OWA\Module\Base\Controller;

/**
 * Create or update one visualization.
 *
 * AdminController, not ReportController -- the same base CustomReportSave uses.
 *
 * A save is a mutation, not a report of a time range, and setRedirectAction()
 * only carries the controller's data through on that base. Extending
 * ReportController ran the save correctly and then rendered an empty document.
 */
class VisualizationSave extends \OWA\Core\AdminController {

    // edit_reports, and access to the report's Property (CustomReports::requestProperty()).
    use \OWA\Core\PropertyScopedAccess;

    public function __construct( $params ) {

        parent::__construct( $params );
        $this->setRequiredCapability( 'edit_reports' );
        $this->setNonceRequired();
    }

    /**
     * How many steps one funnel may have.
     *
     * Ten, because of the CHART: the counting is one flat scan, and another
     * step costs one more CASE column and one more term in an OR, but a funnel
     * drawn with fifty stages is unreadable long before it is expensive. A
     * limit somebody meets while building is kinder than one they meet while
     * reading.
     */
    const MAX_STEPS = 10;

    public function validate() {

        /*
         * The Property it is saved to: the one the form posts, else an existing
         * visualization's own (CustomReports::requestProperty()). Resolved
         * first, so the steps are checked against its custom dimensions.
         */
        $propertyId = \OWA\Module\Base\Classes\CustomReports::requestProperty(
            (string) $this->getParam( 'visualizationId' ), $this->getParam( 'propertyId' ), $this->getCurrentSiteId() );

        if ( $propertyId !== '' ) {

            $this->setParam( 'propertyId', $propertyId );
        }

        $this->addValidation( 'name', trim( (string) $this->getParam( 'name' ) ), 'required',
            [ 'errorMsg' => \OWA\Core\CoreAPI::t( 'Name is required.' ) ] );

        // A new one is stored on a Property, as a report is (CustomReports::save()).
        $this->addValidation( 'propertyId', (string) $this->getParam( 'propertyId' ), 'required',
            [ 'errorMsg' => \OWA\Core\CoreAPI::t( 'No Property was named to save this to.' ) ] );

        /*
         * The step rules, from Classes\FunnelStep, which the preview applies
         * too. Every step is an event: a page is a page_view with a page_path
         * condition. A row of an old kind -- a path, a goal event definition --
         * is refused by name rather than dropped.
         */
        $customColumns = \OWA\Module\Base\Classes\EventPredicate::customColumnsFor(
            (string) $this->getParam( 'propertyId' ) );
        $kept = 0;

        foreach ( $this->rowsFromRequest() as $i => $row ) {

            $number = $i + 1;

            if ( \OWA\Module\Base\Classes\FunnelStep::isBlank( $row ) ) {

                continue;
            }

            $kept++;

            foreach ( \OWA\Module\Base\Classes\FunnelStep::problems( $row, $number, $customColumns ) as $field => $message ) {

                $this->addValidationError( $field, $message );
            }
        }

        // About the list, not one row: keyed `steps`, shown under the steps.
        if ( ! $kept ) {

            $this->addValidationError( 'steps', \OWA\Core\CoreAPI::t( 'A funnel needs at least one step.' ) );
        }

        /* A ceiling on the CHART rather than on the query -- see MAX_STEPS. */
        if ( $kept > self::MAX_STEPS ) {

            $this->addValidationError( 'steps', sprintf(
                    \OWA\Core\CoreAPI::t( 'A funnel has at most %d steps; this one has %d.' ),
                    self::MAX_STEPS, $kept ) );
        }

        /*
         * The funnel's filter, on dimensions, which applies to every step.
         * Checked the way a widget's filters are, so one that cannot resolve
         * is refused here rather than every time the funnel is opened.
         */
        $problem = \OWA\Module\Base\Classes\CustomReports::filtersProblem(
            [ 'dimensionFilters' => self::filterFromForm( $this->getParam( 'dimensionFilters' ) ) ],
            \OWA\Core\CoreAPI::t( 'The funnel' ), (string) $this->getParam( 'propertyId' ) );

        if ( $problem !== '' ) {

            $this->addValidationError( 'dimensionFilters', $problem );
        }
    }

    /**
     * The funnel's filter as the builder posts it: the JSON of its dimension
     * filters (Classes\ConstraintParts). Null for none; the posted text itself
     * when it is not JSON, which CustomReports::filtersProblem() refuses.
     *
     * @param  mixed $posted
     * @return mixed
     */
    public static function filterFromForm( $posted ) {

        $posted = trim( (string) $posted );

        if ( $posted === '' ) {

            return null;
        }

        $decoded = json_decode( $posted, true );

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $posted;
    }

    /**
     * The submitted rows, one per step row of the form, in order.
     *
     * The form posts each step's fields as parallel arrays -- stepName[],
     * stepEvent[], stepCustomEvent[], stepMatch[] -- and its conditions as
     * arrays keyed by the step's position, stepConditionProperty[N][] and its
     * Operator and Value siblings, which the builder renumbers as steps move.
     * stepKind[], stepPath[] and stepGoalEventDefinitionId[] are read too, so a
     * post from a builder before Update079 is refused rather than half read.
     *
     * The event picker's "another event of yours" names the event in the field
     * beside it, as on the goal event definition form.
     *
     * @return list<array<string, mixed>> list of { name, kind, path, goal_event_definition_id, event, custom, match, conditions }
     */
    public function rowsFromRequest() {

        $field = function ( $name ) {

            return (array) $this->getParam( $name );
        };

        $names      = $field( 'stepName' );
        $kinds      = $field( 'stepKind' );
        $paths      = $field( 'stepPath' );
        $goals      = $field( 'stepGoalEventDefinitionId' );
        $events     = $field( 'stepEvent' );
        $customs    = $field( 'stepCustomEvent' );
        $matches    = $field( 'stepMatch' );
        $properties = $field( 'stepConditionProperty' );
        $operators  = $field( 'stepConditionOperator' );
        $values     = $field( 'stepConditionValue' );

        $indexes = array_unique( array_merge( array_keys( $names ), array_keys( $kinds ), array_keys( $paths ),
            array_keys( $goals ), array_keys( $events ), array_keys( $values ) ) );
        sort( $indexes );

        $scalar = static function ( $list, $key ) {

            return isset( $list[ $key ] ) && is_scalar( $list[ $key ] ) ? (string) $list[ $key ] : '';
        };

        $rows = [];

        foreach ( $indexes as $i ) {

            $conditions = [];

            foreach ( (array) ( $values[ $i ] ?? [] ) as $c => $value ) {

                $conditions[] = [
                    'property' => $scalar( (array) ( $properties[ $i ] ?? [] ), $c ),
                    'operator' => $scalar( (array) ( $operators[ $i ] ?? [] ), $c ),
                    'value'    => is_scalar( $value ) ? (string) $value : '',
                ];
            }

            $picked = array_key_exists( $i, $events ) ? $scalar( $events, $i ) : \OWA\Module\Base\Classes\FunnelStep::DEFAULT_EVENT;
            $custom = $picked === \OWA\Module\Base\Entity\GoalEventDefinition::TRIGGER_CUSTOM;

            $rows[] = [
                'name'                     => $scalar( $names, $i ),
                'kind'                     => $scalar( $kinds, $i ),
                'path'                     => $scalar( $paths, $i ),
                'goal_event_definition_id' => $scalar( $goals, $i ),
                'event'                    => $custom ? trim( $scalar( $customs, $i ) ) : trim( $picked ),
                'custom'                   => $custom,
                'match'                    => $scalar( $matches, $i ),
                'conditions'               => $conditions,
            ];
        }

        return $rows;
    }

    /**
     * The steps submitted rows make, as a definition stores them.
     *
     * A blank row is skipped, and so is a row of a kind no longer saved, which
     * validate() refuses. A step with no name is named for its page or its
     * event (FunnelStep::defaultName()): the builder does not ask for a name,
     * and keeps a stored one only while the step it names is unchanged.
     *
     * @param  array<array<mixed>> $rows  as rowsFromRequest() makes them
     * @return list<array<string, mixed>>
     */
    public static function stepsFromForm( array $rows ) {

        $steps = [];

        foreach ( $rows as $row ) {

            $step = is_array( $row )
                ? \OWA\Module\Base\Classes\FunnelStep::fromRow( $row, count( $steps ) + 1 ) : null;

            if ( $step !== null ) {

                $steps[] = $step;
            }
        }

        return $steps;
    }

    public function action() {

        $id   = (string) $this->getParam( 'visualizationId' );
        $user = \OWA\Core\CoreAPI::getCurrentUser();

        $report = \OWA\Core\CoreAPI::entityFactory( 'base.custom_report' );

        $propertyId = (string) $this->getParam( 'propertyId' );

        /*
         * Saved only to a Property the author may report on, a create as well
         * as an edit: edit_reports is held on every Property. Refused as a
         * funnel that does not exist is, so a Property's funnels are not told
         * apart from none.
         */
        if ( ! \OWA\Module\Base\Classes\CustomReports::mayReportOn( $propertyId ) ) {

            $this->setStatusCode( 2514 );
            $this->setRedirectAction( 'base.customReports' );

            return;
        }

        if ( $id ) {

            /*
             * Only one of this Property. One of another, or one that is gone,
             * is refused as the editor refuses it, and nothing is written.
             */
            $existing = \OWA\Module\Base\Classes\CustomReports::loadOf( $id, $propertyId );

            if ( ! $existing ) {

                $this->setStatusCode( 2514 );
                $this->setRedirectAction( 'base.customReports' );

                return;
            }

            /*
             * Authorised against the stored row, as CustomReportSave is: its
             * author, or someone who administers users. Without it anyone with
             * edit_reports could overwrite somebody's funnel by its id.
             */
            $may = \OWA\Module\Base\Classes\CustomReports::mayEdit(
                $existing, (string) $user->getUserData( 'user_id' ), (bool) $user->isCapable( 'edit_users' ) );

            if ( ! $may ) {

                $this->setStatusCode( 2515 );
                $this->setRedirectAction( 'base.customReports' );

                return;
            }

            $report->load( $id );
        }

        $steps = self::stepsFromForm( $this->rowsFromRequest() );

        $definition = [ 'steps' => $steps ];

        $constraints = self::filterFromForm( $this->getParam( 'dimensionFilters' ) );

        if ( is_array( $constraints ) && $constraints ) {

            $definition['dimensionFilters'] = $constraints;
        }

        $report->set( 'name', trim( (string) $this->getParam( 'name' ) ) );
        $report->set( 'report_type',
            \OWA\Module\Base\Entity\CustomReport::TYPE_VISUALIZATION );
        $report->set( 'visualization_type', $this->getParam( 'visualizationType' ) ?: 'funnel' );
        /*
         * ENCODED. The column is a blob holding JSON -- CustomReports::save()
         * json_encodes before writing, and load() decodes on the way back.
         * Handing it an array stores the string "Array", which is what a
         * PHP array casts to, and the visualization then renders nothing.
         */
        $report->set( 'definition', json_encode( $definition ) );
        $report->set( 'last_updated_timestamp', \OWA\Core\CoreAPI::getRequestTimestamp() );
        /*
         * Listed to, and opened by, everybody with access to the Property, or
         * only its author. See CustomReports::mayView().
         */
        $report->set( 'is_shared', $this->getParam( 'isShared' ) ? 1 : 0 );

        if ( $report->wasPersisted() ) {

            $report->update();

        } else {

            $report->set( 'id', \OWA\Core\Lib::randomId( \OWA\Core\Lib::useNarrowGuid() ) );
            $report->set( 'user_id', (string) $user->getUserData( 'user_id' ) );
            // Of the Property the builder was on, for good.
            $report->set( 'property_id', $propertyId );
            $report->set( 'creation_timestamp', \OWA\Core\CoreAPI::getRequestTimestamp() );
            $report->create();
        }

        /*
         * Straight to the visualization itself, like a saved report goes to the
         * report. The author's next question is whether it looks right, and a
         * roster cannot answer that.
         */
        $this->set( 'reportId',
            \OWA\Module\Base\Controller\Report::CUSTOM_PREFIX . $report->get( 'id' ) );

        if ( $propertyId !== '' ) {

            $this->set( 'propertyId', $propertyId );
        }

        $this->setRedirectAction( 'base.report' );
    }

    /**
     * Send them back to the builder, carrying what they typed.
     *
     * A REDIRECT rather than rendering the form from here.
     *
     * The report builder refuses by constructing CustomReportEdit and returning
     * its doAction(). Here that, or setting the subview and view directly,
     * renders an empty document: this controller is an AdminController (which
     * is what makes the success redirect carry its data) and the edit screen is
     * a ReportController that needs its own chrome. Redirecting is what the rest
     * of the admin does on a refused save. The submitted values ride along so the form
     * comes back filled in rather than blank -- losing someone's typing is a
     * worse failure than the one being reported.
     */
    public function errorAction() {

        $this->set( 'visualizationId', $this->getParam( 'visualizationId' ) );
        $this->set( 'name', $this->getParam( 'name' ) );
        $this->set( 'visualizationType', $this->getParam( 'visualizationType' ) );

        // Shared and the filter come back as they were posted, like the steps.
        $this->set( 'isShared', $this->getParam( 'isShared' ) ? 1 : 0 );
        $this->set( 'dimensionFilters', (string) $this->getParam( 'dimensionFilters' ) );

        /*
         * The steps as ONE encoded param.
         *
         * A redirect carries a query string, and an array put on one arrives as
         * the literal "Array" -- so the two parallel step arrays cannot ride
         * along as themselves. Encoded together they survive intact, which
         * matters most in exactly the case that gets refused: a funnel someone
         * has typed several steps into.
         */
        /*
         * EVERY row, blank ones and conditions with no value included, and the
         * event as picked: this is the refusal path, so it carries back what
         * somebody typed rather than what will be stored.
         */
        $steps = [];

        foreach ( $this->rowsFromRequest() as $row ) {

            $steps[] = [
                'name'         => $row['name'],
                'kind'         => \OWA\Module\Base\Classes\FunnelStep::KIND_EVENT,
                'event'        => $row['custom'] ? \OWA\Module\Base\Entity\GoalEventDefinition::TRIGGER_CUSTOM : $row['event'],
                'custom_event' => $row['custom'] ? $row['event'] : '',
                'match'        => \OWA\Module\Base\Classes\FunnelStep::matchOf( $row ),
                'conditions'   => $row['conditions'],
            ];
        }

        $this->set( 'submittedSteps', json_encode( $steps ) );

        /*
         * The REASONS, carried the same way the steps are.
         *
         * A redirect keeps nothing the controller set on itself, so without
         * this every per-field message would be dropped and the author would
         * see only the chrome's generic "the form data contained one or more
         * errors". For a path that is survivable -- the field is right there
         * and its problem is usually obvious. For a condition it often is not:
         * "a click event does not carry page_title" is the whole of what the
         * author needs, and without it there is nothing on the screen to
         * explain why an ordinary-looking choice was refused.
         *
         * Encoded together, because a redirect turns an array into the literal
         * "Array" -- the same reason the steps travel that way.
         */
        $this->set( 'validationErrors', json_encode( (array) $this->getValidationErrorMsgs() ) );

        $propertyId = (string) $this->getParam( 'propertyId' );

        if ( $propertyId !== '' ) {

            $this->set( 'propertyId', $propertyId );
        }

        $this->set( 'error_code', 3002 );
        $this->setRedirectAction( 'base.visualizationEdit' );
    }
}
