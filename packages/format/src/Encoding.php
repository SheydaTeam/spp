<?php
declare(strict_types=1);

namespace Spp\Format;

use RuntimeException;

final class InvalidBytecode extends RuntimeException
{
    public function __construct(string $message, public ?int $functionIndex = null, public ?int $instructionOffset = null)
    {
        parent::__construct($message);
    }
}

final class Wire
{
    public const ABSENT = 65535;

    public static function unsigned(int $width, int $value): string
    {
        $limit = match ($width) {
            1 => 0xff,
            2 => 0xffff,
            4 => 0xffffffff,
            default => throw new InvalidBytecode('Unknown unsigned operand width.'),
        };
        if ($value < 0 || $value > $limit) {
            throw new InvalidBytecode('Operand is outside its unsigned width.');
        }
        return pack(match ($width) { 1 => 'C', 2 => 'n', 4 => 'N' }, $value);
    }

    public static function i64(int $value): string
    {
        self::require64Bit();
        return pack('J', $value);
    }

    public static function string(string $value): string
    {
        return self::unsigned(2, strlen($value)) . $value;
    }

    public static function require64Bit(): void
    {
        if (PHP_INT_SIZE !== 8) {
            throw new InvalidBytecode('Bytecode profile 1.0 requires 64-bit PHP.');
        }
    }
}

final class Reader
{
    private int $position = 0;

    public function __construct(private string $bytes)
    {
        Wire::require64Bit();
    }

    public function position(): int
    {
        return $this->position;
    }

    public function take(int $length): string
    {
        if ($length < 0 || $length > strlen($this->bytes) - $this->position) {
            throw new InvalidBytecode('Truncated bytecode at offset ' . $this->position . '.');
        }
        $result = substr($this->bytes, $this->position, $length);
        $this->position += $length;
        return $result;
    }

    public function unsigned(int $width): int
    {
        $format = match ($width) {
            1 => 'C',
            2 => 'n',
            4 => 'N',
            default => throw new InvalidBytecode('Unknown unsigned operand width.'),
        };
        return unpack($format, $this->take($width))[1];
    }

    public function u8(): int
    {
        return $this->unsigned(1);
    }

    public function u16(): int
    {
        return $this->unsigned(2);
    }

    public function u32(): int
    {
        return $this->unsigned(4);
    }

    public function i64(): int
    {
        return unpack('J', $this->take(8))[1];
    }

    public function string(int $maximum): string
    {
        $length = $this->u16();
        if ($length > $maximum) {
            throw new InvalidBytecode('Byte string exceeds its format limit.');
        }
        return $this->take($length);
    }

    public function done(): bool
    {
        return $this->position === strlen($this->bytes);
    }

    public function finish(): void
    {
        if (!$this->done()) {
            throw new InvalidBytecode('Trailing bytes at offset ' . $this->position . '.');
        }
    }
}
