<?php

class CartRule
{
    public const FILTER_ACTION_ALL = 1;
    public static $fixtures = [];
    public $id;
    public $code;
    public $reduction_product;
    public $reduction_amount;
    public $reduction_percent;
    public $reduction_exclude_special;
    public $gift_product;
    public $gift_product_attribute;

    public function __construct($id)
    {
        if (isset(self::$fixtures[$id])) {
            $this->id = $id;
            foreach (self::$fixtures[$id] as $key => $value) {
                $this->{$key} = $value;
            }
        }
    }
}

class Cart
{
    public const ONLY_PRODUCTS = 1;
    public const BOTH_WITHOUT_SHIPPING = 4;
    public const ONLY_SHIPPING = 5;
    public const ONLY_WRAPPING = 6;
    public $id_currency;
    public $id_customer;
    public $discount = 0;
    public $wrapping = 0;
    public $shipping = 0;

    public function getOrderTotal($tax, $scope)
    {
        if ($scope === self::ONLY_SHIPPING) {
            return $this->shipping;
        }
        if ($scope === self::ONLY_WRAPPING) {
            return $this->wrapping;
        }

        return $scope === self::ONLY_PRODUCTS ? 20 : 20 - $this->discount;
    }

    public $id = 1;
    public $products = [];
    public $rules = [];
    public $id_address_delivery = 0;

    public function getProducts($refresh = false, $id_product = false, $id_country = null, $fullInfos = true)
    {
        return $this->products;
    }

    public $ruleCalls = [];

    public function getCartRules($filter = 1, $autoAdd = true)
    {
        $this->ruleCalls[] = [$filter, $autoAdd];
        return $this->rules;
    }
}
