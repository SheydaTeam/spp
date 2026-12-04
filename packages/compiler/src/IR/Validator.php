<?php
declare(strict_types=1);

namespace Spp\Compiler\IR;

use Spp\Compiler\CompilationException;
use Spp\Compiler\Diagnostic;
use Spp\Compiler\DiagnosticCode;
use Spp\Compiler\NativePolicy;
use Spp\Compiler\Scope;
use Spp\Compiler\Source\SourceFile;
use Spp\Compiler\Source\SourceRange;
use Spp\Compiler\SymbolName;
use Spp\Compiler\Typing;
use Spp\Compiler\TypingMode;
use Spp\Compiler\Value;

final class Validator
{
    /** @var array<string, Routine> */
    private array $routines = [];
    /** @var array<string, ClassDeclaration> */
    private array $classes = [];
    /** @var array<string, array<string, Property>> */
    private array $properties = [];
    /** @var array<string, Routine> */
    private array $constructors = [];
    /** @var array<string, true> */
    private array $throwingConstructors = [];
    /** @var array<string, array<string, SourceRange>> */
    private array $calls = [];
    private int $work = 0;

    public function __construct(private readonly NativePolicy $policy = new NativePolicy())
    {
    }

    public function validate(Program $program): void
    {
        $this->routines = $this->classes = $this->properties = $this->constructors = $this->throwingConstructors = $this->calls = [];
        $this->work = 0;
        $input = SourceRange::file('<ir>');
        $this->expectList($program->modules, Module::class, $input, 64);
        $this->check($program->modules !== [], $input, 'A program needs at least one module.');
        $previous = '';
        foreach ($program->modules as $module) {
            $path = $module->location->file;
            $this->check(SourceFile::isRelativePath($path) && strcmp($previous, $path) < 0
                && SymbolName::isQualified($module->namespace), $module, 'Module paths and namespace names must be canonical and ordered.');
            $previous = $path;
            $this->indexModule($module);
        }
        foreach ($this->routines as $routine) {
            $this->checkBody($routine);
        }
        $visited = [];
        foreach ($this->routines as $routine) {
            $this->checkCycle($routine, $visited);
        }
    }

    private function indexModule(Module $module): void
    {
        $this->expectList($module->imports, Import::class, $module);
        $aliases = [];
        foreach ($module->imports as $import) {
            $key = $import->kind->value . ':' . strtolower($import->alias);
            $this->check(SymbolName::isIdentifier($import->alias) && SymbolName::isQualified($import->target)
                && !isset($aliases[$key]), $import, 'An import must have a unique, valid local alias and a qualified target.');
            $this->checkLocation($module, $import);
            $aliases[$key] = true;
        }
        $this->check(array_is_list($module->declarations), $module, 'Declarations must be an ordered list.');
        $prefix = $module->namespace . '\\';
        foreach ($module->declarations as $declaration) {
            $this->check($declaration instanceof Routine || $declaration instanceof ClassDeclaration, $module, 'Unexpected module declaration.');
            $this->checkLocation($module, $declaration);
            $name = substr($declaration->symbol, strlen($prefix));
            $kind = $declaration instanceof Routine ? ImportKind::FunctionAlias : ImportKind::ClassAlias;
            $this->check(str_starts_with($declaration->symbol, $prefix) && SymbolName::isIdentifier($name)
                && !isset($aliases[$kind->value . ':' . strtolower($name)]), $declaration, 'A declaration must belong to the module namespace and have no alias collision.');
            if ($declaration instanceof Routine) {
                $this->indexRoutine($declaration, RoutineKind::Function, $module->typingMode);
            } else {
                $this->indexClass($declaration, $module->typingMode);
            }
        }
    }

