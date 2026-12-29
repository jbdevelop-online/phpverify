<?php

$GLOBALS['tax'] = 21;

/* Untyped helpers of the application. */
function h($s) { return htmlspecialchars($s, ENT_QUOTES); }

function current_tax()
{
    global $tax;
    static $cached = null;
    return $cached = $cached === null ? $tax : $cached;
}

if (!function_exists('array_pluck')) {
    function array_pluck(&$rows, $key)
    {
        $out = array();
        while (list(, $row) = array(0, array_shift($rows)) and $row) {
            $out[] = @$row[$key];
        }
        return $out;
    }
}

#[\PHPVerify\Requires('$cents >= 0 && $cents <= 1000000000')]
#[\PHPVerify\Requires('$percent >= 0 && $percent <= 100')]
#[\PHPVerify\Ensures('$result >= 0 && $result <= $cents')]
function discount_amount(int $cents, int $percent): int
{
    return intdiv($cents * $percent, 100);
}

#[\PHPVerify\Requires('$cents >= 0 && $cents <= 1000000000')]
#[\PHPVerify\Requires('$percent >= 0 && $percent <= 100')]
#[\PHPVerify\Ensures('$result >= 0 && $result <= $cents')]
function discount_amount_wrong(int $cents, int $percent): int
{
    return intdiv($cents * $percent, 10);
}

#[\PHPVerify\Ensures('$result >= 0')]
function untyped_length($value)
{
    return strlen($value);
}

#[\PHPVerify\Ensures('$result === "" || $result === $name')]
function display_name(?string $name): string
{
    if ($name === null) {
        return '';
    }

    return $name;
}
