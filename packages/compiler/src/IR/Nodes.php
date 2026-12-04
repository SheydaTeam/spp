<?php
declare(strict_types=1);

namespace Spp\Compiler\IR;

use Spp\Compiler\Source\SourceRange;
use Spp\Compiler\TypingMode;

enum ValueType: string
{
    case Null = 'null';
    case Bool = 'bool';
    case Int = 'int';
    case String = 'string';
    case List = 'array';
    case Void = 'void';
    case Object = 'object';
    case Closure = 'closure';
    case MethodCallback = 'method-callback';

    public function isClosed(): bool
    {
        return match ($this) {
            self::Null, self::Bool, self::Int, self::String, self::List => true,
            default => false,
        };
    }
}

enum RoutineKind: string
{
    case Function = 'function';
    case Constructor = 'constructor';
    case Method = 'method';
    case Closure = 'closure';
}

enum ImportKind: string
{
    case ClassAlias = 'class';
    case FunctionAlias = 'function';
}

enum Operator: string
{
    case Identical = '===';
    case Concat = '.';
    case Add = '+';
    case Subtract = '-';
    case Multiply = '*';
}

enum CallbackShape: string
{
    case Action = 'action-0';
    case Filter = 'filter-2';

    /** @param list<Parameter> $parameters */
    public static function of(array $parameters, ValueType $result): ?self
    {
        return match ([array_map(static fn (Parameter $parameter): ValueType => $parameter->type, $parameters), $result]) {
            [[], ValueType::Void] => self::Action,
            [[ValueType::String, ValueType::String], ValueType::String] => self::Filter,
            default => null,
        };
    }
}

enum NativeCapability: string
{
    case AddFilter = 'add_filter';
    case RemoveFilter = 'remove_filter';
    case AddAction = 'add_action';
    case RemoveAction = 'remove_action';
    case DispatchAction = 'do_action';
    case InvalidArgument = 'InvalidArgumentException';
    case DeleteTransient = 'delete_transient';

    public function callbackShape(): ?CallbackShape
    {
        return match ($this) {
            self::AddFilter, self::RemoveFilter => CallbackShape::Filter,
            self::AddAction, self::RemoveAction => CallbackShape::Action,
            default => null,
        };
    }

    public function arity(): int
    {
        return match ($this) {
            self::AddFilter, self::AddAction => 4,
            self::RemoveFilter, self::RemoveAction => 3,
            self::DispatchAction => 2,
            self::InvalidArgument, self::DeleteTransient => 1,
        };
    }

    public function returnType(): ValueType
    {
        return match ($this) {
            self::AddFilter, self::RemoveFilter, self::AddAction, self::RemoveAction, self::DeleteTransient => ValueType::Bool,
            default => ValueType::Null,
        };
    }
}

abstract readonly class Node
{
    public function __construct(public SourceRange $location)
    {
    }
}

final readonly class Program
{
    /** @param non-empty-list<Module> $modules */
    public function __construct(public array $modules)
    {
    }
}

final readonly class Module extends Node
{
    /** @param list<Import> $imports @param list<Routine|ClassDeclaration> $declarations */
    public function __construct(
        SourceRange $location,
        public string $namespace,
        public array $imports,
        public array $declarations,
        public TypingMode $typingMode = TypingMode::Strict,
    ) {
        parent::__construct($location);
    }
}

final readonly class Import extends Node
{
    public function __construct(SourceRange $location, public ImportKind $kind, public string $alias, public string $target)
    {
        parent::__construct($location);
    }
}

final readonly class ClassDeclaration extends Node
{
    /** @param list<Property> $properties @param list<Routine> $methods */
    public function __construct(SourceRange $location, public string $symbol, public array $properties, public array $methods)
    {
        parent::__construct($location);
    }
}

final readonly class Property extends Node
{
    public function __construct(
        SourceRange $location,
        public string $name,
        public ValueType $type,
        public ?CallbackShape $callbackShape,
    ) {
        parent::__construct($location);
    }
}

final readonly class Parameter extends Node
{
    public function __construct(SourceRange $location, public string $name, public ValueType $type)
    {
        parent::__construct($location);
    }
}

final readonly class Routine extends Node
{
    /**
     * @param list<Parameter> $parameters
     * @param list<Parameter> $captures
     * @param list<string> $locals Slot order, beginning with receiver (if present), parameters, then captures.
     * @param non-empty-list<Block> $blocks
     * @param list<Routine> $closures
     */
    public function __construct(
        SourceRange $location,
        public string $symbol,
        public RoutineKind $kind,
        public ?string $owner,
        public array $parameters,
        public array $captures,
        public ValueType $returnType,
        public array $locals,
        public array $blocks,
        public array $closures,
        public TypingMode $typingMode = TypingMode::Strict,
    ) {
        parent::__construct($location);
    }
}

final readonly class Block extends Node
{
    /** @param list<Operation> $operations */
    public function __construct(SourceRange $location, public int $id, public array $operations, public Terminator $terminator)
    {
        parent::__construct($location);
    }
}