    private function indexClass(ClassDeclaration $class, TypingMode $typingMode): void
    {
        $key = strtolower($class->symbol);
        $this->check(count($this->classes) < 128 && !isset($this->classes[$key]), $class, 'Duplicate class symbol or class limit exceeded.');
        $this->classes[$key] = $class;
        $this->expectList($class->properties, Property::class, $class, 64);
        $this->expectList($class->methods, Routine::class, $class, 512);
        foreach ($class->properties as $property) {
            $this->checkLocation($class, $property);
            $validType = match ($property->type) {
                ValueType::String => $property->callbackShape === null,
                ValueType::Closure => $property->callbackShape !== null,
                default => false,
            };
            $this->check(SymbolName::isIdentifier($property->name) && $validType
                && !isset($this->properties[$key][$property->name]), $property, 'Invalid or duplicate property descriptor.');
            $this->properties[$key][$property->name] = $property;
        }
        $prefix = $class->symbol . '::';
        foreach ($class->methods as $method) {
            $this->checkLocation($class, $method);
            $name = substr($method->symbol, strlen($prefix));
            $this->check(str_starts_with($method->symbol, $prefix) && SymbolName::isIdentifier($name), $method, 'Invalid member symbol.');
            $name = strtolower($name);
            $kind = $name === '__construct' ? RoutineKind::Constructor : RoutineKind::Method;
            $this->check($kind === RoutineKind::Constructor || !str_starts_with($name, '__'), $method, 'Unsupported magic method descriptor.');
            $this->indexRoutine($method, $kind, $typingMode, $class->symbol);
            if ($kind === RoutineKind::Constructor) {
                $this->constructors[$key] = $method;
                foreach ($method->blocks as $block) {
                    if ($block->terminator instanceof ThrowInvalidArgument) {
                        $this->throwingConstructors[$key] = true;
                        break;
                    }
                }
            }
        }
        $this->check(isset($this->constructors[$key]), $class, 'A class needs an explicit constructor.');
    }

    private function indexRoutine(Routine $routine, RoutineKind $kind, TypingMode $typingMode, ?string $owner = null): void
    {
        $key = strtolower($routine->symbol);
        $this->check(count($this->routines) < 512 && !isset($this->routines[$key]), $routine, 'Duplicate symbol or routine limit exceeded.');
        $this->check($routine->kind === $kind && $routine->owner === $owner, $routine, 'Routine ownership or kind does not match its declaration.');
        $this->check($routine->typingMode === $typingMode, $routine, 'Routine typing mode must match its source module.');
        $this->routines[$key] = $routine;
        $this->expectList($routine->parameters, Parameter::class, $routine, 16);
        $this->expectList($routine->captures, Parameter::class, $routine, 16);
        $this->expectList($routine->blocks, Block::class, $routine);
        $this->expectList($routine->closures, Routine::class, $routine, 512);
        $type = $routine->returnType;
        $this->check($type === ValueType::Void || ($kind !== RoutineKind::Constructor && $type->isClosed() && $type !== ValueType::Null),
            $routine, 'Invalid declared return type.');
        $this->check($kind === RoutineKind::Closure
            ? $routine->captures !== [] && CallbackShape::of($routine->parameters, $type) !== null
            : $routine->captures === [], $routine, 'Invalid closure signature or capture list.');
        $bindings = $owner === null ? [] : ['this'];
        foreach ($routine->parameters as $parameter) {
            $this->checkLocation($routine, $parameter);
            $this->check($parameter->type->isClosed() && $parameter->type !== ValueType::Null, $parameter, 'Invalid parameter type.');
            $bindings[] = $parameter->name;
        }
        foreach ($routine->captures as $capture) {
            $this->checkLocation($routine, $capture);
            $this->check($capture->type === ValueType::String, $capture, 'A captured value must be a string.');
            $bindings[] = $capture->name;
        }
        $this->check(array_is_list($routine->locals) && count($routine->locals) <= 64
            && count($routine->locals) >= count($bindings), $routine, 'Invalid local-slot table.');
        $seen = [];
        foreach ($routine->locals as $index => $local) {
            $this->check(is_string($local) && (($owner !== null && $index === 0 && $local === 'this') || SymbolName::isLocal($local))
                && !isset($seen[$local]) && (!isset($bindings[$index]) || $local === $bindings[$index]),
                $routine, 'Local slots must be unique and begin with the receiver, parameters, and captures in order.');
            $seen[$local] = true;
        }
        foreach ($routine->closures as $index => $closure) {
            $this->checkLocation($routine, $closure);
            $this->check($closure->symbol === $routine->symbol . '#' . $index, $closure, 'Invalid closure symbol or declaration order.');
            $this->indexRoutine($closure, RoutineKind::Closure, $typingMode);
        }
    }

