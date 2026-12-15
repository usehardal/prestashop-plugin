<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

trait HardalConfiguration
{
    public function getContent()
    {
        if (Shop::isFeatureActive() && Shop::getContext() !== Shop::CONTEXT_SHOP) {
            return $this->displayError($this->l('Select one shop to configure Hardal Analytics.'));
        }
        $html = '';
        $submitted = null;

        if (Tools::isSubmit('submitHardalanalytics') && ($_SERVER['REQUEST_METHOD'] ?? 'POST') === 'POST') {
            $result = $this->validator->validate([
                'tracking_domain' => (string) Tools::getValue(self::KEY_DOMAIN, ''),
                'tenant_id' => (string) Tools::getValue(self::KEY_TENANT, ''),
                'source_id' => (string) Tools::getValue(self::KEY_SOURCE, ''),
                'auto_track' => Tools::getValue(self::KEY_AUTO),
                'spa' => Tools::getValue(self::KEY_SPA),
            ]);

            if ($result['valid']) {
                $result['settings']['identify'] = $this->validator->submittedSwitch(Tools::getValue(self::KEY_IDENTIFY));
                $html .= $this->persistSettings($result['settings'])
                    ? $this->displayConfirmation($this->l('Settings saved.'))
                    : $this->displayError($this->l('Settings could not be saved.'));
            } else {
                $submitted = [];
                foreach ([self::KEY_DOMAIN, self::KEY_TENANT, self::KEY_SOURCE] as $key) {
                    $submitted[$key] = (string) Tools::getValue($key, '');
                }
                foreach ([self::KEY_AUTO, self::KEY_SPA, self::KEY_IDENTIFY] as $key) {
                    $submitted[$key] = (int) $this->validator->submittedSwitch(Tools::getValue($key));
                }
                foreach ($result['errors'] as $code) {
                    $html .= $this->displayError($this->translateError($code));
                }
            }
        }

        return $html . $this->renderForm($submitted)
            . '<p>' . $this->l('PrestaShop GDPR consent hook for your theme')
            . ' <code>{hook h="displayGDPRConsent" id_module=' . (int) $this->id . '}</code></p>';
    }

    private function readSettings()
    {
        return [
            'tracking_domain' => (string) $this->shopSetting(self::KEY_DOMAIN),
            'tenant_id' => (string) $this->shopSetting(self::KEY_TENANT),
            'source_id' => (string) $this->shopSetting(self::KEY_SOURCE),
            'auto_track' => $this->storedSwitch(self::KEY_AUTO),
            'spa' => $this->storedSwitch(self::KEY_SPA),
            'identify' => $this->storedSwitch(self::KEY_IDENTIFY),
        ];
    }

    private function storedSwitch($key)
    {
        $value = $this->shopSetting($key);

        return $value === false ? null : $value;
    }

    private function persistSettings(array $settings)
    {
        $values = [
            self::KEY_DOMAIN => $settings['tracking_domain'],
            self::KEY_TENANT => $settings['tenant_id'],
            self::KEY_SOURCE => $settings['source_id'],
            self::KEY_AUTO => (int) $settings['auto_track'],
            self::KEY_SPA => (int) $settings['spa'],
            self::KEY_IDENTIFY => (int) $settings['identify'],
        ];
        $db = Db::getInstance();
        try {
            if (!$db->execute('START TRANSACTION')) {
                return false;
            }
            foreach ($values as $key => $value) {
                if (!Configuration::updateValue($key, $value)) {
                    throw new RuntimeException();
                }
            }
            if ($db->execute('COMMIT')) {
                return true;
            }
        } catch (Throwable $error) {
            // The form reports the failure without leaking database errors.
        }
        $db->execute('ROLLBACK');
        Configuration::loadConfiguration();

        return false;
    }

    private function translateError($code)
    {
        switch ($code) {
            case 'domain_required':
                return $this->l('HTTPS tracking origin is required.');
            case 'domain_invalid':
                return $this->l('HTTPS tracking origin must be an HTTPS URL with no path, query, or fragment. Example: https://analytics.example.com');
            case 'tenant_required':
                return $this->l('Tenant ID is required.');
            case 'tenant_invalid':
                return $this->l('Tenant ID is invalid. Enter the UUID from Hardal Setup.');
            case 'source_required':
                return $this->l('Source ID is required.');
            case 'source_invalid':
                return $this->l('Source ID is invalid. Enter the UUID from Hardal Setup.');
            default:
                return $this->l('Settings could not be saved.');
        }
    }

