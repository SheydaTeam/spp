<?php
declare(strict_types=1);

namespace Spp\Compiler\Bytecode;

use Spp\Compiler\CompilationException;
use Spp\Compiler\Diagnostic;
use Spp\Compiler\DiagnosticCode;
use Spp\Compiler\IR;
use Spp\Compiler\NativePolicy;
use Spp\Compiler\Source\SourceRange;
use Spp\Format\Capability;
use Spp\Format\ClassDescriptor;
use Spp\Format\FunctionDescriptor;
use Spp\Format\InvalidBytecode;
use Spp\Format\Module;
use Spp\Format\ModuleCodec;
use Spp\Format\Opcode;
use Spp\Format\PropertyDescriptor;
use Spp\Format\Symbol;
use Spp\Format\Type;
use Spp\Format\Verifier;
use Spp\Format\Wire;

final readonly class Artifact
{
    /** @param array<string, string> $sections @param array<int, array<int, SourceRange>> $locations */
    public function __construct(public array $sections, public array $locations)
    {
    }
}

final class Generator
{
    public function __construct(private readonly NativePolicy $policy = new NativePolicy())
    {
    }

    public function generate(IR\Program $program): Artifact
    {
        (new IR\Validator($this->policy))->validate($program);
        $artifact = null;
        try {
            $artifact = (new Emission())->generate($program);
            (new Verifier())->verify($artifact->sections, $this->policy->bytecodePolicy());
            return $artifact;
        } catch (InvalidBytecode $failure) {
            $range = $failure->functionIndex === null || $failure->instructionOffset === null
                ? $program->modules[0]->location
                : ($artifact->locations[$failure->functionIndex][$failure->instructionOffset] ?? $program->modules[0]->location);
            throw new CompilationException([new Diagnostic(
                DiagnosticCode::Bytecode,
                $failure->getMessage(),
                $range,
                'bytecode',
                'The validated IR cannot be emitted within the Phase 2 opcode and verification contract.',
                'Review the referenced routine or reduce the module size.',
            )]);
        }
    }
}

/** One build owns its ordered index tables and emission state. */
final class Emission
{
    /** @var list<null|bool|int|string> */
    private array $constants = [];
    /** @var array<string, int> */
    private array $constantIndexes = [];
    /** @var list<Symbol> */
    private array $symbols = [];
    /** @var array<string, int> */
    private array $symbolIndexes = [];
    /** @var list<IR\ClassDeclaration> */
    private array $classes = [];
    /** @var array<string, int> */
    private array $classIndexes = [];
    /** @var list<IR\Routine> */
    private array $routines = [];
    /** @var array<string, int> */
    private array $routineIndexes = [];
    /** @var array<int, int> Capability ID to sorted import index. */
    private array $imports = [];

    public function generate(IR\Program $program): Artifact
    {
        foreach ($program->modules as $module) {
            foreach ($module->declarations as $declaration) {
                if ($declaration instanceof IR\ClassDeclaration) {
                    $this->indexClass($declaration);
                } else {
                    $this->indexRoutine($declaration);
                }
            }
        }
        if ($this->routines === []) {
            throw new InvalidBytecode('A bytecode module needs at least one routine.');
        }
        $this->indexImports();
        $code = '';
        $functions = [];
        $locations = [];
        foreach ($this->routines as $index => $routine) {
            $body = new FunctionEmission();
            foreach ($routine->blocks as $position => $block) {
                $body->mark($block->id);
                foreach ($block->operations as $operation) {
                    $this->operation($body, $operation);
                }
                $this->terminate($body, $block->terminator, $routine->blocks[$position + 1]->id ?? null);
            }
            $stream = $body->finish();
            $owner = $routine->owner === null ? null : $this->classIndexes[$routine->owner];
            $functions[] = new FunctionDescriptor(
                $this->symbolIndexes[$this->routineSymbolKind($routine) . ':' . $routine->symbol],
                $owner,
                match ($routine->kind) {
                    IR\RoutineKind::Constructor => FunctionDescriptor::CONSTRUCTOR,
                    IR\RoutineKind::Closure => FunctionDescriptor::CLOSURE,
                    default => FunctionDescriptor::ORDINARY,
                } | ($routine->typingMode->isWeak() ? FunctionDescriptor::WEAK : 0),
                $this->type($routine->returnType),
                array_map(fn (IR\Parameter $parameter): int => $this->type($parameter->type), $routine->parameters),
                array_map(fn (IR\Parameter $capture): int => $this->type($capture->type), $routine->captures),
                count($routine->locals),
                strlen($code),
                strlen($stream),
            );
            $code .= $stream;
            $locations[$index] = $body->locations;
        }
        $sections = ModuleCodec::encode(new Module(
            $this->constants,
            $this->symbols,
            array_map($this->classDescriptor(...), $this->classes),
            $functions,
            $code,
            array_keys($this->imports),
        ));
        return new Artifact($sections, $locations);
    }

