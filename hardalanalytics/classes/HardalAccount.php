<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

trait HardalAccount
{
    public function hookActionAuthentication($params)
    {
        $this->rememberAuthEvent('login');
    }

    public function hookActionCustomerAccountAdd($params)
    {
        if (empty($params['newCustomer']->is_guest)) {
            $this->rememberAuthEvent('sign_up');
        }
    }

    private function rememberAuthEvent($event)
    {
        $cookie = isset($this->context->cookie) ? $this->context->cookie : null;
        if (!is_object($cookie)) {
            return;
        }
        $key = self::AUTH_COOKIE . '_' . (int) $this->context->shop->id;
        $current = isset($cookie->{$key}) ? (string) $cookie->{$key} : '';
        if ($event === 'login' && $current === 'sign_up') {
            return;
        }
        $cookie->{$key} = $event;
        if (method_exists($cookie, 'write')) {
            $cookie->write();
        }
    }

    public function consumeAuthEvent()
    {
        $cookie = isset($this->context->cookie) ? $this->context->cookie : null;
        $key = self::AUTH_COOKIE . '_' . (int) $this->context->shop->id;
        if (!is_object($cookie) || empty($cookie->{$key})) {
            return null;
        }
        $event = (string) $cookie->{$key};
        $cookie->{$key} = '';
        if (method_exists($cookie, 'write')) {
            $cookie->write();
        }
        if ($event !== 'login' && $event !== 'sign_up') {
            return null;
        }

        return $event;
    }

    public function buildIdentity()
    {
        if (!$this->shouldOutput() || !$this->identifyEnabled()) {
            return null;
        }

        $customer = isset($this->context->customer) ? $this->context->customer : null;
        if (!is_object($customer) || !method_exists($customer, 'isLogged') || !$customer->isLogged()) {
            return null;
        }

        $userId = trim((string) (isset($customer->id) ? $customer->id : ''));
        if ($userId === '' || $userId === '0') {
            return null;
        }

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

        return $this->validator->normalizeSwitch(isset($settings['identify']) ? $settings['identify'] : null, true);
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

    public function hookActionWishlistAddProduct($params)
    {
        if (!$this->shouldOutput() || empty($params['customerId']) || empty($params['idProduct'])
            || (int) $params['customerId'] !== (int) ($this->context->customer->id ?? 0)) {
            return;
        }
        $key = $this->wishlistKey();
        $cookie = $this->context->cookie;
        $pairs = $this->parseProductPairs($cookie->{$key} ?? '');
        $pairs[] = [(int) $params['idProduct'], (int) ($params['idProductAttribute'] ?? 0)];
        $cookie->{$key} = implode(',', array_map(function ($pair) {
            return implode('-', $pair);
        }, array_slice($pairs, -10)));
        $cookie->write();
    }

    private function wishlistKey()
    {
        return 'hardal_wish_' . (int) $this->context->shop->id . '_' . (int) $this->context->customer->id;
    }

    public function consumeWishlist()
    {
        if (empty($this->context->customer->id) || !$this->context->customer->isLogged()) {
            return [];
        }
        $key = $this->wishlistKey();
        $cookie = $this->context->cookie;
        $pairs = $this->parseProductPairs($cookie->{$key} ?? '');
        if ($pairs) {
            unset($cookie->{$key});
            $cookie->write();
        }

        return $pairs;
    }
}
