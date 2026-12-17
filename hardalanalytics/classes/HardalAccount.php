<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

trait HardalAccount
{
    private $pendingAccount;

    public function hookActionAuthentication($params)
    {
        $this->rememberAccount(false);
    }

    public function hookActionCustomerAccountAdd($params)
    {
        if (isset($params['newCustomer']) && empty($params['newCustomer']->is_guest)
            && (int) $params['newCustomer']->id === (int) $this->context->customer->id) {
            $this->rememberAccount(true);
        }
    }

    private function accountScope()
    {
        $session = (int) ($this->context->cookie->session_id ?? 0);
        $customer = $this->context->customer;
        if (!$session || empty($customer->id) || !empty($customer->is_guest)) {
            return [];
        }

        return [
            'id_shop' => (int) $this->context->shop->id,
            'id_customer' => (int) $customer->id,
            'id_session' => $session,
        ];
    }

    private function rememberAccount($registration)
    {
        try {
            // PS9 can cache the old CustomerSession in Cookie::getSession() across
            // updateCustomer(). Validate isLogged() on the rendering request.
            if (!$this->shouldOutput() || empty($this->context->customer->logged)
                || !($scope = $this->accountScope())) {
                return;
            }
            $previous = $this->pendingAccount ?? $_SESSION['hardalanalytics_account'][$scope['id_shop']] ?? null;
            if (!$registration && $previous && $previous['scope'] === $scope
                && $previous['registration'] && $previous['expires'] >= time()) {
                return;
            }
            $this->pendingAccount = [
                'scope' => $scope,
                'registration' => $registration,
                'expires' => time() + self::ACCOUNT_EVENT_TTL,
            ];
            // PrestaShop can open its notification session only after this hook, during redirect or display.
            if (session_status() === PHP_SESSION_ACTIVE) {
                $this->saveAccountEvent();
            } else {
                register_shutdown_function(function () {
                    $this->saveAccountEvent();
                });
            }
        } catch (Throwable $error) {
            // Analytics must never interrupt authentication.
        }
    }

    private function saveAccountEvent()
    {
        if ($this->pendingAccount && session_status() === PHP_SESSION_ACTIVE) {
            $shop = $this->pendingAccount['scope']['id_shop'];
            $_SESSION['hardalanalytics_account'][$shop] = $this->pendingAccount;
            $this->pendingAccount = null;
        }
    }

