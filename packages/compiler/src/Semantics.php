<?php
declare(strict_types=1);

namespace Spp\Compiler;

use Spp\Compiler\IR\CallbackShape;
use Spp\Compiler\IR\Operator;
use Spp\Compiler\IR\ValueType;

final readonly class Value
{
    /** @param ?list<Value> $items */
    public function __construct(
        public ValueType $type,
        public ?int $min = null,
        public ?int $max = null,
        public ?array $items = null,
        public ?string $class = null,
        public ?CallbackShape $shape = null,
        public ?int $depth = null,
    ) {
    }

    public static function integer(int $value): self
    {
        return new self(ValueType::Int, $value, $value);
    }

    public function binary(Operator $operator, self $right): ?self
    {
        if ($operator === Operator::Identical) {
            return $this->type->isClosed() && $right->type->isClosed() ? new self(ValueType::Bool) : null;
        }
        if ($operator === Operator::Concat) {
            return $this->type === ValueType::String && $right->type === ValueType::String
                ? new self(ValueType::String) : null;
        }
        if ($this->min === null || $this->max === null || $right->min === null || $right->max === null) {
            return null;
        }
        $values = [];
        foreach ([$this->min, $this->max] as $a) {
            foreach ([$right->min, $right->max] as $b) {
                $value = match ($operator) {
                    Operator::Add => $a + $b,
                    Operator::Subtract => $a - $b,
                    Operator::Multiply => $a * $b,
                };
                if (!is_int($value)) {
                    return null;
                }
                $values[] = $value;
            }
        }
        return new self(ValueType::Int, min($values), max($values));
    }

    /** @param list<Value> $items */
    public static function closedList(array $items): ?self
    {
        if (count($items) > 256) {
            return null;
        }
        $depth = 1;
        foreach ($items as $value) {
            if (!$value->type->isClosed()) {
                return null;
            }
            if ($value->type === ValueType::List) {
                if ($value->depth === null || $value->depth >= 8) {
                    return null;
                }
                $depth = max($depth, $value->depth + 1);
            }
        }
        return new self(ValueType::List, items: $items, depth: $depth);
    }

    public function join(self $other, int &$remaining): ?self
    {
        if ($this === $other) {
            return $this;
        }
        if ($remaining-- <= 0) {
            return null;
        }
        if ($this->type !== $other->type || $this->class !== $other->class || $this->shape !== $other->shape) {
            return null;
        }
        $items = null;
        if ($this->items !== null && $other->items !== null && count($this->items) === count($other->items)) {
            $items = [];
            foreach ($this->items as $index => $item) {
                $joined = $item->join($other->items[$index], $remaining);
                if ($joined === null) {
                    $items = null;
                    break;
                }
                $items[] = $joined;
            }
        }
        return new self(
            $this->type,
            $this->min === null || $other->min === null ? null : min($this->min, $other->min),
            $this->max === null || $other->max === null ? null : max($this->max, $other->max),
            $items,
            $this->class,
            $this->shape,
            $this->depth === null || $other->depth === null ? null : max($this->depth, $other->depth),
        );
    }
}

final class Scope
{
    /** @param array<array-key, Value> $locals @param array<string, Value> $properties */
    public function __construct(public array $locals = [], public array $properties = [])
    {
    }

    public function join(self $other): self
    {
        $remaining = 4096;
        return new self(
            $this->joinBindings($this->locals, $other->locals, $remaining),
            $this->joinBindings($this->properties, $other->properties, $remaining),
        );
    }

    /** @param array<array-key, Value> $left @param array<array-key, Value> $right @return array<array-key, Value> */
    private function joinBindings(array $left, array $right, int &$remaining): array
    {
        $result = [];
        foreach (array_intersect_key($left, $right) as $name => $value) {
            $joined = $value->join($right[$name], $remaining);
            if ($joined !== null) {
                $result[$name] = $joined;
            }
        }
        return $result;
    }
}
