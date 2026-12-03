<?php
declare(strict_types=1);

namespace Spp\Compiler;

final class SymbolName
{
    public static function isIdentifier(string $name): bool
    {
        return preg_match('/\A[A-Za-z_][A-Za-z_0-9]*\z/D', $name) === 1;
    }

    public static function isQualified(string $name): bool
    {
        foreach (explode('\\', $name) as $part) {
            if (!self::isIdentifier($part)) {
                return false;
            }
        }
        return true;
    }

    public static function isLocal(string $name): bool
    {
        return self::isIdentifier($name) && !in_array($name, [
            'this', 'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV',
        ], true);
    }
}