abstract readonly class Operation extends Node
{
}

final readonly class StoreLocal extends Operation
{
    public function __construct(SourceRange $location, public int $slot, public Expression $value)
    {
        parent::__construct($location);
    }
}

final readonly class StoreProperty extends Operation
{
    public function __construct(SourceRange $location, public PropertyRead $property, public Expression $value)
    {
        parent::__construct($location);
    }
}

final readonly class Discard extends Operation
{
    public function __construct(SourceRange $location, public Expression $value)
    {
        parent::__construct($location);
    }
}

abstract readonly class Terminator extends Node
{
}

final readonly class Jump extends Terminator
{
    public function __construct(SourceRange $location, public int $target)
    {
        parent::__construct($location);
    }
}

final readonly class Branch extends Terminator
{
    public function __construct(SourceRange $location, public Expression $condition, public int $whenTrue, public int $whenFalse)
    {
        parent::__construct($location);
    }
}

final readonly class ReturnValue extends Terminator
{
    public function __construct(SourceRange $location, public ?Expression $value)
    {
        parent::__construct($location);
    }
}

final readonly class ThrowInvalidArgument extends Terminator
{
    public function __construct(SourceRange $location, public Literal $message)
    {
        parent::__construct($location);
    }
}

abstract readonly class Expression extends Node
{
    public function __construct(SourceRange $location, public ValueType $type)
    {
        parent::__construct($location);
    }
}

final readonly class Literal extends Expression
{
    public function __construct(SourceRange $location, public bool|int|string|null $value)
    {
        parent::__construct($location, match (true) {
            is_bool($value) => ValueType::Bool,
            is_int($value) => ValueType::Int,
            is_string($value) => ValueType::String,
            default => ValueType::Null,
        });
    }
}

final readonly class LocalRead extends Expression
{
    public function __construct(SourceRange $location, ValueType $type, public int $slot)
    {
        parent::__construct($location, $type);
    }
}

final readonly class Binary extends Expression
{
    public function __construct(SourceRange $location, public Operator $operator, public Expression $left, public Expression $right)
    {
        parent::__construct($location, match ($operator) {
            Operator::Identical => ValueType::Bool,
            Operator::Concat => ValueType::String,
            default => ValueType::Int,
        });
    }
}

final readonly class ShortCircuit extends Expression
{
    public function __construct(SourceRange $location, public Expression $left, public Expression $right, public bool $evaluateRightWhen)
    {
        parent::__construct($location, ValueType::Bool);
    }
}

final readonly class BooleanNot extends Expression
{
    public function __construct(SourceRange $location, public Expression $operand)
    {
        parent::__construct($location, ValueType::Bool);
    }
}

final readonly class ConditionalValue extends Expression
{
    public function __construct(
        SourceRange $location,
        ValueType $type,
        public Expression $condition,
        public ?Expression $whenTrue,
        public Expression $whenFalse,
    ) {
        parent::__construct($location, $type);
    }
}

final readonly class ListValue extends Expression
{
    /** @param list<Expression> $items */
    public function __construct(SourceRange $location, public array $items)
    {
        parent::__construct($location, ValueType::List);
    }
}

final readonly class ListRead extends Expression
{
    public function __construct(
        SourceRange $location,
        ValueType $type,
        public Expression $list,
        public Expression $offset,
        public int $index,
    ) {
        parent::__construct($location, $type);
    }
}

final readonly class FunctionCall extends Expression
{
    /** @param list<Expression> $arguments */
    public function __construct(SourceRange $location, ValueType $type, public string $target, public array $arguments)
    {
        parent::__construct($location, $type);
    }
}

final readonly class NativeCall extends Expression
{
    /** @param list<Expression> $arguments */
    public function __construct(SourceRange $location, public NativeCapability $capability, public array $arguments)
    {
        parent::__construct($location, $capability->returnType());
    }
}

final readonly class MethodCall extends Expression
{
    /** @param list<Expression> $arguments */
    public function __construct(
        SourceRange $location,
        ValueType $type,
        public Expression $receiver,
        public string $target,
        public array $arguments,
    ) {
        parent::__construct($location, $type);
    }
}

final readonly class ObjectCreate extends Expression
{
    /** @param list<Expression> $arguments */
    public function __construct(SourceRange $location, public string $class, public array $arguments)
    {
        parent::__construct($location, ValueType::Object);
    }
}

final readonly class PropertyRead extends Expression
{
    public function __construct(
        SourceRange $location,
        ValueType $type,
        public Expression $receiver,
        public string $owner,
        public string $property,
    ) {
        parent::__construct($location, $type);
    }
}

final readonly class ClosureCreate extends Expression
{
    /** @param list<LocalRead> $captures */
    public function __construct(SourceRange $location, public string $target, public array $captures)
    {
        parent::__construct($location, ValueType::Closure);
    }
}

final readonly class MethodCallback extends Expression
{
    public function __construct(SourceRange $location, public LocalRead $receiver, public string $target)
    {
        parent::__construct($location, ValueType::MethodCallback);
    }
}
