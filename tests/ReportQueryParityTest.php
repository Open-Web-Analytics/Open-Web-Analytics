<?php

require_once __DIR__ . '/bootstrap_owa.php';
require_once __DIR__ . '/RestControllerTestCase.php';
require_once __DIR__ . '/AjaxRequestTrait.php';
require_once __DIR__ . '/RestHttpTrait.php';

use OWA\Module\Base\Classes\AppPasswords;
use OWA\Module\Base\Classes\Cube\Cubes;

/**
 * One report query, two transports: base.reportQueryAjax (the session and
 * its nonce) and POST base/v2/reports (an application password) answer the
 * same query with the same data.
 */
final class ReportQueryParityTest extends RestControllerTestCase
{
    use AjaxRequestTrait;
    use RestHttpTrait;

    /** @var string|null the Property whose cube this test made */
    private $property = null;

    /** @var string|null */
    private $user_id = null;

    protected function tearDown(): void
    {
        if ($this->property) {
            foreach (['', '_rebuild', '_computed', '_lists'] as $suffix) {
                \OWA\Core\CoreAPI::dbSingleton()->query(sprintf('DROP TABLE IF EXISTS %s%s', Cubes::tableFor($this->property), $suffix));
            }
        }

        if ($this->user_id) {
            AppPasswords::revokeAllForUser($this->user_id);
        }

        Cubes::forgetExistence();
        $this->signedInBy(null);

        parent::tearDown();
    }

    public function testBothTransportsAnswerTheSameData(): void
    {
        $site           = $this->makeSite('parity');
        $this->property = Cubes::propertyIdForSite($site['site_id']);
        $this->assertTrue(Cubes::create($this->property));
        Cubes::forgetExistence();

        $day = date('Ymd');

        foreach ([['/a', 3], ['/b', 1], ['/c', 2]] as $n => [$path, $count]) {
            for ($i = 0; $i < $count; $i++) {
                $id    = 995000 + $n * 10 + $i;
                $event = Cubes::entityFor($this->property);
                $event->setProperties(['id' => $id, 'event_type' => 'page_view', 'site_id' => $site['site_id'],
                    'visitor_id' => 7000 + $id, 'session_id' => 8000 + $id, 'ts' => strtotime($day . ' 12:00:00') * 1000000 + $id,
                    'yyyymmdd' => (int) $day, 'page_path' => $path]);
                $this->assertTrue((bool) $event->create(), 'seeding the cube failed');
            }
        }

        $query = ['metrics' => [ 'pageViews' ], 'dimensions' => [ 'pagePath' ], 'sort' => [ [ 'name' => 'pageViews', 'descending' => true ] ], 'period' => 'today',
            'siteId' => $site['site_id'], 'resultsPerPage' => 2,
            'dimensionFilters' => [['dimension' => 'pagePath', 'operator' => '!=', 'value' => '/b']],
            'metricFilters' => [['metric' => 'pageViews', 'operator' => '>=', 'value' => '2']]];

        // POST base/v2/reports, signed in by an application password.
        $user          = $this->makeUser('admin', 'parity');
        $this->user_id = $user['user_id'];
        $token         = AppPasswords::create($user['user_id'], 'parity')['token'];

        $rest = $this->http('POST', ['owa_rest_params' => 'base/v2/reports'],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'], [], json_encode($query));

        // base.reportQueryAjax, signed in by the session, as the widgets send it.
        $this->authenticateAs('admin');
        $this->signedInBy('cookies');

        $ajax = $this->ajax(new \OWA\Module\Base\Controller\ReportQueryAjax(
            json_decode(json_encode($query), true) + ['do' => 'base.reportQueryAjax', 'nonce' => self::nonceFor('base.reportQueryAjax')]));

        $this->assertSame(200, $rest['status'], $rest['raw']);
        $this->assertSame(200, $ajax['status'], json_encode($ajax['json']));
        $this->assertSame(['/a', '/c'], array_map(fn ($r) => $r['pagePath']['value'], $rest['json']['data']['resultsRows']));
        $this->assertSame($rest['json']['data'], $ajax['json']['data']);
    }
}