    private function checkBody(Routine $routine): void
    {
        $this->check($routine->blocks !== [] && $routine->blocks[0]->id === 0, $routine, 'A routine needs an entry block with ID 0.');
        $positions = [];
        foreach ($routine->blocks as $index => $block) {
            $this->check($block->id >= 0 && !isset($positions[$block->id]), $block, 'Invalid or duplicate block ID.');
            $positions[$block->id] = $index;
        }
        $entry = new Scope();
        $declaredProperties = $this->properties[strtolower($routine->owner ?? '')] ?? [];
        if ($routine->owner !== null) {
            $entry->locals[] = new Value(ValueType::Object, class: $routine->owner);
            if ($routine->kind !== RoutineKind::Constructor) {
                foreach ($declaredProperties as $property) {
                    $entry->properties[$property->name] = new Value($property->type, shape: $property->callbackShape);
                }
            }
        }
        foreach ([...$routine->parameters, ...$routine->captures] as $parameter) {
            $entry->locals[] = new Value($parameter->type);
        }
        $entries = [0 => $entry];
        foreach ($routine->blocks as $index => $block) {
            $this->checkLocation($routine, $block);
            $this->check(isset($entries[$block->id]), $block, 'A basic block has no reachable predecessor.');
            $state = $entries[$block->id];
            $this->expectList($block->operations, Operation::class, $block);
            foreach ($block->operations as $operation) {
                $this->checkLocation($routine, $operation);
                $this->operation($routine, $state, $operation);
            }
            $term = $block->terminator;
            $this->checkLocation($routine, $term);
            $targets = [];
            if ($term instanceof Jump) {
                $targets[] = $term->target;
            } elseif ($term instanceof Branch) {
                $this->check($this->infer($routine, $state, $term->condition)->type->isClosed(), $term, 'A branch needs a closed condition value.');
                $this->check($term->whenTrue !== $term->whenFalse, $term, 'A branch needs two distinct successors.');
                $targets = [$term->whenTrue, $term->whenFalse];
            } elseif ($term instanceof ReturnValue) {
                $value = $term->value === null ? null : $this->infer($routine, $state, $term->value);
                $matches = $term->value === null
                    ? $routine->returnType === ValueType::Void
                    : ($value->type === $routine->returnType
                        || ($routine->typingMode->isWeak() && Typing::coercible($value->type, $routine->returnType)));
                $this->check($matches, $term, 'Return type differs from its declaration.');
                if ($routine->kind === RoutineKind::Constructor) {
                    $this->check(array_diff_key($declaredProperties, $state->properties) === [], $term, 'A normal constructor exit leaves an uninitialized property.');
                }
            } elseif ($term instanceof ThrowInvalidArgument) {
                $this->checkLocation($routine, $term->message);
                $this->check($routine->kind === RoutineKind::Constructor && is_string($term->message->value)
                    && strlen($term->message->value) <= 16_384 && $this->policy->permitsException($term->message->value),
                    $term, 'Only the configured literal constructor exception is permitted.');
            } else {
                $this->fail($term, 'Unrecognized terminator.');
            }
            foreach ($targets as $target) {
                $this->check(isset($positions[$target]) && $positions[$target] > $index, $term, 'A control-flow edge must target a later block.');
                $entries[$target] = isset($entries[$target]) ? $entries[$target]->join($state) : clone $state;
            }
        }
    }

    private function operation(Routine $routine, Scope $state, Operation $operation): void
    {
        if ($operation instanceof StoreLocal) {
            $value = $this->infer($routine, $state, $operation->value);
            $this->check(isset($routine->locals[$operation->slot]) && $routine->locals[$operation->slot] !== 'this'
                && $value->type !== ValueType::Closure && $value->type !== ValueType::MethodCallback,
                $operation, 'A local store needs a writable slot and an ordinary value.');
            $state->locals[$operation->slot] = $value;
        } elseif ($operation instanceof StoreProperty) {
            $value = $this->infer($routine, $state, $operation->value);
            $property = $this->property($routine, $state, $operation->property, true, 0);
            $matches = $value->type === $property->type
                || ($routine->typingMode->isWeak() && Typing::coercible($value->type, $property->type));
            $this->check($matches && $value->shape === $property->callbackShape,
                $operation, 'A property store must preserve the declared type and callback shape.');
            if ($this->isThis($routine, $operation->property->receiver)) {
                $state->properties[$property->name] = new Value($property->type, shape: $property->callbackShape);
            }
        } elseif ($operation instanceof Discard) {
            $value = $this->infer($routine, $state, $operation->value);
            $this->check($value->type !== ValueType::Closure && $value->type !== ValueType::MethodCallback,
                $operation, 'A detached callback cannot be used as a discarded expression.');
        } else {
            $this->fail($operation, 'Unrecognized operation.');
        }
    }

