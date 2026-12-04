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

function shortCircuit(bool $first, bool $second, bool $third): string
{
    $probe = new BooleanTrace();
    $value = ($probe->mark('A', $first) && $probe->mark('B', $second)) || $probe->mark('C', $third);
    if (($probe->mark('D', $first) or $probe->mark('E', $second)) and $probe->mark('F', $third)) {
        $condition = true;
    } else {
        $condition = false;
    }
    $trace = $probe->value();
    $results = [$value, $condition, $first && $second];
    if ($results[0]) {
        $trace = $trace . '1';
    }
    if ($results[1]) {
        $trace = $trace . '2';
    }
    if ($results[2]) {
        $trace = $trace . '3';
    }
    return $trace;
}

function ternary(bool $first, bool $second): string
{
    $probe = new BooleanTrace();
    $value = $probe->mark('A', $first)
        ? ($probe->mark('B', $second) ? 'yes' : 'no')
        : ($probe->mark('C', true) ? 'alternative' : 'unreachable');
    $selected = $probe->mark('D', $first) ?: $probe->mark('E', $second);
    $trace = $probe->value();
    $number = ($first ? 4 : 5) + 1;
    return $trace . ':' . $value . (($selected && $number === 5) ? '!' : '.');
}

function truthiness(string $text, int $number, bool $hasValues): string
{
    $probe = new BooleanTrace();
    $values = $hasValues ? [false, []] : [];
    if ($values) {
        $branch = 'list';
    } elseif ($number) {
        $branch = 'int';
    } else {
        $branch = $text ? 'string' : 'none';
    }
    $and = $probe->text('A', $text) && $probe->text('B', 'rhs');
    $or = $probe->text('C', $text) || $probe->text('D', 'rhs');
    $selected = $probe->text('E', $text) ?: $probe->text('F', 'fallback');
    $negated = !$probe->text('G', $text);
    $trace = $probe->value();
    return $branch . ':' . ($and ? '1' : '0') . ($or ? '1' : '0') . ($negated ? '1' : '0')
        . (!$number ? '1' : '0') . (!$values ? '1' : '0') . (!null ? '1' : '0') . ':' . $trace . ':' . $selected;
}

final class BooleanTrace
{
    private string $trace;

    public function __construct()
    {
        $this->trace = '';
    }

    public function mark(string $step, bool $value): bool
    {
        $this->trace = $this->trace . $step;
        return $value;
    }

    public function text(string $step, string $value): string
    {
        $this->trace = $this->trace . $step;
        return $value;
    }

    public function value(): string
    {
        return $this->trace;
    }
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

function classConstants(): string
{
    $label = new LocalLabel('value');
    $suffix = $label->suffix();
    return LocalLabel::class . $suffix;
}

class LocalLabel
{
    public const SUFFIX = '-suffix';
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

    public function suffix(): string
    {
        return self::SUFFIX;
    }
}
