<?php
declare(strict_types=1);

namespace Spp\Format;

final class Type
{
    public const VOID = 0;
    public const BOOL = 1;
    public const INT = 2;
    public const STRING = 3;
    public const LIST = 4;
    public const CLOSURE = 5;

    public const NAMES = ['void', 'bool', 'int', 'string', 'array', 'closure'];

    /** PHP weak-mode scalar conversions for the supported closed types. */
    public static function coercible(int $from, int $to): bool
    {
        return $from === $to || match ($to) {
            self::BOOL => $from === self::INT || $from === self::STRING,
            self::INT => $from === self::BOOL || $from === self::STRING,
            self::STRING => $from === self::INT || $from === self::BOOL,
            default => false,
        };
    }

    /** @param list<int> $parameters */
    public static function callback(array $parameters, int $result): int
    {
        return match ([$parameters, $result]) {
            [[], self::VOID] => 1,
            [[self::STRING, self::STRING], self::STRING] => 2,
            default => 0,
        };
    }
}

final class Symbol
{
    public const CLASS_ = 1;
    public const FUNCTION_ = 2;
    public const METHOD = 3;
    public const PROPERTY = 4;
    public const CLOSURE = 5;

    public function __construct(public int $kind, public string $name)
    {
    }

    public static function fold(string $name): string
    {
        return strtr($name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    }
}

final class PropertyDescriptor
{
    public function __construct(public int $symbol, public int $type, public int $callback)
    {
    }
}

final class ClassDescriptor
{
    /** @param list<PropertyDescriptor> $properties */
    public function __construct(public int $symbol, public int $constructor, public array $properties)
    {
    }
}

final class FunctionDescriptor
{
    public const ORDINARY = 0;
    public const CONSTRUCTOR = 1;
    public const CLOSURE = 2;
    /** Bit 2 records the source unit's weak scalar typing mode. */
    public const WEAK = 4;

    /** @param list<int> $parameters @param list<int> $captures */
    public function __construct(
        public int $symbol,
        public ?int $owner,
        public int $flags,
        public int $result,
        public array $parameters,
        public array $captures,
        public int $locals,
        public int $offset,
        public int $length,
    ) {
    }

    public function isWeak(): bool
    {
        return ($this->flags & self::WEAK) !== 0;
    }

    public function baseFlags(): int
    {
        return $this->flags & ~self::WEAK;
    }
}

final class Module
{
    public const VERSION = '1.0';

    /**
     * @param list<null|bool|int|string> $constants
     * @param list<Symbol> $symbols
     * @param list<ClassDescriptor> $classes
     * @param list<FunctionDescriptor> $functions
     * @param list<int> $imports
     */
    public function __construct(
        public array $constants,
        public array $symbols,
        public array $classes,
        public array $functions,
        public string $code,
        public array $imports,
    ) {
    }
}

final class Capability
{
    public const EXCEPTION = 6;
    public const DELETE_TRANSIENT = 7;

    // Symbol, positional arity, callback shape (zero for no callback), result type.
    public const TABLE = [
        1 => ['add_filter', 4, 2, Type::BOOL],
        2 => ['remove_filter', 3, 2, Type::BOOL],
        3 => ['add_action', 4, 1, Type::BOOL],
        4 => ['remove_action', 3, 1, Type::BOOL],
        5 => ['do_action', 2, 0, Type::VOID],
        self::EXCEPTION => ['InvalidArgumentException', 1, 0, Type::VOID],
        self::DELETE_TRANSIENT => ['delete_transient', 1, 0, Type::BOOL],
    ];

    public static function id(string $name): int
    {
        foreach (self::TABLE as $id => [$symbol]) {
            if ($symbol === $name) {
                return $id;
            }
        }
        throw new InvalidBytecode('Unknown native capability.');
    }
}

final class ImportPolicy
{
    /** @param array<string, list<string>> $hooks @param list<string> $messages */
    public function __construct(private array $hooks = [], private array $messages = [])
    {
    }

    public function enabled(int $id): bool
    {
        $definition = Capability::TABLE[$id] ?? null;
        return $definition !== null && ($id === Capability::EXCEPTION
            ? $this->messages !== [] : ($this->hooks[$definition[0]] ?? []) !== []);
    }

    public function hook(int $id, string $name): bool
    {
        return in_array($name, $this->hooks[Capability::TABLE[$id][0]] ?? [], true);
    }

    public function message(string $message): bool
    {
        return in_array($message, $this->messages, true);
    }
}
