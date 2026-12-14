<?php

class CartRule
{
    public const FILTER_ACTION_ALL = 1;
    public static $fixtures = [];
    public $id;
    public $code;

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
    public const BOTH = 3;
    public const BOTH_WITHOUT_SHIPPING = 4;
    public const ONLY_SHIPPING = 5;
    public const ONLY_WRAPPING = 6;
    public $id_currency;
    public $id_customer;
    public $discount = 0;
    public $wrapping = 0;
    public $shipping = 0;

    public $totalCalls = [];

    public function getOrderTotal($tax, $scope)
    {
        $this->totalCalls[] = [$tax, $scope];
        $products = 0;
        foreach ($this->products as $line) {
            if (empty($line['is_gift'])) {
                $products += $line['total'] ?? ($line['price_with_reduction_without_tax'] ?? $line['price']) * $line['cart_quantity'];
            }
        }
        $totals = [
            self::ONLY_PRODUCTS => $products,
            self::ONLY_SHIPPING => $this->shipping,
            self::ONLY_WRAPPING => $this->wrapping,
            self::BOTH_WITHOUT_SHIPPING => $products - $this->discount,
            self::BOTH => $products - $this->discount + $this->shipping + $this->wrapping,
        ];
        if (!isset($totals[$scope])) {
            throw new RuntimeException('Unexpected total scope');
        }

        return $totals[$scope] * ($tax ? 1.2 : 1);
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
