<?php
/**
 * Hardal Analytics for PrestaShop 8 and 9.
 *
 * Returns identify traits for the logged-in customer only. The response is
 * never cacheable. Guests get ok:false and no traits.
 *
 * @author    Hardal
 * @copyright 2026 Hardal
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class HardalanalyticsIdentityModuleFrontController extends ModuleFrontController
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
        $identity = null;
        if (isset($this->module) && is_object($this->module) && method_exists($this->module, 'buildIdentity')) {
            $identity = $this->module->buildIdentity();
        }

        $body = ['ok' => is_array($identity)];
        if (is_array($identity)) {
            $body['userId'] = $identity['userId'];
            $body['traits'] = $identity['traits'];
        }

        $this->emit($body);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function emit(array $body)
    {
        $json = json_encode($body);
        if ($json === false) {
            $json = '{"ok":false}';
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
