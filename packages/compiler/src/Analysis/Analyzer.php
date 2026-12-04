<?php
declare(strict_types=1);

namespace Spp\Compiler\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use Spp\Compiler\CompilationException;
use Spp\Compiler\Diagnostic;
use Spp\Compiler\DiagnosticCode;
use Spp\Compiler\IR\CallbackShape;
use Spp\Compiler\IR\Import;
use Spp\Compiler\IR\ImportKind;
use Spp\Compiler\IR\NativeCapability;
use Spp\Compiler\IR\Operator;
use Spp\Compiler\IR\Parameter;
use Spp\Compiler\IR\RoutineKind;
use Spp\Compiler\IR\ValueType;
use Spp\Compiler\NativePolicy;
use Spp\Compiler\Scope;
use Spp\Compiler\Source\ParsedSource;
use Spp\Compiler\SymbolName;
use Spp\Compiler\Typing;
use Spp\Compiler\Value;

final class Analyzer
{
    private const MAX_ROUTINES = 512;
    private const MAX_CLASSES = 128;
    private const MAX_PROPERTIES = 64;
    private const MAX_SLOTS = 64;
    private const MAX_ARGS = 16;
    private const MAX_STRING = 16_384;
    private const MAX_LIST = 256;

    /** @var array<string, ClassInfo> */
    private array $classes = [];
    /** @var array<string, RoutineInfo> */
    private array $functions = [];
    /** @var list<RoutineInfo> */
    private array $routines = [];
    /** @var list<Diagnostic> */
    private array $diagnostics = [];

    public function __construct(private readonly FeatureRegistry $registry, private readonly NativePolicy $policy)
    {
    }

    /** @param non-empty-list<ParsedSource> $files */
    public function analyze(array $files): CheckedProgram
    {
        $this->classes = $this->functions = $this->routines = $this->diagnostics = [];
        $modules = [];
        foreach ($files as $file) {
            try {
                $modules[] = $this->module($file);
            } catch (CompilationException $failure) {
                $this->record($failure);
            }
        }
        $this->rejectErrors();

        // Infer property shapes and constructor exits before checking code that uses instances.
        $invalidClasses = [];
        foreach ($this->classes as $class) {
            if (!$this->checkRoutine($class->methods['__construct'])) {
                $invalidClasses[$class->symbol] = true;
            }
        }
        foreach ($this->routines as $routine) {
            if (($routine->kind === RoutineKind::Function || $routine->kind === RoutineKind::Method)
                && !isset($invalidClasses[$routine->owner?->symbol ?? ''])) {
                $this->checkRoutine($routine);
            }
        }
        $this->rejectErrors();
        $this->checkCalls();
        return new CheckedProgram($modules);
    }

    private function module(ParsedSource $file): ModuleInfo
    {
        // Syntax inspection admits only one named namespace after any file directive.
        $namespace = $file->statements[array_key_last($file->statements)];
        $name = $namespace->name->toString();
        $this->require($file, $namespace->name, SymbolName::isQualified($name), 'namespace', 'Use an ASCII namespace name.', DiagnosticCode::Declaration);
        $imports = [];
        $aliases = [];
        $declarations = [];
        foreach ($namespace->stmts as $statement) {
            if ($statement instanceof Stmt\Use_) {
                $kind = $statement->type === Stmt\Use_::TYPE_FUNCTION ? ImportKind::FunctionAlias : ImportKind::ClassAlias;
                foreach ($statement->uses as $use) {
                    $alias = $use->getAlias()->toString();
                    $target = $use->name->toString();
                    $this->require($file, $use, SymbolName::isIdentifier($alias) && SymbolName::isQualified($target),
                        'namespace', 'Use ASCII names in an import.', DiagnosticCode::Declaration);
                    $import = new Import($file->location($use), $kind, $alias, $target);
                    $aliases[$kind->value][strtolower($alias)] = $import;
                    $imports[] = $import;
                }
            } elseif ($statement instanceof Stmt\Function_ || $statement instanceof Stmt\Class_) {
                $declarations[] = $statement;
            }
        }

        foreach ($declarations as &$declaration) {
            $node = $declaration;
            $shortName = $node->name->toString();
            $symbol = $node->namespacedName->toString();
            $key = strtolower($symbol);
            $kind = $node instanceof Stmt\Class_ ? ImportKind::ClassAlias : ImportKind::FunctionAlias;
            $this->require($file, $node->name, SymbolName::isIdentifier($shortName),
                $kind === ImportKind::ClassAlias ? 'class' : 'function', 'Declare an ASCII identifier.', DiagnosticCode::Declaration);
            $this->require($file, $node->name, !isset($aliases[$kind->value][strtolower($shortName)]),
                'namespace', 'The declaration conflicts with an import alias in this file.', DiagnosticCode::Declaration);
            if ($node instanceof Stmt\Class_) {
                $this->require($file, $node->name, !isset($this->classes[$key]),
                    'class', 'This class is already declared in the selected module.', DiagnosticCode::Declaration);
                $this->require($file, $node->name, count($this->classes) < self::MAX_CLASSES,
                    'class', 'Reduce the number of selected classes.', DiagnosticCode::Limit);
                $this->require($file, $node->name, !in_array(strtolower($shortName), [
                    'int', 'float', 'bool', 'string', 'true', 'false', 'null', 'void', 'iterable', 'object',
                    'resource', 'mixed', 'never', 'self', 'static', 'parent',
                ], true), 'class', 'Choose a class name that PHP does not reserve.', DiagnosticCode::Declaration);
                $declaration = $this->classes[$key] = $this->classDeclaration($file, $node, $symbol);
            } else {
                $this->require($file, $node->name, !isset($this->functions[$key]),
                    'function', 'This function is already declared in the selected module.', DiagnosticCode::Declaration);
                $declaration = $this->functions[$key] = $this->signature($file, $node, $symbol, RoutineKind::Function);
            }
        }
        unset($declaration);
        return new ModuleInfo($file, $namespace, $imports, $declarations);
    }