    private function indexClass(IR\ClassDeclaration $class): void
    {
        $this->classIndexes[$class->symbol] = count($this->classes);
        $this->classes[] = $class;
        $this->symbol(Symbol::CLASS_, $class->symbol);
        $members = [...$class->properties, ...$class->methods];
        usort($members, static fn (IR\Node $left, IR\Node $right): int =>
            ($left->location->startOffset ?? PHP_INT_MAX) <=> ($right->location->startOffset ?? PHP_INT_MAX));
        foreach ($members as $member) {
            if ($member instanceof IR\Property) {
                $this->symbol(Symbol::PROPERTY, $class->symbol . '::' . $member->name);
            } else {
                $this->indexRoutine($member);
            }
        }
    }

    private function indexRoutine(IR\Routine $routine): void
    {
        $this->routineIndexes[$routine->symbol] = count($this->routines);
        $this->routines[] = $routine;
        $this->symbol($this->routineSymbolKind($routine), $routine->symbol);
        foreach ($routine->closures as $closure) {
            $this->indexRoutine($closure);
        }
    }

    private function routineSymbolKind(IR\Routine $routine): int
    {
        return match ($routine->kind) {
            IR\RoutineKind::Function => Symbol::FUNCTION_,
            IR\RoutineKind::Method, IR\RoutineKind::Constructor => Symbol::METHOD,
            IR\RoutineKind::Closure => Symbol::CLOSURE,
        };
    }

    private function symbol(int $kind, string $name): void
    {
        if (count($this->symbols) === 4096 || strlen($name) > 255) {
            throw new InvalidBytecode('Symbol table or qualified symbol name exceeds the profile limit.');
        }
        $this->symbolIndexes[$kind . ':' . $name] = count($this->symbols);
        $this->symbols[] = new Symbol($kind, $name);
    }

    private function classDescriptor(IR\ClassDeclaration $class): ClassDescriptor
    {
        $constructor = null;
        foreach ($class->methods as $method) {
            if ($method->kind === IR\RoutineKind::Constructor) {
                $constructor = $this->routineIndexes[$method->symbol];
                break;
            }
        }
        $properties = [];
        foreach ($class->properties as $property) {
            $properties[] = new PropertyDescriptor(
                $this->symbolIndexes[Symbol::PROPERTY . ':' . $class->symbol . '::' . $property->name],
                $this->type($property->type),
                match ($property->callbackShape) {
                    null => 0, IR\CallbackShape::Action => 1, IR\CallbackShape::Filter => 2,
                },
            );
        }
        return new ClassDescriptor($this->symbolIndexes[Symbol::CLASS_ . ':' . $class->symbol], $constructor, $properties);
    }

    private function type(IR\ValueType $type): int
    {
        return match ($type) {
            IR\ValueType::Void => Type::VOID,
            IR\ValueType::Bool => Type::BOOL,
            IR\ValueType::Int => Type::INT,
            IR\ValueType::String => Type::STRING,
            IR\ValueType::List => Type::LIST,
            IR\ValueType::Closure => Type::CLOSURE,
            default => throw new InvalidBytecode('Unsupported descriptor type ' . $type->value . '.'),
        };
    }

