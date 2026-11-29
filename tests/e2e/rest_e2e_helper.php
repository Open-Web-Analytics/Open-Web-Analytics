<?php
/**
 * REST route fixture provisioner for the self-host e2e runner.
 *
 * A registration or wiring error in a REST route -- a class that does not exist,
 * a route name that does not match, a controller that cannot be constructed --
 * passes the unit suite and only surfaces over HTTP. This helper supplies what a spec needs
 * to call them for real:
 *
 *   provision            create an admin user + a site, return their identifiers
 *                        and an application password for the user
 *   cleanup              remove what provision() created
 *   modules              which modules are active -- a module that is not active
 *                        never runs registerRestApiRoute(), so its routes do not
 *                        exist and a spec must not assert them
 *   routes               every registered route, as METHOD module/version/route
 *
 * Like the other e2e helpers this writes, so it HARD-REFUSES unless booted
 * against the throwaway scratch DB the self-host harness provisions.
 */

if (!isset($_SERVER['HTTP_USER_AGENT'])) {
    $_SERVER['HTTP_USER_AGENT'] =
        'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 '
        . '(KHTML, like Gecko) Chrome/120.0 Safari/537.36';
}
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '203.0.113.10';

const SCRATCH_DB_SENTINEL = 'owa_e2e_selfhost';
const FIXTURE_TAG         = 'e2e-rest';

$owa_root = dirname(__DIR__, 2) . '/';
require_once($owa_root . 'owa.php');
new owa(['tracking_mode' => true, 'request_type' => 'tracking']);

$connected_db = (string) \OWA\Core\CoreAPI::getSetting('base', 'db_name');
$allowed_db   = getenv('OWA_E2E_DB_NAME') ?: SCRATCH_DB_SENTINEL;

if ($connected_db !== $allowed_db) {
    fwrite(STDERR, "[rest_e2e_helper] REFUSING to run: connected DB '$connected_db' "
        . "is not the scratch sentinel '$allowed_db'. This helper only runs under "
        . "the self-host e2e runner.\n");
    exit(3);
}

$cmd = $argv[1] ?? '';

switch ($cmd) {
    case 'provision': out(provision()); break;
    case 'cleanup':   out(cleanup());   break;
    case 'modules':   out(['active' => (array) \OWA\Core\CoreAPI::getSetting('base', 'modules')]); break;
    case 'routes':    out(['routes' => routes()]); break;
    default:
        fwrite(STDERR, "Unknown command '$cmd'. Use: provision | cleanup | modules | routes\n");
        exit(2);
}

/** @return list<string> every registered route, "<METHOD> <module>/<version>/<route>", sorted */
function routes(): array
{
    $out = [];

    foreach ((array) \OWA\Core\CoreAPI::serviceSingleton()->restApiRoutes as $module => $versions) {
        foreach ((array) $versions as $version => $routes) {
            foreach ((array) $routes as $route => $methods) {
                foreach (array_keys((array) $methods) as $method) {
                    $out[] = "$method $module/$version/$route";
                }
            }
        }
    }

    sort($out);

    return $out;
}

function out(array $result): void
{
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
}

/**
 * An admin user (so every route's capability check passes), an application
 * password for it, and a site to operate on.
 */
function provision(): array
{
    cleanup();

    $user_id = FIXTURE_TAG . '-admin@owatest.example.com';

    $u = \OWA\Core\CoreAPI::entityFactory('base.user');
    $u->createNewUser($user_id, 'admin', 'pw-' . FIXTURE_TAG, $user_id, 'OWA REST e2e admin');
    $u->load($u->generateId($user_id), 'user_id');

    $site_domain = 'https://' . FIXTURE_TAG . '.example.com';

    $s = \OWA\Core\CoreAPI::entityFactory('base.site');
    $s->set('id', $s->generateId($site_domain));
    $s->set('site_id', $s->generateId($site_domain));
    $s->set('domain', $site_domain);
    $s->set('name', 'OWA REST e2e site');
    $s->set('description', 'fixture');
    $s->create();

    return [
        'user_id'  => $user_id,
        'token'    => (string) (\OWA\Module\Base\Classes\AppPasswords::create($user_id, 'e2e REST', \OWA\Module\Base\Classes\AppPasswords::SCOPE_FULL)['token'] ?? ''),
        'site_id'  => $s->get('site_id'),
        'domain'   => $site_domain,
    ];
}

function cleanup(): array
{
    \OWA\Module\Base\Classes\AppPasswords::revokeAllForUser(FIXTURE_TAG . '-admin@owatest.example.com');

    $db = \OWA\Core\CoreAPI::dbSingleton();

    // Users and sites this fixture created, matched on the tag so a stray run
    // cannot delete anything a different spec relies on.
    $db->deleteFrom('owa_user');
    $db->where('user_id', '%' . FIXTURE_TAG . '%', 'LIKE');
    $db->executeQuery();

    $db = \OWA\Core\CoreAPI::dbSingleton();
    $db->deleteFrom('owa_site');
    $db->where('domain', '%' . FIXTURE_TAG . '%', 'LIKE');
    $db->executeQuery();

    return ['cleaned' => FIXTURE_TAG];
}
