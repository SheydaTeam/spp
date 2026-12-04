<?php
declare(strict_types=1);

namespace Spp\Runtime\VM;

use Spp\Format\Type;
use Spp\Runtime\ExecutionBudget;
use Spp\Runtime\RuntimeError;

final class Value
{
    /** @return mixed The value after weak-mode coercion, or the unchanged strict value. */
    public static function coerce(int $type, mixed $value, bool $weak, ExecutionBudget $budget): mixed
    {
        if ($weak && $type !== Type::LIST && $type !== Type::VOID) {
            try {
                $value = match ($type) {
                    Type::BOOL => WeakValue::bool($value),
                    Type::INT => WeakValue::int($value),
                    Type::STRING => WeakValue::string($value),
                    default => $value,
                };
            } catch (\TypeError) {
                throw new RuntimeError(RuntimeError::TYPE);
            }
        }
        self::type($type, $value, $budget);
        return $value;
    }

    public static function type(int $type, mixed $value, ExecutionBudget $budget): void
    {
        $valid = match ($type) {
            Type::VOID => $value === null,
            Type::BOOL => is_bool($value),
            Type::INT => is_int($value),
            Type::STRING => is_string($value),
            Type::LIST => is_array($value),
            default => false,
        };
        if (!$valid) {
            throw new RuntimeError(RuntimeError::TYPE);
        }
        self::closed($value, $budget);
    }

    public static function closed(mixed $value, ExecutionBudget $budget, int $depth = 1): void
    {
        if (is_string($value)) {
            if (strlen($value) > $budget->limits->cap('stringBytes')) {
                $budget->exhaust();
            }
            return;
        }
        if ($value === null || is_bool($value) || is_int($value)) {
            return;
        }
        if (!is_array($value)) {
            throw new RuntimeError(RuntimeError::TYPE);
        }
        if (count($value) > $budget->limits->cap('listLength') || $depth > $budget->limits->cap('listDepth')) {
            $budget->exhaust();
        }
        $expected = 0;
        foreach ($value as $key => $item) {
            $budget->charge();
            if ($key !== $expected++) {
                throw new RuntimeError(RuntimeError::TYPE);
            }
            self::closed($item, $budget, $depth + 1);
        }
    }

    public static function identical(mixed $left, mixed $right, ExecutionBudget $budget): bool
    {
        $budget->charge();
        if (!is_array($left) || !is_array($right)) {
            return $left === $right;
        }
        if (count($left) !== count($right)) {
            return false;
        }
        foreach ($left as $index => $value) {
            if (!self::identical($value, $right[$index], $budget)) {
                return false;
            }
        }
        return true;
    }
}
