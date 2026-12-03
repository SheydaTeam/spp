<?php
declare(strict_types=1);

namespace Spp\Runtime;

use InvalidArgumentException;

final class ExecutionLimits
{
    private const DEFAULTS = [
        'steps' => 100_000, 'frames' => 32, 'stack' => 256, 'stringBytes' => 16_384,
        'listLength' => 256, 'listDepth' => 8, 'allocations' => 4_096, 'valueBytes' => 2_097_152,
        'modules' => 16, 'instances' => 256, 'callbacks' => 256,
        'retainedInstructions' => 32_768, 'retainedStringBytes' => 4_194_304,
    ];

    /** @param array<string, int> $lowerCaps */
    public function __construct(private array $lowerCaps = [])
    {
        foreach ($lowerCaps as $name => $value) {
            if (!isset(self::DEFAULTS[$name]) || !is_int($value) || $value < 1 || $value > self::DEFAULTS[$name]) {
                throw new InvalidArgumentException('Execution caps may only lower a named positive profile limit.');
            }
        }
    }

    public function cap(string $name): int
    {
        return $this->lowerCaps[$name] ?? self::DEFAULTS[$name];
    }
}

final class ExecutionBudget
{
    private int $work = 0;
    private int $instructions = 0;
    private int $frames = 0;
    private int $allocations = 0;
    private int $bytes = 0;
    private bool $exhausted = false;

    public function __construct(public ExecutionLimits $limits)
    {
    }

    public function check(): void
    {
        if ($this->exhausted) {
            throw new RuntimeError(RuntimeError::LIMIT);
        }
    }

    public function exhaust(): void
    {
        $this->poison();
        $this->check();
    }

    public function poison(): void
    {
        $this->exhausted = true;
    }

    public function charge(int $units = 1): void
    {
        $this->check();
        if ($units > $this->limits->cap('steps') - $this->work) {
            $this->exhaust();
        }
        $this->work += $units;
    }

    public function instruction(): void
    {
        $this->charge();
        ++$this->instructions;
    }

    public function instructions(): int { return $this->instructions; }

    public function enter(): void
    {
        $this->check();
        if ($this->frames >= $this->limits->cap('frames')) {
            $this->exhaust();
        }
        ++$this->frames;
    }

    public function leave(): void { --$this->frames; }

    public function allocate(int $bytes = 0, int $objects = 0): void
    {
        $this->check();
        if ($objects > $this->limits->cap('allocations') - $this->allocations
            || $bytes > $this->limits->cap('valueBytes') - $this->bytes) {
            $this->exhaust();
        }
        $this->allocations += $objects;
        $this->bytes += $bytes;
    }
}