    private function classDeclaration(ParsedSource $file, Stmt\Class_ $node, string $symbol): ClassInfo
    {
        $class = new ClassInfo($file, $node, $symbol);
        foreach ($node->stmts as $member) {
            if ($member instanceof Stmt\Property) {
                $type = $this->propertyType($file, $member);
                foreach ($member->props as $property) {
                    $name = $property->name->toString();
                    $this->require($file, $property, SymbolName::isIdentifier($name) && !isset($class->properties[$name]),
                        'property', 'Use a unique ASCII property name.', DiagnosticCode::Declaration);
                    $this->require($file, $property, count($class->properties) < self::MAX_PROPERTIES,
                        'property', 'Reduce the number of declared properties.', DiagnosticCode::Limit);
                    $class->properties[$name] = new PropertyInfo($property, $name, $type);
                }
            } elseif ($member instanceof Stmt\ClassConst) {
                foreach ($member->consts as $constant) {
                    $name = $constant->name->toString();
                    $this->require($file, $constant->name, SymbolName::isIdentifier($name)
                        && strtolower($name) !== 'class' && !isset($class->constants[$name]), 'class-constant',
                        'Declare a unique, valid class constant name.', DiagnosticCode::Declaration);
                    $value = $constant->value;
                    $this->require($file, $value, $value instanceof Scalar\Int_ || $value instanceof Scalar\String_
                        || ($value instanceof Expr\UnaryMinus && $value->expr instanceof Scalar\Int_), 'class-constant',
                        'Initialize the class constant with an integer or string literal.');
                    if ($value instanceof Scalar\String_) {
                        $this->require($file, $value, strlen($value->value) <= self::MAX_STRING, 'class-constant',
                            'Reduce the size of the class constant.', DiagnosticCode::Limit);
                    }
                    $class->constants[$name] = $value instanceof Expr\UnaryMinus ? -$value->expr->value : $value->value;
                }
            } elseif ($member instanceof Stmt\ClassMethod) {
                $name = $member->name->toString();
                $key = strtolower($name);
                $this->require($file, $member->name, SymbolName::isIdentifier($name) && !isset($class->methods[$key]),
                    'method', 'Use a unique ASCII method name.', DiagnosticCode::Declaration);
                $this->require($file, $member->name, !str_starts_with($key, '__') || $key === '__construct',
                    'magic-method', 'Only __construct is supported among magic methods.');
                $kind = $key === '__construct' ? RoutineKind::Constructor : RoutineKind::Method;
                $class->methods[$key] = $this->signature($file, $member, $symbol . '::' . $name, $kind, $class);
            }
        }
        $this->require($file, $node, isset($class->methods['__construct']), 'constructor', 'Declare a public constructor for the protected class.');
        return $class;
    }

    private function propertyType(ParsedSource $file, Stmt\Property $property): ValueType
    {
        $type = $property->type;
        if ($type instanceof Node\Identifier && strtolower($type->toString()) === 'string') {
            return ValueType::String;
        }
        $resolved = $type instanceof Name ? $type->getAttribute('resolvedName') : null;
        $this->require($file, $property, $resolved instanceof Name && strtolower($resolved->toString()) === 'closure',
            'property', 'Declare the property as string or explicitly resolve it to \Closure.');
        return ValueType::Closure;
    }