    private function indexImports(): void
    {
        $used = [];
        foreach ($this->routines as $routine) {
            foreach ($routine->blocks as $block) {
                foreach ($block->operations as $operation) {
                    $this->collectImports($operation, $used);
                }
                $this->collectImports($block->terminator, $used);
            }
        }
        $ids = array_keys($used);
        sort($ids, SORT_NUMERIC);
        foreach ($ids as $index => $id) {
            $this->imports[$id] = $index;
        }
    }

    /** @param array<int, true> $used */
    private function collectImports(IR\Node $node, array &$used): void
    {
        if ($node instanceof IR\NativeCall) {
            $used[Capability::id($node->capability->value)] = true;
        } elseif ($node instanceof IR\ThrowInvalidArgument) {
            $used[Capability::EXCEPTION] = true;
        }
        foreach (get_object_vars($node) as $child) {
            if ($child instanceof IR\Node) {
                $this->collectImports($child, $used);
            } elseif (is_array($child)) {
                foreach ($child as $item) {
                    if ($item instanceof IR\Node) {
                        $this->collectImports($item, $used);
                    }
                }
            }
        }
    }

    private function constant(null|bool|int|string $value): int
    {
        $key = serialize($value);
        if (isset($this->constantIndexes[$key])) {
            return $this->constantIndexes[$key];
        }
        $index = count($this->constants);
        if ($index === 4096) {
            throw new InvalidBytecode('Constant pool exceeds the profile limit.');
        }
        $this->constants[] = $value;
        return $this->constantIndexes[$key] = $index;
    }

    private function operation(FunctionEmission $body, IR\Operation $node): void
    {
        if ($node instanceof IR\StoreLocal) {
            $this->expression($body, $node->value);
            $body->emit($node->location, Opcode::LOCAL_SET, $node->slot);
        } elseif ($node instanceof IR\StoreProperty) {
            $this->expression($body, $node->property->receiver);
            $this->expression($body, $node->value);
            $body->emit($node->location, Opcode::PROPERTY_SET, $this->property($node->property));
        } elseif ($node instanceof IR\Discard) {
            $this->expression($body, $node->value);
            $body->emit($node->location, Opcode::POP);
        } else {
            throw new InvalidBytecode('Unsupported IR operation.');
        }
    }

    private function terminate(FunctionEmission $body, IR\Terminator $node, ?int $following): void
    {
        if ($node instanceof IR\Jump) {
            $body->branch($node->location, Opcode::JUMP, $node->target);
        } elseif ($node instanceof IR\Branch) {
            $this->expression($body, $node->condition);
            $this->boolean($body, $node->condition);
            $body->branch($node->location, Opcode::JUMP_IF_FALSE, $node->whenFalse);
            if ($node->whenTrue !== $following) {
                $body->branch($node->location, Opcode::JUMP, $node->whenTrue);
            }
        } elseif ($node instanceof IR\ReturnValue) {
            if ($node->value !== null) {
                $this->expression($body, $node->value);
            }
            $body->emit($node->location, Opcode::RETURN_, (int) ($node->value !== null));
        } elseif ($node instanceof IR\ThrowInvalidArgument) {
            $body->emit($node->location, Opcode::THROW_, $this->imports[Capability::EXCEPTION], $this->constant($node->message->value));
        } else {
            throw new InvalidBytecode('Unsupported IR terminator.');
        }
    }