    private function consumeAccountEvent()
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }
        $this->saveAccountEvent();
        $scope = $this->accountScope();
        if (!$scope) {
            return null;
        }
        $shop = $scope['id_shop'];
        $row = $_SESSION['hardalanalytics_account'][$shop] ?? null;
        if (!$row || $row['scope'] !== $scope || !$this->signedIn()) {
            return null;
        }
        unset($_SESSION['hardalanalytics_account'][$shop]);
        if ($row['expires'] < time()) {
            return null;
        }

        return $row['registration'] ? 'sign_up' : 'login';
    }

    // Writes the psgdpr_log row that psgdpr itself would write for the session's visitor.
    public function recordGrant()
    {
        $module = (int) $this->id;
        $customer = $this->signedIn() ? (int) $this->context->customer->id : 0;
        $guest = $customer ? 0 : (int) ($this->context->cookie->id_guest ?? 0);
        if (!$module || (!$customer && !$guest) || Shop::isFeatureActive() || !Module::isEnabled('psgdpr')) {
            return false;
        }
        try {
            // Loading psgdpr autoloads GDPRLog. From 1.4.5 psgdpr logs the theme's request
            // itself (PrestaShop/psgdpr#256), so only older versions need this row.
            $psgdpr = Module::getInstanceByName('psgdpr');
            if (!$psgdpr || version_compare((string) $psgdpr->version, '1.4.5', '>=') || !class_exists('GDPRLog')) {
                return false;
            }
            // The row is logged after any recorded withdrawal, so savedGrant() counts it.
            // The cookie stays untouched: this beacon races the form's own response.
            return (bool) GDPRLog::addLog($customer, 'consent', $module, $guest);
        } catch (Throwable $error) {
            return false;
        }
    }

    private function savedGrant()
    {
        $module = (int) $this->id;
        $customer = $this->signedIn() ? (int) $this->context->customer->id : 0;
        $guest = $customer ? 0 : (int) ($this->context->cookie->id_guest ?? 0);
        // psgdpr_log has no shop column. Never infer consent from an IP or another shop.
        if (!$module || (!$customer && !$guest) || Shop::isFeatureActive() || !Module::isEnabled('psgdpr')) {
            return false;
        }
        // A withdrawal recorded by the withdraw controller wins over every earlier grant.
        $denied = (string) ($this->context->cookie->hardalanalytics_denied ?? '');
        $after = preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $denied)
            ? ' AND date_add > \'' . $denied . '\'' : '';
        try {
            // LoggerService::REQUEST_TYPE_CONSENT_COLLECTING
            return (bool) Db::getInstance()->getValue('SELECT 1 FROM `' . _DB_PREFIX_ . 'psgdpr_log`
                WHERE request_type = 1 AND id_module = ' . $module . ' AND id_customer = ' . $customer
                . ' AND id_guest = ' . $guest . $after
                . ' AND EXISTS (SELECT 1 FROM `' . _DB_PREFIX_ . 'psgdpr_consent`
                    WHERE id_module = ' . $module . ' AND active = 1)', false);
        } catch (Throwable $error) {
            return false;
        }
    }

    public function buildIdentity()
    {
        if (!$this->shouldOutput() || !$this->identifyEnabled() || !$this->signedIn()) {
            return null;
        }

        $customer = $this->context->customer;

        $userId = (string) $customer->id;

        $traits = [];
        $this->putTrait($traits, 'email', isset($customer->email) ? $customer->email : '');
        $this->putTrait($traits, 'firstName', isset($customer->firstname) ? $customer->firstname : '');
        $this->putTrait($traits, 'lastName', isset($customer->lastname) ? $customer->lastname : '');

        $address = $this->customerAddress($customer);
        if (is_object($address)) {
            $phone = '';
            if (!empty($address->phone)) {
                $phone = $address->phone;
            } elseif (!empty($address->phone_mobile)) {
                $phone = $address->phone_mobile;
            }
            $this->putTrait($traits, 'phone', $phone);
            $this->putTrait($traits, 'city', isset($address->city) ? $address->city : '');
            $this->putTrait($traits, 'zip', isset($address->postcode) ? $address->postcode : '');
            $this->putTrait($traits, 'state', $this->stateName($address));
            $this->putTrait($traits, 'country', $this->countryName($address));
        }

        return [
            'userId' => $userId,
            'traits' => $traits,
        ];
    }

    private function identifyEnabled(?array $settings = null)
    {
        if ($settings === null) {
            $settings = $this->readSettings();
        }

        return $this->validator->normalizeSwitch(isset($settings['identify']) ? $settings['identify'] : null, false);
    }

    private function putTrait(array &$traits, $key, $value)
    {
        $value = trim((string) $value);
        if ($value !== '') {
            $traits[$key] = $value;
        }
    }

    private function customerAddress($customer)
    {
        $idAddress = 0;
        $cart = isset($this->context->cart) ? $this->context->cart : null;
        if (is_object($cart) && !empty($cart->id_address_delivery)) {
            $idAddress = (int) $cart->id_address_delivery;
        } elseif (!empty($customer->id) && class_exists('Address') && method_exists('Address', 'getFirstCustomerAddressId')) {
            $idAddress = (int) Address::getFirstCustomerAddressId((int) $customer->id);
        }
        if ($idAddress < 1 || !class_exists('Address')) {
            return null;
        }
        $address = new Address($idAddress);

        return $this->isLoaded($address) && empty($address->deleted)
            && (int) ($address->id_customer ?? 0) === (int) $customer->id ? $address : null;
    }

    private function stateName($address)
    {
        if (empty($address->id_state) || !class_exists('State')) {
            return '';
        }
        $state = new State((int) $address->id_state);

        return $this->localizedName(isset($state->name) ? $state->name : '');
    }

    private function countryName($address)
    {
        if (empty($address->id_country) || !class_exists('Country')) {
            return '';
        }
        $langId = isset($this->context->language->id) ? (int) $this->context->language->id : null;
        $country = new Country((int) $address->id_country, $langId);

        return strtoupper((string) ($country->iso_code ?? ''));
    }
}
