<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__DIR__, 2) . '/classes/HardalAjaxController.php';

class HardalanalyticsAutheventModuleFrontController extends HardalAjaxController
{
    protected function allowsBootstrap()
    {
        return true;
    }

    protected function responseBody()
    {
        return $this->module->claimEvents($this->input('consent'));
    }
}
