<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * Records a consent withdrawal in PrestaShop's own visitor cookie. psgdpr logs grants but
 * never refusals, so without this a stored grant would come back on the next page.
 * It can only ever deny, and only for the browser that sends it.
 */
class HardalanalyticsWithdrawModuleFrontController extends ModuleFrontController
{
    public $ajax = true;

    public function initContent()
    {
    }

    public function displayAjax()
    {
        if (!headers_sent()) {
            header('Cache-Control: private, no-store');
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            // Same format and clock as psgdpr_log.date_add, so a later grant wins again.
            $this->context->cookie->hardalanalytics_denied = date('Y-m-d H:i:s');
            $this->context->cookie->write();
        }
        http_response_code(204);
    }
}
