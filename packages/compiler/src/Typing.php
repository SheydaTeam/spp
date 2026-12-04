<?php
declare(strict_types=1);

namespace Spp\Compiler;

use Spp\Compiler\IR\ValueType;

final class Typing
{
    /** PHP weak-mode scalar conversions for the supported closed value types. */
    public static function coercible(ValueType $from, ValueType $to): bool
    {
        if ($from === $to) {
            return true;
        }
        return match ($to) {
            ValueType::Bool => $from === ValueType::Int || $from === ValueType::String,
            ValueType::Int => $from === ValueType::Bool || $from === ValueType::String,
            ValueType::String => $from === ValueType::Int || $from === ValueType::Bool,
            default => false,
        };
    }
}
