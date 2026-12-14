<?php
/**
 * Hardal Analytics for PrestaShop 8 and 9.
 *
 * Returns and clears a one-time login or sign_up flag. The response contains
 * no customer traits and is not cacheable.
 *
 * @author    Hardal
 * @copyright 2026 Hardal
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class HardalanalyticsAutheventModuleFrontController extends ModuleFrontController
{
    /** @var bool */
    public $ajax = true;

    /** @var bool */
    public $display_header = false;

    /** @var bool */
    public $display_footer = false;

    public function init()
    {
        parent::init();
        $this->ajax = true;
    }

    public function displayAjax()
    {
        $event = null;
        if (isset($this->module) && is_object($this->module) && method_exists($this->module, 'consumeAuthEvent')) {
            $event = $this->module->consumeAuthEvent();
        }

        $json = json_encode([
            'ok' => $event !== null,
            'event' => $event,
        ]);
        if ($json === false) {
            $json = '{"ok":false,"event":null}';
        }
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: private, no-store, no-cache, must-revalidate');
            header('Pragma: no-cache');
        }
        if (method_exists($this, 'ajaxRender')) {
            $this->ajaxRender($json);

            return;
        }
        echo $json;
    }
}
