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
        return [
            'ok' => true,
            'event' => $this->module->consumeAuthEvent(),
            'wishlist' => $this->module->consumeWishlist(),
            'refunds' => $this->module->consumeRefunds(),
        ];
    }
}
