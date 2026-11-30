<?php

/**
 * Drives a Core\Controller\Ajax endpoint as index.php would: web_app mode, a
 * request method and Content-Type, the controller's doAction(), and the
 * rendered body.
 *
 * Restores the request mode, method and server variables afterwards;
 * RestControllerTestCase runs everything else in rest_api mode.
 */
trait AjaxRequestTrait
{
    /**
     * @return array status, json (decoded body), ran (the controller's data)
     */
    protected function ajax($controller, string $method = 'POST', string $contentType = 'application/json'): array
    {
        $request = \OWA\Core\CoreAPI::serviceSingleton()->request;
        $mode    = \OWA\Core\CoreAPI::getSetting('base', 'request_type');
        $type    = $request->request_type;
        $server  = $request->server;

        \OWA\Core\CoreAPI::setSetting('base', 'request_type', 'ui');
        $request->request_type = $method;
        $request->server = array_merge((array) $server, ['CONTENT_TYPE' => $contentType]);
        \OWA\Core\Response::begin();

        try {
            $data = (array) $controller->doAction();

            ob_start();
            $returned = \OWA\Core\CoreAPI::displayView($data);
            $printed  = ob_get_clean();

            return [
                'status' => \OWA\Core\Response::current()->status(),
                'json'   => json_decode((string) ($returned ?: $printed), true),
                'data'   => $data,
            ];
        } finally {
            \OWA\Core\CoreAPI::setSetting('base', 'request_type', $mode);
            $request->request_type = $type;
            $request->server = $server;
        }
    }

    /** As though authenticated by $method earlier in this request; null for nobody. */
    protected function signedInBy(?string $method): void
    {
        $auth = \OWA\Core\Auth::get_instance();

        foreach (['auth_method' => $method, '_is_user' => false] as $name => $value) {
            $p = new \ReflectionProperty($auth, $name);
            $p->setValue($auth, $value);
        }
    }

    /** A nonce for this action and the current user. */
    protected static function nonceFor(string $action): string
    {
        return \OWA\Core\CoreAPI::createNonce($action);
    }
}
