<?php
declare(strict_types=1);

namespace Spp\Format;

final class VerificationWork
{
    private int $remaining = 1_000_000;

    public function charge(int $amount = 1): void
    {
        $this->remaining -= $amount;
        if ($this->remaining < 0) {
            throw new InvalidBytecode('Bytecode verification work limit exceeded.');
        }
    }
}

final class ValueProof
{
    public const NULL_ = -1;
    public const OBJECT = -2;
    public const CALLBACK = -3;

    /** @param ?list<ValueProof> $items */
    public function __construct(
        public int $type,
        public ?int $min = null,
        public ?int $max = null,
        public ?string $literal = null,
        public ?array $items = null,
        public ?int $depth = null,
        public ?int $owner = null,
        public int $shape = 0,
        public bool $receiver = false,
    ) {
    }

    public static function constant(null|bool|int|string $value): self
    {
        return match (true) {
            is_int($value) => new self(Type::INT, $value, $value),
            is_string($value) => new self(Type::STRING, literal: $value),
            is_bool($value) => new self(Type::BOOL),
            default => new self(self::NULL_),
        };
    }

    public function closed(): bool
    {
        return in_array($this->type, [self::NULL_, Type::BOOL, Type::INT, Type::STRING, Type::LIST], true);
    }

    /** @param list<ValueProof> $items */
    public static function list(array $items): self
    {
        $depth = 1;
        foreach ($items as $item) {
            if (!$item->closed() || ($item->type === Type::LIST && $item->depth === null)) {
                throw new InvalidBytecode('Cannot prove the list contains bounded closed values.');
            }
            $depth = max($depth, ($item->depth ?? 0) + 1);
        }
        if (count($items) > 256 || $depth > 8) {
            throw new InvalidBytecode('List exceeds its length or depth limit.');
        }
        return new self(Type::LIST, items: $items, depth: $depth);
    }

    public function arithmetic(int $opcode, self $right): self
    {
        if ($this->type !== Type::INT || $right->type !== Type::INT
            || $this->min === null || $this->max === null || $right->min === null || $right->max === null) {
            throw new InvalidBytecode('Integer arithmetic needs proven bounds.');
        }
        $values = [];
        foreach ([$this->min, $this->max] as $left) {
            foreach ([$right->min, $right->max] as $value) {
                $result = match ($opcode) {
                    Opcode::ADD => $left + $value,
                    Opcode::SUB => $left - $value,
                    Opcode::MUL => $left * $value,
                };
                if (!is_int($result)) {
                    throw new InvalidBytecode('Integer operation may overflow.');
                }
                $values[] = $result;
            }
        }
        return new self(Type::INT, min($values), max($values));
    }

    public function merge(self $other, VerificationWork $work): ?self
    {
        $work->charge();
        if ($this === $other) {
            return $this;
        }
        if ($this->type !== $other->type || $this->owner !== $other->owner || $this->shape !== $other->shape) {
            return null;
        }
        $items = null;
        if ($this->items !== null && $other->items !== null && count($this->items) === count($other->items)) {
            $items = [];
            foreach ($this->items as $index => $value) {
                $item = $value->merge($other->items[$index], $work);
                if ($item === null) {
                    $items = null;
                    break;
                }
                $items[] = $item;
            }
        }
        return new self(
            $this->type,
            $this->min === null || $other->min === null ? null : min($this->min, $other->min),
            $this->max === null || $other->max === null ? null : max($this->max, $other->max),
            $this->literal === $other->literal ? $this->literal : null,
            $items,
            $this->depth === null || $other->depth === null ? null : max($this->depth, $other->depth),
            $this->owner,
            $this->shape,
            $this->receiver && $other->receiver,
        );
    }
}

final class ProofState
{
    /** @param list<ValueProof> $stack @param array<int, ValueProof> $locals @param array<int, true> $initialized */
    public function __construct(public array $stack = [], public array $locals = [], public array $initialized = [])
    {
    }

    public function cost(): int
    {
        return count($this->stack) + count($this->locals) + count($this->initialized);
    }

    public function merge(self $other, VerificationWork $work): self
    {
        if (count($this->stack) !== count($other->stack)) {
            throw new InvalidBytecode('Stack heights disagree at a join.');
        }
        $work->charge($this->cost() + $other->cost());
        $stack = [];
        foreach ($this->stack as $index => $value) {
            $stack[] = $value->merge($other->stack[$index], $work)
                ?? throw new InvalidBytecode('Stack types disagree at a join.');
        }
        $locals = [];
        foreach (array_intersect_key($this->locals, $other->locals) as $index => $value) {
            $joined = $value->merge($other->locals[$index], $work);
            if ($joined !== null) {
                $locals[$index] = $joined;
            }
        }
        return new self($stack, $locals, array_intersect_key($this->initialized, $other->initialized));
    }
}
