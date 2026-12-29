<?php

class Order_Entity
{
    var $id;
    public static $loaded = array();

    function Order_Entity($id = 0) { $this->id = $id; }
    function __get($name) { return isset($this->$name) ? $this->$name : null; }
    function save() { self::$loaded[$this->id] =& $this; return true; }
}

class Order_Line extends Order_Entity
{
    const MAX = 99;

    var $quantity = 1;

    #[\PHPVerify\Ensures('$result >= 0 && $result <= 99')]
    static function clamp(int $quantity): int
    {
        return max(0, min($quantity, self::MAX));
    }

    #[\PHPVerify\Ensures('$result >= 0')]
    function total() { return $this->quantity * $this->price; }
}

final class stock_level
{
    #[\PHPVerify\Ensures('$result === ($wanted > $held ? $wanted - $held : 0)')]
    #[\PHPVerify\Requires('$held >= 0 && $wanted >= 0')]
    public static function missing(int $held, int $wanted): int
    {
        return $wanted > $held ? $wanted - $held : 0;
    }
}
