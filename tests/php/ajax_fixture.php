<?php

class ModuleFrontController
{
    public $module;
    public $context;
    public $content_only = false;
    public $initialized = false;

    public function init()
    {
        $this->initialized = true;
        $this->display_header = $this->display_footer = true;
    }

    public function initContent()
    {
        $this->context->cart->getCartRules();
        throw new RuntimeException('JSON request reached the storefront cart presenter');
    }

    public function display()
    {
        throw new RuntimeException('JSON request rendered a storefront template');
    }
}

foreach (['identity', 'snapshot'] as $controller) {
    require_once dirname(__DIR__, 2) . '/hardalanalytics/controllers/front/' . $controller . '.php';
}

function hardalRequest($module, $name, $params)
{
    $class = 'Hardalanalytics' . $name . 'ModuleFrontController';
    $controller = new $class();
    $controller->module = $module;
    $controller->context = $module->context;
    $_POST = Tools::$values = $params;
    ob_start();
    $controller->init();
    if (!$controller->initialized) {
        throw new RuntimeException('Core context initialization was skipped');
    }
    if (!$controller->content_only && ($controller->display_header || $controller->display_footer)) {
        throw new RuntimeException('JSON request enabled storefront rendering');
    }
    $controller->initContent();
    if ($controller->ajax) {
        $controller->displayAjax();
    } else {
        $controller->display();
    }

    return json_decode(ob_get_clean(), true);
}
