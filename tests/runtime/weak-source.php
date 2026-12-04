<?php

namespace Spp\Fixture\Weak;

function toInt(int $value): int
{
    return $value;
}

function toBool(bool $value): bool
{
    return $value;
}

function toText(string $value): string
{
    return $value;
}

function coerceArg(): int
{
    return toInt("12");
}

function coerceReturn(): int
{
    return "34";
}

function coerceBool(): bool
{
    return toBool(1);
}

function coerceBoolReturn(): bool
{
    return "1";
}

function coerceText(): string
{
    return toText(7);
}

function coerceTextReturn(): string
{
    return 7;
}

function crossFile(): string
{
    return \Spp\Fixture\PhaseFour\concat(7, true);
}

function badInt(): int
{
    return toInt("not-a-number");
}

function bindInt(string $value): int
{
    return toInt($value);
}

function returnInt(string $value): int
{
    return $value;
}

final class WeakLabel
{
    private string $text;

    public function __construct()
    {
        $this->text = 7;
    }

    public function value(): string
    {
        return $this->text;
    }
}