    /** @param list<Parameter> $captures */
    private function signature(
        ParsedSource $file,
        Stmt\Function_|Stmt\ClassMethod|Expr\Closure $node,
        string $symbol,
        RoutineKind $kind,
        ?ClassInfo $owner = null,
        array $captures = [],
    ): RoutineInfo {
        $this->require($file, $node, count($node->params) <= self::MAX_ARGS, 'type', 'Reduce the number of parameters.', DiagnosticCode::Limit);
        $parameters = [];
        $parameterNames = array_fill_keys(array_map(static fn (Parameter $parameter): string => $parameter->name, $captures), true);
        foreach ($node->params as $parameter) {
            $name = $parameter->var->name;
            $this->require($file, $parameter, SymbolName::isLocal($name) && !isset($parameterNames[$name]),
                'type', 'Use a unique ASCII parameter name that does not conflict with a capture or reserved variable.', DiagnosticCode::Declaration);
            $parameterNames[$name] = true;
            $parameters[] = new Parameter($file->location($parameter), $name, $this->declaredType($file, $parameter, $parameter->type, false));
        }
        if ($kind === RoutineKind::Constructor) {
            $this->require($file, $node, $node->returnType === null, 'constructor', 'A constructor must omit its return type.', DiagnosticCode::Declaration);
            $result = ValueType::Void;
        } else {
            $result = $this->declaredType($file, $node, $node->returnType, true);
        }
        $routine = new RoutineInfo($file, $node, $symbol, $kind, $owner, $parameters, $captures, $result);
        $this->require($file, $node, count($this->routines) < self::MAX_ROUTINES, 'function', 'Reduce the number of functions, methods, or closures.', DiagnosticCode::Limit);
        $this->routines[] = $routine;
        return $routine;
    }

    private function declaredType(ParsedSource $file, Node $node, ?Node $type, bool $return): ValueType
    {
        $value = $type instanceof Node\Identifier ? ValueType::tryFrom(strtolower($type->toString())) : null;
        $allowed = [ValueType::Bool, ValueType::Int, ValueType::String, ValueType::List];
        if ($return) {
            $allowed[] = ValueType::Void;
        }
        $this->require($file, $type ?? $node, in_array($value, $allowed, true),
            'type', 'Declare a supported parameter or return type.', DiagnosticCode::Declaration);
        return $value;
    }

    private function checkRoutine(RoutineInfo $routine): bool
    {
        try {
            $this->body($routine);
            return true;
        } catch (CompilationException $failure) {
            $this->record($failure);
            return false;
        }
    }

    private function body(RoutineInfo $routine): void
    {
        $scope = new Scope();
        if ($routine->owner !== null) {
            $routine->addSlot('this');
            $scope->locals['this'] = new Value(ValueType::Object, class: $routine->owner->symbol);
            if ($routine->kind !== RoutineKind::Constructor) {
                foreach ($routine->owner->properties as $name => $property) {
                    $scope->properties[$name] = new Value($property->type, shape: $property->shape);
                }
            }
        }
        foreach ([...$routine->parameters, ...$routine->captures] as $parameter) {
            $routine->addSlot($parameter->name);
            $scope->locals[$parameter->name] = new Value($parameter->type);
        }
        $exit = $this->statements($routine, $routine->node->stmts, $scope);
        if ($exit !== null) {
            $this->require($routine->file, $routine->node, $routine->result === ValueType::Void,
                'flow', 'Every normal path must return a value of the declared type.');
            $this->initialized($routine, $routine->node, $exit);
            $routine->fallsThrough = true;
        }

        if ($routine->kind === RoutineKind::Constructor) {
            foreach ($routine->owner->properties as $property) {
                $this->require($routine->file, $property->node, $property->type !== ValueType::Closure || $property->shape !== null,
                    'closure', 'The constructor must establish the callback shape of each closure property.');
            }
        }
    }

