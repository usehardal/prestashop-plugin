<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__DIR__, 2) . '/classes/HardalAjaxController.php';

class HardalanalyticsIdentityModuleFrontController extends HardalAjaxController
{
    protected function responseBody()
    {
        $data = ($_POST['consent'] ?? '') === 'granted' ? $this->module->buildIdentity() : null;

        return $data ? ['ok' => true] + $data : ['ok' => false];
    }
}
