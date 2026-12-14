<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

abstract class HardalAjaxController extends ModuleFrontController
{
    public $ajax = true;
    public $display_header = false;
    public $display_footer = false;

    public function init()
    {
        parent::init();
        $this->ajax = true;
    }

    final public function displayAjax()
    {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: private, no-store, no-cache, must-revalidate');
            header('X-Content-Type-Options: nosniff');
        }
        $result = ['ok' => false];
        try {
            if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
                && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
                && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') === 'same-origin') {
                $scope = $this->module->trackingScope();
                if ($scope === '') {
                    echo '{"ok":false}';

                    return;
                }
                $token = hash('sha256', 'hardalanalytics:' . $scope . ':' . Tools::getToken(false));
                if ($this->allowsBootstrap() && ($_POST['bootstrap'] ?? '') === '1'
                    && ($_POST['scope_id'] ?? '') === $scope) {
                    $cookie = $this->context->cookie;
                    if (empty($cookie->hardal_session)) {
                        $cookie->hardal_session = bin2hex(random_bytes(16));
                        $cookie->write();
                    }
                    $owner = implode(':', [
                        $scope, $cookie->hardal_session, $cookie->session_id ?? '', $cookie->id_guest ?? '',
                        $this->context->customer->id ?? 0, (int) $this->context->customer->isLogged(),
                    ]);
                    $result = ['ok' => true, 'token' => $token, 'owner' => hash_hmac('sha256', $owner, Tools::getToken(false))];
                } elseif (hash_equals($token, $_SERVER['HTTP_X_HARDAL_TOKEN'] ?? '')) {
                    $result = $this->responseBody();
                } elseif (!empty($_SERVER['HTTP_X_HARDAL_TOKEN'])) {
                    $result['error'] = 'token';
                }
            }
        } catch (Throwable $error) {
            // Malformed requests and unavailable products must not expose details.
        }
        echo json_encode($result) ?: '{"ok":false}';
    }

    protected function allowsBootstrap()
    {
        return false;
    }

    protected function input($name)
    {
        $value = Tools::getValue($name, '');

        return is_string($value) ? $value : '';
    }

    abstract protected function responseBody();
}
