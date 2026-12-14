<?php

class ModuleFrontController
{
    public $module;
    public $context;
}

foreach (['authevent', 'identity', 'snapshot'] as $controller) {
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
    $controller->displayAjax();

    return json_decode(ob_get_clean(), true);
}
