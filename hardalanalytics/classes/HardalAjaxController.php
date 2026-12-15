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
        $this->content_only = true;
        $this->ajax = true;
    }

    // JSON requests need core context, never the storefront cart presenter.
    final public function initContent()
    {
    }

    final public function display()
    {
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
                && (!isset($_SERVER['HTTP_ORIGIN']) || strcasecmp($_SERVER['HTTP_ORIGIN'], 'https://' . ($_SERVER['HTTP_HOST'] ?? '')) === 0)
                && ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') === 'same-origin') {
                $scope = $this->module->trackingScope();
                if ($scope === '') {
                    echo '{"ok":false}';

                    return;
                }
                $cookie = $this->context->cookie;
                $binding = implode(':', ['hardalanalytics', $scope, Tools::getToken(false), $cookie->session_id ?? '', $cookie->id_guest ?? '',
                    $cookie->date_add ?? '', $this->context->customer->id ?? 0, (int) $this->module->signedIn()]);
                $provided = $_SERVER['HTTP_X_HARDAL_TOKEN'] ?? '';
                $nonce = substr($provided, 0, 32);
                $bootstrap = $this->allowsBootstrap() && ($_POST['bootstrap'] ?? '') === '1';
                if ($bootstrap) {
                    $nonce = bin2hex(random_bytes(16));
                }
                $token = $nonce . hash_hmac('sha256', $binding . ':' . $nonce, _COOKIE_KEY_);
                if ($bootstrap
                    && ($_POST['scope_id'] ?? '') === $scope) {
                    $result = [
                        'ok' => true, 'token' => $token, 'signedIn' => $this->module->signedIn(),
                        'currency' => $this->context->currency->iso_code,
                        'precision' => (int) ($this->context->currency->precision ?? 2),
                    ];
                    $event = $this->module->consumeAccountEvent();
                    if ($event !== null) {
                        $result['accountEvent'] = $event;
                    }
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
        $value = $_POST[$name] ?? '';

        return is_string($value) ? $value : '';
    }

    abstract protected function responseBody();
}