    /** @param list<Stmt> $statements */
    private function statements(RoutineInfo $routine, array $statements, ?Scope $scope): ?Scope
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Nop) {
                continue;
            }
            $this->require($routine->file, $statement, $scope !== null, 'flow', 'Remove the unreachable statement.');
            if ($statement instanceof Stmt\Block) {
                $scope = $this->statements($routine, $statement->stmts, $scope);
            } elseif ($statement instanceof Stmt\If_) {
                $condition = $this->expression($routine, $scope, $statement->cond);
                $this->require($routine->file, $statement->cond, $condition->value->type->isClosed(),
                    'flow', 'An if condition must have a closed PHP value.');
                $branches = [$this->statements($routine, $statement->stmts, clone $scope)];
                foreach ($statement->elseifs as $elseif) {
                    $condition = $this->expression($routine, clone $scope, $elseif->cond);
                    $this->require($routine->file, $elseif->cond, $condition->value->type->isClosed(),
                        'flow', 'An elseif condition must have a closed PHP value.');
                    $branches[] = $this->statements($routine, $elseif->stmts, clone $scope);
                }
                $branches[] = $this->statements($routine, $statement->else?->stmts ?? [], clone $scope);
                $scope = null;
                foreach ($branches as $branch) {
                    if ($branch !== null) {
                        $scope = $scope === null ? $branch : $scope->join($branch);
                    }
                }
            } elseif ($statement instanceof Stmt\Return_) {
                $value = $statement->expr === null ? null : $this->expression($routine, $scope, $statement->expr);
                $actual = $value?->value->type;
                $matches = $routine->result === ValueType::Void
                    ? $value === null
                    : ($actual === $routine->result || ($routine->file->typingMode->isWeak()
                        && $actual !== null && Typing::coercible($actual, $routine->result)));
                $this->require($routine->file, $statement, $matches, 'flow',
                    $routine->file->typingMode->isWeak()
                        ? 'Return a value convertible to the declared type.'
                        : 'Return a value that matches the declared type.');
                $this->initialized($routine, $statement, $scope);
                $scope = null;
            } elseif ($statement instanceof Stmt\Expression) {
                $expression = $statement->expr;
                if ($expression instanceof Expr\Assign) {
                    $this->assignment($routine, $scope, $expression);
                } elseif ($expression instanceof Expr\Throw_) {
                    $this->throwExpression($routine, $scope, $expression);
                    $scope = null;
                } else {
                    $value = $this->expression($routine, $scope, $expression)->value;
                    $this->require($routine->file, $expression, $value->type !== ValueType::Closure,
                        'closure', 'Store the closure in a declared callback property or pass it to an approved hook.');
                }
            } else {
                throw new \LogicException('Unhandled checked statement.');
            }
        }
        return $scope;
    }

    private function initialized(RoutineInfo $routine, Node $exit, Scope $scope): void
    {
        if ($routine->kind === RoutineKind::Constructor) {
            foreach ($routine->owner->properties as $name => $property) {
                $this->require($routine->file, $exit, isset($scope->properties[$name]), 'constructor',
                    'Initialize $this->' . $property->name . ' before this constructor exit.');
            }
        }
    }

    private function assignment(RoutineInfo $routine, Scope $scope, Expr\Assign $assignment): void
    {
        $value = $this->expression($routine, $scope, $assignment->expr)->value;
        $target = $assignment->var;
        if ($target instanceof Expr\Variable) {
            $this->require($routine->file, $target, SymbolName::isLocal($target->name),
                'local', 'Assign to an ordinary named local variable.');
            $this->require($routine->file, $assignment, $value->type !== ValueType::Closure,
                'closure', 'Store the closure in a declared callback property or pass it to an approved hook.');
            $routine->addSlot($target->name);
            $this->require($routine->file, $target, count($routine->slots) <= self::MAX_SLOTS,
                'local', 'Reduce the number of local slots.', DiagnosticCode::Limit);
            $scope->locals[$target->name] = $value;
            return;
        }
        $routine->expressions[$target] = $this->property($routine, $scope, $target, $value);
    }

    private function throwExpression(RoutineInfo $routine, Scope $scope, Expr\Throw_ $throw): void
    {
        $new = $throw->expr;
        $arg = $new instanceof Expr\New_ && count($new->args) === 1 ? $new->args[0]->value : null;
        $this->require($routine->file, $throw, $routine->kind === RoutineKind::Constructor
            && $new instanceof Expr\New_ && $new->class instanceof Name\FullyQualified
            && strtolower($new->class->toString()) === 'invalidargumentexception'
            && $arg instanceof Scalar\String_, 'exception', 'Use throw new \InvalidArgumentException with one string literal in the constructor.');
        $this->require($routine->file, $arg, $this->policy->permitsException($arg->value),
            'exception', 'This public exception message is absent from the product policy.');
        $this->expression($routine, $scope, $arg);
        $routine->hasThrow = true;
    }

    private function expression(RoutineInfo $routine, Scope $scope, Expr $expr): ExpressionInfo
    {
        return $routine->expressions[$expr] = match (true) {
            $expr instanceof Scalar\Int_ => new ExpressionInfo(Value::integer($expr->value)),
            $expr instanceof Scalar\String_ => $this->string($routine, $expr),
            $expr instanceof Expr\ConstFetch => $this->keyword($routine, $expr),
            $expr instanceof Expr\ClassConstFetch => $this->classConstant($routine, $expr),
            $expr instanceof Expr\UnaryMinus => new ExpressionInfo(Value::integer(-$expr->expr->value)),
            $expr instanceof Expr\BooleanNot => $this->booleanNot($routine, $scope, $expr),
            $expr instanceof Expr\Ternary => $this->ternary($routine, $scope, $expr),
            $expr instanceof Expr\Variable => $this->local($routine, $scope, $expr),
            $expr instanceof Expr\BinaryOp => $this->binary($routine, $scope, $expr),
            $expr instanceof Expr\Array_ => $this->listValue($routine, $scope, $expr),
            $expr instanceof Expr\ArrayDimFetch => $this->listRead($routine, $scope, $expr),
            $expr instanceof Expr\PropertyFetch => $this->property($routine, $scope, $expr),
            $expr instanceof Expr\FuncCall => $this->functionCall($routine, $scope, $expr),
            $expr instanceof Expr\MethodCall => $this->methodCall($routine, $scope, $expr),
            $expr instanceof Expr\New_ => $this->construct($routine, $scope, $expr),
            $expr instanceof Expr\Closure => $this->closure($routine, $scope, $expr),
            default => throw new \LogicException('Unhandled checked expression.'),
        };
    }

    private function string(RoutineInfo $routine, Scalar\String_ $expr): ExpressionInfo
    {
        $this->require($routine->file, $expr, strlen($expr->value) <= self::MAX_STRING,
            'literal.scalar', 'Reduce the size of the string literal.', DiagnosticCode::Limit);
        return new ExpressionInfo(new Value(ValueType::String));
    }

    private function keyword(RoutineInfo $routine, Expr\ConstFetch $expr): ExpressionInfo
    {
        $name = strtolower($expr->name->toString());
        $this->require($routine->file, $expr, ($expr->name->isUnqualified() || $expr->name instanceof Name\FullyQualified)
            && in_array($name, ['true', 'false', 'null'], true), 'constant', 'Use true, false, null, or a supported literal.');
        return new ExpressionInfo(new Value($name === 'null' ? ValueType::Null : ValueType::Bool));
    }

    private function classConstant(RoutineInfo $routine, Expr\ClassConstFetch $expr): ExpressionInfo
    {
        $name = $expr->name->toString();
        $className = $expr->class->toString();
        $class = match (strtolower($className)) {
            'self' => $routine->owner?->symbol,
            'parent', 'static' => null,
            default => ($expr->class->getAttribute('resolvedName') ?? $expr->class)->toString(),
        };
        $this->require($routine->file, $expr->class, $class !== null, 'class-constant',
            'Use a statically resolved class or self inside a class.');
        if (strtolower($name) === 'class') {
            $this->require($routine->file, $expr, SymbolName::isQualified($class), 'class-constant',
                'Use a qualified ASCII class name.');
            return new ExpressionInfo(new Value(ValueType::String), constant: $class);
        }
        $literal = $this->classes[strtolower($class)]->constants[$name] ?? null;
        $this->require($routine->file, $expr, $literal !== null, 'class-constant',
            'Read a case-sensitive literal constant declared by a selected class.');
        return new ExpressionInfo(is_int($literal) ? Value::integer($literal) : new Value(ValueType::String),
            constant: $literal);
    }

    private function local(RoutineInfo $routine, Scope $scope, Expr\Variable $expr): ExpressionInfo
    {
        $name = $expr->name;
        $this->require($routine->file, $expr, $name === 'this' || SymbolName::isLocal($name),
            'local', 'Use an ASCII local name. PHP superglobals are outside this profile.');
        $this->require($routine->file, $expr, isset($scope->locals[$name]), 'local',
            'Initialize $' . $name . ' with a consistent type on every incoming path.');
        return new ExpressionInfo($scope->locals[$name], index: $routine->slots[$name]);
    }

    private function binary(RoutineInfo $routine, Scope $scope, Expr\BinaryOp $expr): ExpressionInfo
    {
        if ($expr instanceof Expr\BinaryOp\BooleanAnd || $expr instanceof Expr\BinaryOp\BooleanOr
            || $expr instanceof Expr\BinaryOp\LogicalAnd || $expr instanceof Expr\BinaryOp\LogicalOr) {
            $left = $this->expression($routine, $scope, $expr->left);
            $right = $this->expression($routine, $scope, $expr->right);
            $this->require($routine->file, $expr->left, $left->value->type->isClosed(),
                'operator', 'The left operand of a short-circuit operator must have a closed PHP value.');
            $this->require($routine->file, $expr->right, $right->value->type->isClosed(),
                'operator', 'The right operand of a short-circuit operator must have a closed PHP value.');
            return new ExpressionInfo(new Value(ValueType::Bool), effectful: $left->effectful || $right->effectful);
        }
        $left = $this->passive($routine, $scope, $expr->left, 'operator');
        $right = $this->passive($routine, $scope, $expr->right, 'operator');
        $operator = $expr instanceof Expr\BinaryOp\NotIdentical ? Operator::Identical : Operator::from($expr->getOperatorSigil());
        $value = $left->binary($operator, $right);
        $this->require($routine->file, $expr, $value !== null, 'operator', match ($operator) {
            Operator::Identical => 'Strict identity compares only closed PHP values.',
            Operator::Concat => 'Concatenate two proven strings.',
            default => 'Use integer operands with bounds that prove the result cannot overflow.',
        });
        return new ExpressionInfo($value);
    }

    private function booleanNot(RoutineInfo $routine, Scope $scope, Expr\BooleanNot $expr): ExpressionInfo
    {
        $operand = $this->expression($routine, $scope, $expr->expr);
        $this->require($routine->file, $expr->expr, $operand->value->type->isClosed(),
            'operator', 'Negate a closed PHP value.');
        return new ExpressionInfo(new Value(ValueType::Bool), effectful: $operand->effectful);
    }

    private function ternary(RoutineInfo $routine, Scope $scope, Expr\Ternary $expr): ExpressionInfo
    {
        $condition = $this->expression($routine, $scope, $expr->cond);
        $this->require($routine->file, $expr->cond, $condition->value->type->isClosed(),
            'operator', 'A ternary condition must have a closed PHP value.');
        $whenTrue = $expr->if === null ? $condition
            : $this->expression($routine, $scope, $expr->if);
        $whenFalse = $this->expression($routine, $scope, $expr->else);
        $remaining = 4096;
        $value = $whenTrue->value->join($whenFalse->value, $remaining);
        $this->require($routine->file, $expr, $value !== null && $value->type->isClosed(),
            'operator', 'Both ternary arms must produce the same closed type.');
        return new ExpressionInfo($value, effectful: $condition->effectful || $whenTrue->effectful || $whenFalse->effectful);
    }

    private function listValue(RoutineInfo $routine, Scope $scope, Expr\Array_ $expr): ExpressionInfo
    {
        $this->require($routine->file, $expr, count($expr->items) <= self::MAX_LIST, 'list', 'Reduce the number of list elements.', DiagnosticCode::Limit);
        $items = [];
        foreach ($expr->items as $item) {
            $items[] = $this->passive($routine, $scope, $item->value, 'list');
        }
        $value = Value::closedList($items);
        $this->require($routine->file, $expr, $value !== null, 'list', 'Use only closed values and nested lists with a proven depth within the list limit.');
        return new ExpressionInfo($value);
    }

    private function listRead(RoutineInfo $routine, Scope $scope, Expr\ArrayDimFetch $expr): ExpressionInfo
    {
        $list = $this->passive($routine, $scope, $expr->var, 'list');
        $offset = $this->passive($routine, $scope, $expr->dim, 'list');
        $index = $offset->min;
        $this->require($routine->file, $expr, $list->type === ValueType::List && $index !== null
            && $index === $offset->max && isset($list->items[$index]), 'list', 'Read a statically proven present integer offset.');
        return new ExpressionInfo($list->items[$index], index: $index);
    }

    private function passive(RoutineInfo $routine, Scope $scope, Expr $expr, string $feature): Value
    {
        $info = $this->expression($routine, $scope, $expr);
        $this->require($routine->file, $expr, !$info->effectful, $feature,
            'Evaluate the effectful expression in a preceding standalone assignment.');
        return $info->value;
    }

    private function property(RoutineInfo $routine, Scope $scope, Expr\PropertyFetch $expr, ?Value $store = null): ExpressionInfo
    {
        $receiver = $this->expression($routine, $scope, $expr->var)->value;
        $name = $expr->name->toString();
        $property = $routine->owner?->properties[$name] ?? null;
        $this->require($routine->file, $expr, $property !== null && $receiver->class === $routine->owner->symbol,
            'dynamic-property', 'Access a declared private property from its owning class.');
        $onThis = $expr->var->name === 'this';
        $constructor = $routine->kind === RoutineKind::Constructor;
        $this->require($routine->file, $expr, !$constructor || $onThis,
            'constructor', 'A constructor can only access its own instance properties.');
        if ($store !== null) {
            $matches = $store->type === $property->type
                || ($routine->file->typingMode->isWeak() && Typing::coercible($store->type, $property->type));
            $this->require($routine->file, $expr, $matches, 'property',
                $routine->file->typingMode->isWeak()
                    ? 'Assign a value convertible to the declared property type.'
                    : 'Assign the declared property type.');
            if ($property->type === ValueType::Closure) {
                $property->shape ??= $store->shape;
                $this->require($routine->file, $expr, $store->shape !== null && $store->shape === $property->shape,
                    'closure', 'A closure property must keep the same callback signature on every write.');
            }
            if ($onThis) {
                $scope->properties[$name] = new Value($property->type, shape: $property->shape);
            }
        } elseif ($onThis) {
            $this->require($routine->file, $expr, isset($scope->properties[$name]),
                'property', 'Initialize this property before reading it.');
        }
        return new ExpressionInfo(new Value($property->type, shape: $property->shape), target: $routine->owner->symbol);
    }

    private function functionCall(RoutineInfo $routine, Scope $scope, Expr\FuncCall $expr): ExpressionInfo
    {
        $this->allowCalls($routine, $expr);
        $name = $expr->name;
        $explicit = $name->getAttribute('resolvedName');
        $resolved = $explicit ?? $name->getAttribute('namespacedName') ?? $name;
        $key = strtolower($resolved->toString());
        if (isset($this->functions[$key])) {
            return $this->protectedCall($routine, $scope, $expr, $this->functions[$key]);
        }
        $capability = NativeCapability::tryFrom($key);
        if ($explicit !== null && $capability !== null && $capability !== NativeCapability::InvalidArgument) {
            return $this->nativeCall($routine, $scope, $expr, $capability);
        }
        $this->fail($routine->file, $name, 'function',
            'The call has no selected declaration or explicit approved native import.',
            suggestion: 'Select the declaration or use an approved fully qualified function or use function alias.');
    }

    private function methodCall(RoutineInfo $routine, Scope $scope, Expr\MethodCall $expr): ExpressionInfo
    {
        $this->allowCalls($routine, $expr);
        $receiver = $this->expression($routine, $scope, $expr->var)->value;
        $class = $this->classes[strtolower($receiver->class ?? '')] ?? null;
        $method = $class?->methods[strtolower($expr->name->toString())] ?? null;
        $this->require($routine->file, $expr, $method !== null && $method->kind === RoutineKind::Method,
            'method', 'Use a proven receiver and a declared public instance method.');
        return $this->protectedCall($routine, $scope, $expr, $method);
    }

    private function construct(RoutineInfo $routine, Scope $scope, Expr\New_ $expr): ExpressionInfo
    {
        $this->allowCalls($routine, $expr);
        $name = $expr->class->getAttribute('resolvedName') ?? $expr->class;
        $key = strtolower($name->toString());
        $class = $this->classes[$key] ?? null;
        $this->require($routine->file, $expr, $class !== null || str_contains($key, '\\') || !str_starts_with($key, 'reflection'),
            'reflection', 'Reflection is outside protected source.');
        $this->require($routine->file, $expr, $class !== null, 'class', 'Construct a selected concrete class.');
        $this->protectedCall($routine, $scope, $expr, $class->methods['__construct']);
        return new ExpressionInfo(new Value(ValueType::Object, class: $class->symbol), true, $class->symbol);
    }

    private function allowCalls(RoutineInfo $routine, Expr $site): void
    {
        $this->require($routine->file, $site, $routine->kind !== RoutineKind::Constructor, 'constructor',
            'Constructors cannot invoke calls or construct objects.');
    }

    private function protectedCall(
        RoutineInfo $routine,
        Scope $scope,
        Expr\FuncCall|Expr\MethodCall|Expr\New_ $expr,
        RoutineInfo $target,
    ): ExpressionInfo {
        $this->require($routine->file, $expr, count($expr->args) === count($target->parameters),
            'function', 'Pass exactly the declared number of positional arguments.');
        foreach ($expr->args as $index => $arg) {
            $value = $this->passive($routine, $scope, $arg->value, 'function');
            $expected = $target->parameters[$index]->type;
            $matches = $value->type === $expected
                || ($routine->file->typingMode->isWeak() && Typing::coercible($value->type, $expected));
            $this->require($routine->file, $arg, $matches, 'type',
                $routine->file->typingMode->isWeak()
                    ? 'Pass a value convertible to the declared argument type.'
                    : 'Pass the declared argument type without coercion.');
        }
        $routine->calls[] = new CallEdge($target, $expr, $expr instanceof Expr\New_);
        return new ExpressionInfo(new Value($target->result === ValueType::Void ? ValueType::Null : $target->result), true, $target->symbol);
    }

    private function nativeCall(RoutineInfo $routine, Scope $scope, Expr\FuncCall $expr, NativeCapability $capability): ExpressionInfo
    {
        $this->require($routine->file, $expr, count($expr->args) === $capability->arity(),
            'native-import', 'Pass the explicit arguments for this native capability.');
        $hook = $expr->args[0]->value;
        $this->require($routine->file, $hook, $hook instanceof Scalar\String_ && $this->policy->permitsHook($capability, $hook->value),
            'native-import', 'Use a literal name authorized for this capability.');
        $this->expression($routine, $scope, $hook);
        if ($capability === NativeCapability::DeleteTransient) {
            return new ExpressionInfo(new Value($capability->returnType()), true, $capability);
        }
        $argument = $expr->args[1]->value;
        $shape = $capability->callbackShape();
        if ($shape === null) {
            $value = $this->passive($routine, $scope, $argument, 'native-import');
            $this->require($routine->file, $argument, $value->type === ValueType::String,
                'type', 'Dispatch a string. WordPress forwards the payload without scalar coercion.');
        } else {
            $callback = $this->callback($routine, $scope, $argument);
            $this->require($routine->file, $argument, $callback->shape === $shape,
                'callback', 'Select a callback with the signature required by the hook.');
            $priority = $expr->args[2]->value;
            $priorityValue = $this->passive($routine, $scope, $priority, 'native-import');
            $this->require($routine->file, $priority, $priorityValue->type === ValueType::Int,
                'type', 'Provide an integer priority. WordPress does not bind the priority as a typed parameter.');
            if (isset($expr->args[3])) {
                $accepted = $expr->args[3]->value;
                $value = $this->passive($routine, $scope, $accepted, 'callback');
                $arity = $shape === CallbackShape::Action ? 0 : 2;
                $this->require($routine->file, $accepted, $value->min === $arity && $value->max === $arity,
                    'callback', 'Set the accepted argument count to ' . $arity . ' for this callback.');
            }
        }
        return new ExpressionInfo(new Value($capability->returnType()), true, $capability);
    }

    private function callback(RoutineInfo $routine, Scope $scope, Expr $expr): Value
    {
        if ($expr instanceof Expr\Array_ && count($expr->items) === 2) {
            $receiver = $expr->items[0]->value;
            $methodName = $expr->items[1]->value;
            $this->require($routine->file, $expr, $receiver instanceof Expr\Variable && $receiver->name === 'this'
                && $routine->owner !== null && $methodName instanceof Scalar\String_, 'callback',
                'A method callback must have the form [$this, literalMethodName].');
            $method = $routine->owner->methods[strtolower($methodName->value)] ?? null;
            $this->require($routine->file, $methodName, $method !== null && $method->kind === RoutineKind::Method
                && $methodName->value === $method->node->name->toString(), 'callback',
                'Use the exact declared spelling of the public callback method.');
            $this->expression($routine, $scope, $receiver);
            $value = new Value(ValueType::MethodCallback, shape: CallbackShape::of($method->parameters, $method->result));
            $routine->expressions[$expr] = new ExpressionInfo($value, target: $method->symbol);
            return $value;
        }
        $info = $this->expression($routine, $scope, $expr);
        $this->require($routine->file, $expr, $info->value->type === ValueType::Closure
            && (!$info->effectful || $expr instanceof Expr\Closure), 'callback', 'Pass an approved closure or a literal method callback.');
        return $info->value;
    }

    private function closure(RoutineInfo $routine, Scope $scope, Expr\Closure $expr): ExpressionInfo
    {
        $this->require($routine->file, $expr, count($expr->uses) <= self::MAX_ARGS, 'closure', 'Reduce the number of captured values.', DiagnosticCode::Limit);
        $captures = [];
        $seen = [];
        foreach ($expr->uses as $use) {
            $name = $use->var->name;
            $this->require($routine->file, $use, SymbolName::isLocal($name) && !isset($seen[$name]),
                'closure', 'Use a unique ordinary local for each capture.', DiagnosticCode::Declaration);
            $seen[$name] = true;
            $this->require($routine->file, $use, $this->expression($routine, $scope, $use->var)->value->type === ValueType::String,
                'closure', 'Capture an initialized string by value.');
            $captures[] = new Parameter($routine->file->location($use), $name, ValueType::String);
        }
        $symbol = $routine->symbol . '#' . count($routine->closures);
        $closure = $this->signature($routine->file, $expr, $symbol, RoutineKind::Closure, captures: $captures);
        $shape = CallbackShape::of($closure->parameters, $closure->result);
        $this->require($routine->file, $expr, $shape !== null, 'closure', 'Use the approved action or filter callback signature.');
        $routine->closures[$expr] = $closure;
        $this->body($closure);
        return new ExpressionInfo(new Value(ValueType::Closure, shape: $shape), true, $closure->symbol);
    }

    private function checkCalls(): void
    {
        $active = [];
        $done = [];
        foreach ($this->routines as $routine) {
            if (!isset($done[$routine->symbol])) {
                $this->visitCalls($routine, $active, $done);
            }
        }
    }

    /** @param array<string, true> $active @param array<string, true> $done */
    private function visitCalls(RoutineInfo $routine, array &$active, array &$done): void
    {
        $active[$routine->symbol] = true;
        foreach ($routine->calls as $edge) {
            $symbol = $edge->target->symbol;
            $this->require($routine->file, $edge->site, !isset($active[$symbol]), 'function', 'Remove the recursive protected call cycle.');
            $this->require($routine->file, $edge->site, !$edge->construction || !$edge->target->hasThrow,
                'exception', 'Invoke this throw-enabled constructor only through a trusted host entry.');
            if (!isset($done[$symbol])) {
                $this->visitCalls($edge->target, $active, $done);
            }
        }
        unset($active[$routine->symbol]);
        $done[$routine->symbol] = true;
    }

    private function require(
        ParsedSource $file,
        Node $node,
        bool $condition,
        string $feature,
        string $message,
        DiagnosticCode $code = DiagnosticCode::UnsupportedSemantics,
    ): void {
        if (!$condition) {
            $this->fail($file, $node, $feature, $message, $code);
        }
    }

    private function fail(
        ParsedSource $file,
        Node $node,
        string $feature,
        string $message,
        DiagnosticCode $code = DiagnosticCode::UnsupportedSemantics,
        ?string $suggestion = null,
    ): never {
        throw new CompilationException([
            new Diagnostic($code, $message, $file->location($node), $feature, $this->registry->get($feature)->constraints, $suggestion),
        ]);
    }

    private function record(CompilationException $failure): void
    {
        if (count($this->diagnostics) < 50) {
            array_push($this->diagnostics, ...$failure->diagnostics);
        }
    }

    private function rejectErrors(): void
    {
        if ($this->diagnostics !== []) {
            throw new CompilationException($this->diagnostics);
        }
    }
}