    private function infer(Routine $routine, Scope $state, Expression $expr, int $depth = 0, bool $passive = false): Value
    {
        $this->checkLocation($routine, $expr);
        $this->check(++$this->work <= 250_000 && $depth <= 128, $expr, 'IR expression work limit exceeded.');
        $this->check(!$passive || !($expr instanceof FunctionCall || $expr instanceof MethodCall || $expr instanceof NativeCall
            || $expr instanceof ObjectCreate || $expr instanceof ClosureCreate || $expr instanceof MethodCallback),
            $expr, 'An effectful expression or callback cannot be nested here.');
        $value = match (true) {
            $expr instanceof Literal => $this->literal($expr),
            $expr instanceof LocalRead => $state->locals[$expr->slot] ?? null,
            $expr instanceof Binary => $this->passive($routine, $state, $expr->left, $depth + 1)
                ->binary($expr->operator, $this->passive($routine, $state, $expr->right, $depth + 1)),
            $expr instanceof BooleanNot => $this->infer($routine, $state, $expr->operand, $depth + 1, $passive)->type->isClosed()
                ? new Value(ValueType::Bool) : null,
            $expr instanceof ShortCircuit => $this->shortCircuit($routine, $state, $expr, $depth, $passive),
            $expr instanceof ConditionalValue => $this->conditionalValue($routine, $state, $expr, $depth, $passive),
            $expr instanceof ListValue => Value::closedList($this->arguments($routine, $state, $expr->items, $expr, $depth, 256)),
            $expr instanceof ListRead => $this->listRead($routine, $state, $expr, $depth),
            $expr instanceof PropertyRead => $this->propertyValue($routine, $state, $expr, $depth),
            $expr instanceof NativeCall => $this->nativeCall($routine, $state, $expr, $depth),
            $expr instanceof FunctionCall, $expr instanceof MethodCall, $expr instanceof ObjectCreate => $this->protectedCall($routine, $state, $expr, $depth),
            $expr instanceof ClosureCreate => $this->closure($routine, $state, $expr, $depth),
            $expr instanceof MethodCallback => $this->methodCallback($routine, $state, $expr, $depth),
            default => null,
        };
        $this->check($value !== null && $value->type === $expr->type, $expr, 'Expression type or value proof failed.');
        return $value;
    }

    private function shortCircuit(Routine $routine, Scope $state, ShortCircuit $expr, int $depth, bool $passive): Value
    {
        $left = $this->infer($routine, $state, $expr->left, $depth + 1, $passive);
        $right = $this->infer($routine, $state, $expr->right, $depth + 1, $passive);
        $this->check($left->type->isClosed() && $right->type->isClosed(),
            $expr, 'A short-circuit expression requires two closed operands.');
        return new Value(ValueType::Bool);
    }

    private function conditionalValue(Routine $routine, Scope $state, ConditionalValue $expr, int $depth, bool $passive): Value
    {
        $condition = $this->infer($routine, $state, $expr->condition, $depth + 1, $passive);
        $this->check($condition->type->isClosed(), $expr, 'A ternary condition must be a closed PHP value.');
        $whenTrue = $expr->whenTrue === null ? $condition : $this->infer($routine, $state, $expr->whenTrue, $depth + 1, $passive);
        $whenFalse = $this->infer($routine, $state, $expr->whenFalse, $depth + 1, $passive);
        $remaining = 4096;
        $value = $whenTrue->join($whenFalse, $remaining);
        $this->check($value !== null && $value->type->isClosed(), $expr, 'Both ternary arms must produce the same closed type.');
        return $value;
    }

    private function literal(Literal $expr): Value
    {
        $this->check(!is_string($expr->value) || strlen($expr->value) <= 16_384, $expr, 'String literal exceeds the value limit.');
        return is_int($expr->value) ? Value::integer($expr->value) : new Value($expr->type);
    }

    private function passive(Routine $routine, Scope $state, Expression $expr, int $depth): Value
    {
        return $this->infer($routine, $state, $expr, $depth, passive: true);
    }

    /** @param list<Expression> $arguments @return list<Value> */
    private function arguments(Routine $routine, Scope $state, array $arguments, Node $site, int $depth, int $limit = 16): array
    {
        $this->expectList($arguments, Expression::class, $site, $limit);
        return array_map(fn (Expression $argument): Value => $this->passive($routine, $state, $argument, $depth + 1), $arguments);
    }

