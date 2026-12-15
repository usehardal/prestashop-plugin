<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

trait HardalAccount
{
    public function hookActionAuthentication($params)
    {
        $cookie = $this->context->cookie;
        if (($cookie->hardal_account_event ?? '') === 'sign_up'
            && time() - (int) $cookie->hardal_account_time <= self::ACCOUNT_EVENT_TTL) {
            return;
        }
        $cookie->hardal_account_event = 'login';
        $cookie->hardal_account_time = time();
        $cookie->write();
    }

    public function hookActionCustomerAccountAdd($params)
    {
        if (!isset($params['newCustomer']) || !empty($params['newCustomer']->is_guest)) {
            return;
        }
        $cookie = $this->context->cookie;
        $cookie->hardal_account_event = 'sign_up';
        $cookie->hardal_account_time = time();
        $cookie->write();
    }

    public function consumeAccountEvent()
    {
        $cookie = $this->context->cookie;
        $event = $cookie->hardal_account_event ?? '';
        if (!$event) {
            return null;
        }
        $age = time() - (int) ($cookie->hardal_account_time ?? 0);
        unset($cookie->hardal_account_event, $cookie->hardal_account_time);
        $cookie->write();

        return $age <= self::ACCOUNT_EVENT_TTL && in_array($event, ['login', 'sign_up'], true) ? $event : null;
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
