<?php

declare(strict_types=1);

namespace PHPVerify\Analysis\Heap;

/**
 * The functions, classes and methods of PHP that call a callable they are given with values that may be objects.
 *
 * Those that pass only strings, numbers, array keys or objects PHP creates itself, as uksort() and
 * preg_replace_callback() do, cannot make a callable change an object of the analysed source and are left out.
 */
final class CallbackTable
{
    private const array FUNCTIONS = [
        'call_user_func' => 0, 'call_user_func_array' => 0, 'forward_static_call' => 0, 'forward_static_call_array' => 0,
        'register_shutdown_function' => 0, 'register_tick_function' => 0, 'set_exception_handler' => 0,
        'array_map' => 0, 'array_filter' => 1, 'array_reduce' => 1, 'usort' => 1, 'uasort' => 1, 'iterator_apply' => 1,
        'array_find' => 1, 'array_find_key' => 1, 'array_any' => 1, 'array_all' => 1,
        'array_udiff' => -1, 'array_udiff_assoc' => -1, 'array_uintersect' => -1, 'array_uintersect_assoc' => -1,
        'array_udiff_uassoc' => -2, 'array_uintersect_uassoc' => -2,
    ];

    /** Those of them that return what the callable returns, or an array with it. */
    private const array RETURNING = ['call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array', 'array_map', 'array_reduce'];

    private const array CLASSES = ['fiber' => 0, 'callbackfilteriterator' => 1, 'recursivecallbackfilteriterator' => 1];

    private const array METHODS = ['uasort' => 0];

    /**
     * Returns the position of the callable among the arguments of a function.
     *
     * @param string $name Function name in any case, with or without a leading backslash.
     * @return int|null Position, counted from the end where it is negative; null for a function that calls none.
     */
    public static function ofFunction(string $name): ?int
    {
        return self::FUNCTIONS[strtolower(ltrim($name, '\\'))] ?? null;
    }

    /**
     * Tells whether a function returns what the callable it is given returns.
     *
     * @param string $name Function name in any case, with or without a leading backslash.
     * @return bool False where PHP uses the result as a number or truth, or drops it.
     */
    public static function returnsResult(string $name): bool
    {
        return in_array(strtolower(ltrim($name, '\\')), self::RETURNING, true);
    }

    /** @return list<string> Lower-case names of the functions. */
    public static function functions(): array
    {
        return array_keys(self::FUNCTIONS);
    }

    /**
     * Returns the position of the callable among the constructor arguments of a class.
     *
     * @param string $name Fully qualified class name in any case, with or without a leading backslash.
     * @return int|null Position; null for a class whose objects call none.
     */
    public static function ofClass(string $name): ?int
    {
        return self::CLASSES[strtolower(ltrim($name, '\\'))] ?? null;
    }

    /**
     * Returns the position of the callable among the arguments of a method, whatever class declares it.
     *
     * @param string $name Method name in any case.
     * @return int|null Position; null for a method of which no class of PHP calls its argument.
     */
    public static function ofMethod(string $name): ?int
    {
        return self::METHODS[strtolower($name)] ?? null;
    }
}