    private function listRead(Routine $routine, Scope $state, ListRead $expr, int $depth): ?Value
    {
        $list = $this->passive($routine, $state, $expr->list, $depth + 1);
        $offset = $this->passive($routine, $state, $expr->offset, $depth + 1);
        return $offset->min === $expr->index && $offset->max === $expr->index ? ($list->items[$expr->index] ?? null) : null;
    }

    private function propertyValue(Routine $routine, Scope $state, PropertyRead $expr, int $depth): Value
    {
        $property = $this->property($routine, $state, $expr, false, $depth);
        return new Value($property->type, shape: $property->callbackShape);
    }

    private function property(Routine $routine, Scope $state, PropertyRead $expr, bool $write, int $depth): Property
    {
        $this->checkLocation($routine, $expr);
        $this->check($expr->receiver instanceof LocalRead, $expr, 'A property receiver must be a local.');
        $receiver = $this->infer($routine, $state, $expr->receiver, $depth + 1);
        $property = $this->properties[strtolower($expr->owner)][$expr->property] ?? null;
        $onThis = $this->isThis($routine, $expr->receiver);
        $this->check($property !== null && $expr->owner === $routine->owner && $expr->owner === $receiver->class
            && $expr->type === $property->type, $expr, 'Invalid property type, declaration, or private receiver.');
        $this->check($routine->kind !== RoutineKind::Constructor || ($onThis && ($write || isset($state->properties[$expr->property]))),
            $expr, 'A constructor may only access its own instance and read initialized properties.');
        return $property;
    }

    private function isThis(Routine $routine, Expression $expr): bool
    {
        return $routine->owner !== null && $expr instanceof LocalRead && $expr->slot === 0;
    }

    private function protectedCall(
        Routine $routine,
        Scope $state,
        FunctionCall|MethodCall|ObjectCreate $expr,
        int $depth,
    ): Value {
        $this->check($routine->kind !== RoutineKind::Constructor, $expr, 'A constructor cannot make a protected call.');
        if ($expr instanceof ObjectCreate) {
            $key = strtolower($expr->class);
            $target = $this->constructors[$key] ?? null;
            $this->check($target !== null && $target->owner === $expr->class, $expr, 'Unknown protected class.');
            $this->check(!isset($this->throwingConstructors[$key]), $expr, 'A throw-enabled constructor needs a trusted host entry.');
            $result = new Value(ValueType::Object, class: $expr->class);
        } else {
            $target = $this->routines[strtolower($expr->target)] ?? null;
            $kind = $expr instanceof MethodCall ? RoutineKind::Method : RoutineKind::Function;
            $this->check($target !== null && $target->symbol === $expr->target && $target->kind === $kind, $expr, 'Unknown or incorrect protected call target.');
            if ($expr instanceof MethodCall) {
                $this->check($expr->receiver instanceof LocalRead
                    && $this->infer($routine, $state, $expr->receiver, $depth + 1)->class === $target->owner,
                    $expr, 'The method receiver must match its declaring class.');
            }
            $result = new Value($target->returnType === ValueType::Void ? ValueType::Null : $target->returnType);
        }
        $values = $this->arguments($routine, $state, $expr->arguments, $expr, $depth);
        $this->check(count($values) === count($target->parameters), $expr, 'Call arity does not match the target signature.');
        foreach ($values as $index => $value) {
            $expected = $target->parameters[$index]->type;
            $this->check($value->type === $expected
                || ($routine->typingMode->isWeak() && Typing::coercible($value->type, $expected)),
                $expr, 'Argument type does not match the target signature.');
        }
        $this->calls[$routine->symbol][$target->symbol] = $expr->location;
        return $result;
    }

