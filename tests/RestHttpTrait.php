<?php

/** A request built from the superglobals, its body given rather than read from php://input. */
class RestHttpRequest extends \OWA\Core\RequestContainer
{
    public static $body = '';

    protected function readBody($max)
    {
        return $max < 0 ? self::$body : substr(self::$body, 0, $max + 1);
    }
}

/**
 * Sends a REST request through api/index.php's path: a RequestContainer built
 * from the request's superglobals, then CoreAPI::handleRestRequest(), which
 * routes it, runs the controller and renders the body.
 *
 * For a RestControllerTestCase: the request mode is rest.
 */
trait RestHttpTrait
{
    /**
     * @param  array<string, mixed> $query   the query string, as $_GET
     * @param  array<string, mixed> $headers server variables: HTTP_AUTHORIZATION, CONTENT_TYPE
     * @param  array<string, mixed> $form    a form-encoded body, as $_POST
     * @return array{status: int, json: mixed, raw: string}
     */
    protected function http(string $method, array $query, array $headers = [], array $form = [], string $body = ''): array
    {
        $service = \OWA\Core\CoreAPI::serviceSingleton();
        $saved   = [$_SERVER, $_GET, $_POST, $service->request];
        $auth    = \OWA\Core\Auth::get_instance();

        $_SERVER = array_merge($_SERVER, [
            'REQUEST_METHOD' => $method,
            'HTTP_HOST'      => 'owa.example.test',
            'SERVER_PORT'    => 443,
            'HTTPS'          => 'on',
            'REQUEST_URI'    => '/owa/api/index.php?' . http_build_query($query),
        ], $headers);
        $_GET  = $query;
        $_POST = $form;
        RestHttpRequest::$body = $body;

        // A request starts with no one signed in.
        $this->resetCurrentUser();
        foreach (['auth_method' => '', '_is_user' => false] as $name => $value) {
            (new \ReflectionProperty($auth, $name))->setValue($auth, $value);
        }

        \OWA\Core\Response::begin();

        // api/index.php boots out of tracking mode, so the params are cleaned
        // (Sanitize::cleanInput(): an empty value is not given).
        $tracking = \OWA\Core\CoreAPI::getSetting('base', 'tracking_mode');

        try {
            \OWA\Core\CoreAPI::setSetting('base', 'tracking_mode', false);
            $service->request = new RestHttpRequest();
            \OWA\Core\CoreAPI::setSetting('base', 'tracking_mode', $tracking);

            ob_start();
            $returned = \OWA\Core\CoreAPI::handleRestRequest();
            $printed  = ob_get_clean();
            $raw      = (string) ($returned ?: $printed);

            return ['status' => \OWA\Core\Response::current()->status(), 'json' => json_decode($raw, true), 'raw' => $raw];
        } finally {
            \OWA\Core\CoreAPI::setSetting('base', 'tracking_mode', $tracking);
            [$_SERVER, $_GET, $_POST, $service->request] = $saved;
        }
    }
}