    private function expression(FunctionEmission $body, IR\Expression $node): void
    {
        $location = $node->location;
        if ($node instanceof IR\Literal) {
            $body->emit($location, Opcode::CONST_, $this->constant($node->value));
        } elseif ($node instanceof IR\LocalRead) {
            $body->emit($location, Opcode::LOCAL_GET, $node->slot);
        } elseif ($node instanceof IR\Binary) {
            $this->expression($body, $node->left);
            $this->expression($body, $node->right);
            $body->emit($location, match ($node->operator) {
                IR\Operator::Identical => Opcode::IDENTICAL,
                IR\Operator::Concat => Opcode::CONCAT,
                IR\Operator::Add => Opcode::ADD,
                IR\Operator::Subtract => Opcode::SUB,
                IR\Operator::Multiply => Opcode::MUL,
            });
        } elseif ($node instanceof IR\BooleanNot) {
            $this->expression($body, $node->operand);
            $this->boolean($body, $node->operand);
            $this->negate($body, $location);
        } elseif ($node instanceof IR\ShortCircuit) {
            $this->shortCircuit($body, $node);
        } elseif ($node instanceof IR\ConditionalValue) {
            $this->conditionalValue($body, $node);
        } elseif ($node instanceof IR\ListValue) {
            $this->arguments($body, $node->items);
            $body->emit($location, Opcode::ARRAY_NEW, count($node->items));
        } elseif ($node instanceof IR\ListRead) {
            $this->expression($body, $node->list);
            $this->expression($body, $node->offset);
            $body->emit($node->offset->location, Opcode::POP);
            $body->emit($location, Opcode::ARRAY_GET, $node->index);
        } elseif ($node instanceof IR\PropertyRead) {
            $this->expression($body, $node->receiver);
            $body->emit($location, Opcode::PROPERTY_GET, $this->property($node));
        } elseif ($node instanceof IR\NativeCall) {
            $this->arguments($body, $node->arguments);
            $body->emit($location, Opcode::NATIVE_CALL, $this->imports[Capability::id($node->capability->value)], count($node->arguments));
        } elseif ($node instanceof IR\FunctionCall) {
            $this->arguments($body, $node->arguments);
            $body->emit($location, Opcode::FUNCTION_CALL, $this->routineIndexes[$node->target], count($node->arguments));
        } elseif ($node instanceof IR\MethodCall) {
            $this->expression($body, $node->receiver);
            $this->arguments($body, $node->arguments);
            $body->emit($location, Opcode::METHOD_CALL, $this->routineIndexes[$node->target], count($node->arguments));
        } elseif ($node instanceof IR\ObjectCreate) {
            $this->arguments($body, $node->arguments);
            $body->emit($location, Opcode::OBJECT_NEW, $this->classIndexes[$node->class], count($node->arguments));
        } elseif ($node instanceof IR\ClosureCreate) {
            $this->arguments($body, $node->captures);
            $body->emit($location, Opcode::CLOSURE_CREATE, $this->routineIndexes[$node->target]);
        } elseif ($node instanceof IR\MethodCallback) {
            $this->expression($body, $node->receiver);
            $body->emit($location, Opcode::METHOD_CALLBACK, $this->routineIndexes[$node->target]);
        } else {
            throw new InvalidBytecode('Unsupported IR expression.');
        }
    }

    private function shortCircuit(FunctionEmission $body, IR\ShortCircuit $node): void
    {
        $location = $node->location;
        $done = $body->expressionLabel();
        $this->expression($body, $node->left);
        $this->boolean($body, $node->left);
        // One copy is consumed by the branch. A skipped right operand leaves the other copy as the result.
        $body->emit($location, Opcode::DUP);
        if ($node->evaluateRightWhen) {
            $body->branch($location, Opcode::JUMP_IF_FALSE, $done);
        } else {
            $right = $body->expressionLabel();
            $body->branch($location, Opcode::JUMP_IF_FALSE, $right);
            $body->branch($location, Opcode::JUMP, $done);
            $body->mark($right);
        }
        $body->emit($location, Opcode::POP);
        $this->expression($body, $node->right);
        $this->boolean($body, $node->right);
        $body->mark($done);
    }

    private function conditionalValue(FunctionEmission $body, IR\ConditionalValue $node): void
    {
        $whenFalse = $body->expressionLabel();
        $done = $body->expressionLabel();
        $this->expression($body, $node->condition);
        if ($node->whenTrue === null) {
            $body->emit($node->location, Opcode::DUP);
        }
        $this->boolean($body, $node->condition);
        $body->branch($node->location, Opcode::JUMP_IF_FALSE, $whenFalse);
        if ($node->whenTrue !== null) {
            $this->expression($body, $node->whenTrue);
        }
        $body->branch($node->location, Opcode::JUMP, $done);
        $body->mark($whenFalse);
        if ($node->whenTrue === null) {
            $body->emit($node->location, Opcode::POP);
        }
        $this->expression($body, $node->whenFalse);
        $body->mark($done);
    }

