<?php
declare(strict_types=1);

namespace Spp\Fixture\PhaseFour;

function semantics(bool $flag): bool
{
    $result = \Spp\Fixture\PhaseOne\values($flag);
    if ($flag) {
        $label = 'yes';
    } else {
        $label = 'no';
    }
    return $result === [
        $label, ["\x00\xff", true], true, 22, "prefix:\x00\xff", true, null, false, -9223372036854775807 - 1,
        !$flag, true, false,
    ];
}

function concat(string $left, string $right): string
{
    return $left . $right;
}

function callWeak(int $value): int
{
    return \Spp\Fixture\Weak\toInt($value);
}

function first(string $value): string
{
    return second($value);
}

function second(string $value): string
{
    return third($value);
}

function third(string $value): string
{
    return $value;
}

function createLabel(string $prefix, string $suffix): string
{
    $printer = new LocalLabel($prefix);
    return $printer->printLabel($suffix);
}

final class LocalLabel
{
    private string $prefix;

    public function __construct(string $prefix)
    {
        $this->prefix = $prefix;
    }

    public function printLabel(string $suffix): string
    {
        return $this->prefix . $suffix;
    }

    public function replace(string $prefix): void
    {
        $this->prefix = $prefix;
    }
}