    private function renderForm($submitted)
    {
        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = isset($this->table) ? $this->table : $this->name;
        $helper->module = $this;
        $helper->default_form_language = isset($this->context->language->id) ? (int) $this->context->language->id : 1;
        $allow = Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $helper->allow_employee_form_lang = $allow ? (int) $allow : 0;
        $helper->identifier = isset($this->identifier) ? $this->identifier : 'id_module';
        $helper->submit_action = 'submitHardalanalytics';
        $helper->currentIndex = $this->adminConfigureUrl();
        $helper->token = Tools::getAdminTokenLite('AdminModules');
        $languages = [];
        if (isset($this->context->controller) && is_object($this->context->controller) && method_exists($this->context->controller, 'getLanguages')) {
            $languages = $this->context->controller->getLanguages();
        }
        $helper->tpl_vars = [
            'fields_value' => $submitted ?? $this->formValues(),
            'languages' => $languages,
            'id_language' => $helper->default_form_language,
        ];

        $fields = $this->formFields();
        if ($this->validator->ready($this->readSettings())['ok']) {
            unset($fields['form']['description']);
        }

        return $helper->generateForm([$fields]);
    }

    private function adminConfigureUrl()
    {
        $link = isset($this->context->link) ? $this->context->link : null;
        $base = (is_object($link) && method_exists($link, 'getAdminLink'))
            ? (string) $link->getAdminLink('AdminModules', false)
            : 'index.php?controller=AdminModules';

        return $base
            . '&configure=' . $this->name
            . '&tab_module=' . $this->tab
            . '&module_name=' . $this->name;
    }

    private function formValues()
    {
        $settings = $this->readSettings();
        $ready = $this->validator->ready($settings);

        return [
            self::KEY_DOMAIN => (string) $settings['tracking_domain'],
            self::KEY_TENANT => (string) $settings['tenant_id'],
            self::KEY_SOURCE => (string) $settings['source_id'],
            self::KEY_AUTO => $ready['ok']
                ? ($ready['settings']['auto_track'] ? 1 : 0)
                : ($this->validator->normalizeSwitch($settings['auto_track'], true) ? 1 : 0),
            self::KEY_SPA => $ready['ok']
                ? ($ready['settings']['spa'] ? 1 : 0)
                : ($this->validator->normalizeSwitch($settings['spa'], true) ? 1 : 0),
            self::KEY_IDENTIFY => $this->identifyEnabled($settings) ? 1 : 0,
        ];
    }

    private function formFields()
    {
        return [
            'form' => [
                'legend' => [
                    'title' => $this->l('Hardal settings'),
                    'icon' => 'icon-bar-chart',
                ],
                'description' => $this->l('Nothing is added to the storefront until the HTTPS tracking origin, tenant ID, and source ID are all valid. Copy them from Hardal → Setup.'),
                'input' => [
                    [
                        'type' => 'text',
                        'label' => $this->l('HTTPS tracking origin'),
                        'name' => self::KEY_DOMAIN,
                        'required' => true,
                        'desc' => $this->l('Copy the HTTPS origin from Hardal Setup without a path (for example, https://analytics.example.com). Remove existing Hardal snippets from your theme and tag manager to avoid duplicate events.'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Tenant ID'),
                        'name' => self::KEY_TENANT,
                        'required' => true,
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->l('Source ID'),
                        'name' => self::KEY_SOURCE,
                        'required' => true,
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Auto-track'),
                        'name' => self::KEY_AUTO,
                        'is_bool' => true,
                        'desc' => $this->l('When on, the tracker collects page views, scroll, and outbound clicks. Default: on.'),
                        'values' => [
                            ['id' => 'auto_on', 'value' => 1, 'label' => $this->l('Yes')],
                            ['id' => 'auto_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('SPA tracking'),
                        'name' => self::KEY_SPA,
                        'is_bool' => true,
                        'desc' => $this->l('When on, the tracker follows History API and hash route changes. Default: on.'),
                        'values' => [
                            ['id' => 'spa_on', 'value' => 1, 'label' => $this->l('Yes')],
                            ['id' => 'spa_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ],
                    [
                        'type' => 'switch',
                        'label' => $this->l('Identify logged-in customers'),
                        'name' => self::KEY_IDENTIFY,
                        'is_bool' => true,
                        'desc' => $this->l('When on, hrd.identify() runs only after the visitor grants consent. Default: off. Customer details are included in private page HTML only at login or registration.'),
                        'values' => [
                            ['id' => 'identify_on', 'value' => 1, 'label' => $this->l('Yes')],
                            ['id' => 'identify_off', 'value' => 0, 'label' => $this->l('No')],
                        ],
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                    'name' => 'submitHardalanalytics',
                ],
            ],
        ];
    }

    private function shopSetting($key)
    {
        if ($this->isBackOffice()) {
            return Configuration::get($key);
        }

        return Configuration::get($key, null, $this->context->shop->id_shop_group ?? null, $this->context->shop->id ?? null);
    }
}