    private function nativeCall(Routine $routine, Scope $state, NativeCall $expr, int $depth): Value
    {
        $capability = $expr->capability;
        $this->expectList($expr->arguments, Expression::class, $expr, 4);
        $this->check($routine->kind !== RoutineKind::Constructor && $capability !== NativeCapability::InvalidArgument
            && count($expr->arguments) === $capability->arity(), $expr, 'Invalid native capability or arity.');
        $hook = $expr->arguments[0];
        $this->check($hook instanceof Literal && is_string($hook->value) && $this->policy->permitsHook($capability, $hook->value),
            $expr, 'The import needs a policy-enabled literal name.');
        $this->infer($routine, $state, $hook, $depth + 1);
        if ($capability === NativeCapability::DeleteTransient) {
            return new Value($capability->returnType());
        }
        $arg = $expr->arguments[1];
        $shape = $capability->callbackShape();
        if ($shape === null) {
            $dispatch = $this->passive($routine, $state, $arg, $depth + 1);
            $this->check($dispatch->type === ValueType::String, $arg, 'Dispatch one string value.');
        } else {
            $callback = $this->infer($routine, $state, $arg, $depth + 1);
            $this->check(($callback->type === ValueType::Closure || $callback->type === ValueType::MethodCallback)
                && $callback->shape === $shape, $arg, 'Wrong callback type or signature for the hook.');
            $priority = $expr->arguments[2];
            $priorityValue = $this->passive($routine, $state, $priority, $depth + 1);
            $this->check($priorityValue->type === ValueType::Int, $priority, 'The hook priority must be an integer.');
            if (isset($expr->arguments[3])) {
                $count = $this->passive($routine, $state, $expr->arguments[3], $depth + 1);
                $required = $shape === CallbackShape::Action ? 0 : 2;
                $this->check($count->min === $required && $count->max === $required, $expr, 'The hook accepted-argument count must match the callback.');
            }
        }
        return new Value($capability->returnType());
    }

    private function closure(Routine $routine, Scope $state, ClosureCreate $expr, int $depth): Value
    {
        $target = $this->routines[strtolower($expr->target)] ?? null;
        $this->expectList($expr->captures, LocalRead::class, $expr, 16);
        $this->check($target !== null && $target->symbol === $expr->target && in_array($target, $routine->closures, true)
            && count($expr->captures) === count($target->captures), $expr, 'A closure site must match its declared capture list.');
        foreach ($expr->captures as $index => $capture) {
            $this->check($this->infer($routine, $state, $capture, $depth + 1)->type === ValueType::String
                && $routine->locals[$capture->slot] === $target->captures[$index]->name, $capture, 'A capture must read the matching initialized string.');
        }
        return new Value(ValueType::Closure, shape: CallbackShape::of($target->parameters, $target->returnType));
    }

    private function methodCallback(Routine $routine, Scope $state, MethodCallback $expr, int $depth): Value
    {
        $target = $this->routines[strtolower($expr->target)] ?? null;
        $this->check($routine->kind === RoutineKind::Method && $target !== null && $target->kind === RoutineKind::Method
            && $target->symbol === $expr->target && $target->owner === $routine->owner && $this->isThis($routine, $expr->receiver),
            $expr, 'The callback must refer to a declared method on the current instance.');
        $this->infer($routine, $state, $expr->receiver, $depth + 1);
        return new Value(ValueType::MethodCallback, shape: CallbackShape::of($target->parameters, $target->returnType));
    }

    /** @param array<string, bool> $visited */
    private function checkCycle(Routine $routine, array &$visited): void
    {
        if ($visited[$routine->symbol] ?? false) {
            return;
        }
        $visited[$routine->symbol] = false;
        foreach ($this->calls[$routine->symbol] ?? [] as $target => $site) {
            $this->check(($visited[$target] ?? true) !== false, $site, 'The protected call graph contains a cycle.');
            $this->checkCycle($this->routines[strtolower($target)], $visited);
        }
        $visited[$routine->symbol] = true;
    }

    private function checkLocation(Node $parent, Node $child): void
    {
        $inFile = $child->location->file === $parent->location->file;
        $inRange = $child->location->startOffset === null || $parent->location->startOffset === null
            || ($child->location->startOffset >= $parent->location->startOffset
                && $child->location->endOffset <= $parent->location->endOffset);
        $this->check($inFile && $inRange, $child, 'The source location falls outside its enclosing declaration.');
    }

    private function expectList(array $value, string $class, Node|SourceRange $site, int $limit = 50_000): void
    {
        $this->check(array_is_list($value) && count($value) <= $limit, $site, 'Invalid or over-limit ordered IR list.');
        foreach ($value as $item) {
            $this->check($item instanceof $class, $site, 'Wrong child node type in IR list.');
        }
    }

    private function check(bool $valid, Node|SourceRange $site, string $message): void
    {
        if (!$valid) {
            $this->fail($site, $message);
        }
    }

    private function fail(Node|SourceRange $site, string $message): never
    {
        throw new CompilationException([new Diagnostic(
            DiagnosticCode::InvalidIr,
            $message,
            $site instanceof Node ? $site->location : $site,
            'ir',
            'The program violates the typed Phase 1 IR contract.',
        )]);
    }
}