    /** Convert the value already on top of the operand stack. */
    private function boolean(FunctionEmission $body, IR\Expression $value): void
    {
        $location = $value->location;
        switch ($value->type) {
            case IR\ValueType::Bool:
                return;
            case IR\ValueType::Null:
                $body->emit($location, Opcode::POP);
                $body->emit($location, Opcode::CONST_, $this->constant(false));
                return;
            case IR\ValueType::String:
                $nonempty = $body->expressionLabel();
                $done = $body->expressionLabel();
                $body->emit($location, Opcode::DUP);
                $body->emit($location, Opcode::CONST_, $this->constant(''));
                $body->emit($location, Opcode::IDENTICAL);
                $body->branch($location, Opcode::JUMP_IF_FALSE, $nonempty);
                $body->emit($location, Opcode::POP);
                $body->emit($location, Opcode::CONST_, $this->constant(false));
                $body->branch($location, Opcode::JUMP, $done);
                $body->mark($nonempty);
                $body->emit($location, Opcode::CONST_, $this->constant('0'));
                $body->emit($location, Opcode::IDENTICAL);
                $this->negate($body, $location);
                $body->mark($done);
                return;
            case IR\ValueType::Int:
                $body->emit($location, Opcode::CONST_, $this->constant(0));
                break;
            case IR\ValueType::List:
                $body->emit($location, Opcode::ARRAY_NEW, 0);
                break;
            default:
                throw new InvalidBytecode('Boolean conversion requires a closed value.');
        }
        $body->emit($location, Opcode::IDENTICAL);
        $this->negate($body, $location);
    }

    private function negate(FunctionEmission $body, SourceRange $location): void
    {
        $body->emit($location, Opcode::CONST_, $this->constant(false));
        $body->emit($location, Opcode::IDENTICAL);
    }

    private function property(IR\PropertyRead $node): int
    {
        return $this->symbolIndexes[Symbol::PROPERTY . ':' . $node->owner . '::' . $node->property];
    }

    /** @param list<IR\Expression> $arguments */
    private function arguments(FunctionEmission $body, array $arguments): void
    {
        foreach ($arguments as $argument) {
            $this->expression($body, $argument);
        }
    }
}

final class FunctionEmission
{
    private string $code = '';
    /** Expression labels are separate from the IR's nonnegative block IDs. */
    private int $nextExpressionLabel = -1;
    /** @var array<int, int> */
    private array $labels = [];
    /** @var array<int, int> */
    private array $fixups = [];
    /** @var array<int, SourceRange> */
    public array $locations = [];

    public function mark(int $block): void
    {
        $this->labels[$block] = strlen($this->code);
    }

    public function expressionLabel(): int
    {
        return $this->nextExpressionLabel--;
    }

    public function emit(SourceRange $location, int $opcode, int ...$operands): void
    {
        if (count($this->locations) >= 4096) {
            throw new InvalidBytecode('Function instruction limit exceeded at ' . $location->file . '.');
        }
        $this->locations[strlen($this->code)] = $location;
        $this->code .= Opcode::encode($opcode, $operands);
    }

    public function branch(SourceRange $location, int $opcode, int $label): void
    {
        $this->fixups[strlen($this->code) + 1] = $label;
        $this->emit($location, $opcode, 0);
    }

    public function finish(): string
    {
        foreach ($this->fixups as $operand => $label) {
            $target = $this->labels[$label] ?? null;
            if ($target === null || $target < $operand + 4) {
                throw new InvalidBytecode('Unresolved or backward branch label.');
            }
            $bytes = Wire::unsigned(4, $target);
            for ($index = 0; $index < 4; ++$index) {
                $this->code[$operand + $index] = $bytes[$index];
            }
        }
        return $this->code;
    }
}
