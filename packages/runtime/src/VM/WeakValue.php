<?php

/*
 * This file deliberately has no strict_types declaration. Calls made from
 * this file use PHP's native weak scalar binding, so the engine performs the
 * conversion instead of SPP reimplementing PHP's coercion table.
 */

namespace Spp\Runtime\VM;

final class WeakValue
{
    public static function int(mixed $value): int
    {
        // PHP emits a deprecation for a lossy numeric-string conversion. The
        // value still follows PHP weak semantics, so keep the conversion quiet.
        return @self::asInt($value);
    }

    public static function string(mixed $value): string
    {
        return self::asString($value);
    }

    public static function bool(mixed $value): bool
    {
        return self::asBool($value);
    }

    private static function asInt(int $value): int
    {
        return $value;
    }

    private static function asString(string $value): string
    {
        return $value;
    }

    private static function asBool(bool $value): bool
    {
        return $value;
    }
}
