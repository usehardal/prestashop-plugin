<?php
/**
 * Hardal Analytics for PrestaShop 8 and 9.
 *
 * Returns a tax-excluded add_to_cart payload for the product that was just added.
 * The storefront script calls this after PrestaShop emits updateCart.
 *
 * @author    Hardal
 * @copyright 2026 Hardal
 * @license   https://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class HardalanalyticsSnapshotModuleFrontController extends ModuleFrontController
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
        $scope = (string) Tools::getValue('scope');
        $payload = null;
        $module = (isset($this->module) && is_object($this->module)) ? $this->module : null;

        if ($module && $scope === 'cart' && method_exists($module, 'buildCartSnapshot')) {
            $payload = $module->buildCartSnapshot();
        } elseif ($module && $scope === 'list' && method_exists($module, 'buildListedProducts')) {
            $payload = $module->buildListedProducts(
                (string) Tools::getValue('item_list_id'),
                (string) Tools::getValue('item_list_name'),
                (string) Tools::getValue('products'),
                $productKeys
            );
        } elseif ($module && method_exists($module, 'buildAddToCartPayload')) {
            $quantity = (int) Tools::getValue('quantity');
            if ($quantity < 1) {
                $quantity = 1;
            }
            if ($quantity > 999) {
                $quantity = 999;
            }
            $payload = $module->buildAddToCartPayload(
                (int) Tools::getValue('id_product'),
                (int) Tools::getValue('id_product_attribute'),
                $quantity
            );
        }

        $response = [
            'ok' => is_array($payload),
            'payload' => $payload,
        ];
        if (isset($productKeys)) {
            $response['productKeys'] = $productKeys;
        }
        $json = json_encode($response);
        if ($json === false) {
            $json = '{"ok":false,"payload":null}';
        }

        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
        }

        if (method_exists($this, 'ajaxRender')) {
            $this->ajaxRender($json);

            return;
        }

        echo $json;
    }
}
