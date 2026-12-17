<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Records a grant from Hardal's psgdpr checkbox when its form is submitted. psgdpr 1.4.4
 * posts its own AddLog request with ajax=true to a controller that only logs in display(),
 * so PrestaShop runs no logging code and the grant is lost on the next page. From 1.4.5
 * psgdpr logs that request itself and this controller records nothing.
 */
class HardalanalyticsGrantModuleFrontController extends ModuleFrontController
{
    public $ajax = true;

    public function initContent()
    {
    }

    public function displayAjax()
    {
        if (!headers_sent()) {
            header('Cache-Control: private, no-store');
            http_response_code(204);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && $this->sameOrigin()) {
            $this->module->recordGrant();
        }
    }

    // Another site must not grant consent for this visitor.
    private function sameOrigin()
    {
        if (isset($_SERVER['HTTP_SEC_FETCH_SITE'])) {
            return $_SERVER['HTTP_SEC_FETCH_SITE'] === 'same-origin';
        }
        $origin = parse_url((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
        if (empty($origin['host'])) {
            return false;
        }
        $host = $origin['host'] . (isset($origin['port']) ? ':' . $origin['port'] : '');

        return strcasecmp($host, (string) ($_SERVER['HTTP_HOST'] ?? '')) === 0;
    }
}
