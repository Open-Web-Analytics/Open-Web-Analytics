<?php

use OWA\Module\Base\Classes\ConstraintParts;
use OWA\Module\Base\Classes\ResultSetManager;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap_owa.php';

/**
 * A filter's two forms: parts, which a definition stores, and text, which a
 * URL carries and ResultSetManager reads (Classes\ConstraintParts).
 */
final class ConstraintPartsTest extends TestCase
{
    /** @return array<string, array{0: string, 1: list<array<string, string>>}> text => parts */
    public static function pairs(): array
    {
        return [
            'is'                   => [ 'sessionMedium==referral',
                [ [ 'dimension' => 'sessionMedium', 'value' => 'referral' ] ] ],
            'two clauses'          => [ 'sessionMedium==referral,pageTitle=@tent',
                [ [ 'dimension' => 'sessionMedium', 'value' => 'referral' ],
                  [ 'dimension' => 'pageTitle', 'operator' => '=@', 'value' => 'tent' ] ] ],
            'has a value'          => [ 'attributedAd!=(not set)',
                [ [ 'dimension' => 'attributedAd', 'operator' => 'notEmpty' ] ] ],
            'is not set'           => [ 'attributedAd==(not set)',
                [ [ 'dimension' => 'attributedAd', 'operator' => 'empty' ] ] ],
            'an escaped comma'     => [ 'pageTitle==a%2Cb',
                [ [ 'dimension' => 'pageTitle', 'value' => 'a,b' ] ] ],
            'an escaped percent'   => [ 'pageTitle=@50%25 off',
                [ [ 'dimension' => 'pageTitle', 'operator' => '=@', 'value' => '50% off' ] ] ],
            'an operator in a value' => [ 'pageTitle==a==b',
                [ [ 'dimension' => 'pageTitle', 'value' => 'a==b' ] ] ],
            'a regular expression' => [ 'attributedCampaign!~^[(](direct|organic)[)]$',
                [ [ 'dimension' => 'attributedCampaign', 'operator' => '!~', 'value' => '^[(](direct|organic)[)]$' ] ] ],
            'nothing'              => [ '', [] ],
        ];
    }

    /** @dataProvider pairs */
    public function testTextBecomesPartsAndBackExactly( string $text, array $parts ): void
    {
        $this->assertSame( $parts, ConstraintParts::fromText( $text ) );
        $this->assertSame( $text, ConstraintParts::toText( $parts ) );
    }

    /** Every operator the engine runs comes back as itself. */
    public function testEveryOperatorRoundTrips(): void
    {
        foreach ( array_keys( ResultSetManager::CONSTRAINT_OPERATORS ) as $operator ) {

            $text = 'pageViews' . $operator . '5';

            $this->assertSame( $text, ConstraintParts::toText( ConstraintParts::fromText( $text ) ), $operator );
        }
    }

    /** The parts read what ResultSetManager reads from the same text. */
    public function testThePartsAreWhatTheEngineReads(): void
    {
        $text   = 'pageTitle==a%2Cb,pageViews>=5,pagePath!@/x,sessionMedium!=(not set)';
        $engine = ( new ResultSetManager() )->parseConstraintsString( $text );

        $this->assertSame( [ 'pageTitle', 'pageViews', 'pagePath', 'sessionMedium' ], array_column( $engine, 'name' ) );
        $this->assertSame( [ 'a,b', '5', '/x' ], array_column( array_slice( ConstraintParts::fromText( $text ), 0, 3 ), 'value' ) );
        $this->assertSame( [ '==', '>=', '!@', '!=' ], array_column( $engine, 'operator' ) );
    }

    /** A clause with no operator after a name is not a part; an empty clause is none. */
    public function testAClauseWithNoOperatorIsNotRead(): void
    {
        $this->assertNull( ConstraintParts::fromText( 'sessionMedium' ) );
        $this->assertNull( ConstraintParts::fromText( 'sessionMedium==x,==direct' ) );
        $this->assertSame( [ [ 'dimension' => 'sessionMedium', 'value' => 'x' ] ],
            ConstraintParts::fromText( 'sessionMedium==x,, ' ) );
    }

    /** A part's fromParam value comes from the request, escaped; a missing one is empty. */
    public function testFromParamReadsTheRequestValue(): void
    {
        $parts = [ [ 'dimension' => 'pagePath', 'fromParam' => 'pagePath' ], [ 'dimension' => 'eventName', 'value' => 'click' ] ];

        $this->assertSame( 'pagePath==/a%2Cb,eventName==click', ConstraintParts::toText( $parts, [ 'pagePath' => '/a,b' ] ) );
        $this->assertSame( 'pagePath==,eventName==click', ConstraintParts::toText( $parts ) );
    }

    /**
     * Every filter in every shipped definition is parts in dimensionFilters
     * or metricFilters, at the report and at each widget, and none is under
     * the old key.
     */
    public function testEveryShippedFilterIsParts(): void
    {
        $seen = 0;
        $bad  = [];

        foreach ( glob( \OWA\Core\Env::root() . '/modules/*/reports/*.json' ) as $file ) {

            $definition = json_decode( (string) file_get_contents( $file ), true );
            $name       = basename( $file );
            $holders    = [ "$name settings" => (array) ( $definition['settings'] ?? [] ) ];

            foreach ( (array) ( $definition['widgets'] ?? [] ) as $i => $widget ) {
                $holders[ "$name widget $i" ] = (array) $widget;
            }

            foreach ( $holders as $where => $holder ) {

                if ( array_key_exists( 'constraints', $holder ) ) {
                    $bad[] = "$where: constraints";
                }

                foreach ( [ 'dimension', 'metric' ] as $kind ) {

                    if ( ! array_key_exists( $kind . 'Filters', $holder ) ) {
                        continue;
                    }

                    $seen++;

                    foreach ( ConstraintParts::problems( $holder[ $kind . 'Filters' ], $kind, true ) as $problem ) {
                        $bad[] = "$where: $problem";
                    }
                }
            }
        }

        $this->assertGreaterThan( 15, $seen, 'no filters were read, so this would pass vacuously' );
        $this->assertSame( [], $bad, "Shipped filters that are not parts:\n" . implode( "\n", $bad ) );
    }
}
