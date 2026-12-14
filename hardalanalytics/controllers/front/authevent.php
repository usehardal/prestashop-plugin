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
        if ($this->input('received') === '1') {
            return ['ok' => $this->module->acknowledgeDelivery($this->input('id'), $this->input('receipt'))];
        }

        return $this->module->claimDeliveries($this->input('resume'));
    }
}
