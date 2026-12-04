<?php
declare(strict_types=1);

namespace Spp\Compiler\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use Spp\Compiler\IR\CallbackShape;
use Spp\Compiler\IR\Import;
use Spp\Compiler\IR\NativeCapability;
use Spp\Compiler\IR\Parameter;
use Spp\Compiler\IR\RoutineKind;
use Spp\Compiler\IR\ValueType;
use Spp\Compiler\Source\ParsedSource;
use Spp\Compiler\Value;
use WeakMap;

final readonly class ExpressionInfo
{
    public function __construct(
        public Value $value,
        public bool $effectful = false,
        public string|NativeCapability|null $target = null,
        public ?int $index = null,
        public int|string|null $constant = null,
    ) {
    }
}

final class RoutineInfo
{
    /** @var array<string, int> */
    public array $slots = [];
    /** @var WeakMap<Expr, ExpressionInfo> */
    public WeakMap $expressions;
    /** @var WeakMap<Expr\Closure, RoutineInfo> */
    public WeakMap $closures;
    /** @var list<CallEdge> */
    public array $calls = [];
    public bool $hasThrow = false;
    public bool $fallsThrough = false;

    /** @param list<Parameter> $parameters @param list<Parameter> $captures */
    public function __construct(
        public readonly ParsedSource $file,
        public readonly Stmt\Function_|Stmt\ClassMethod|Expr\Closure $node,
        public readonly string $symbol,
        public readonly RoutineKind $kind,
        public readonly ?ClassInfo $owner,
        public readonly array $parameters,
        public readonly array $captures,
        public readonly ValueType $result,
    ) {
        $this->expressions = new WeakMap();
        $this->closures = new WeakMap();
    }

    public function addSlot(string $name): void
    {
        $this->slots[$name] ??= count($this->slots);
    }
}

final readonly class CallEdge
{
    public function __construct(public RoutineInfo $target, public Node $site, public bool $construction = false)
    {
    }
}

final class PropertyInfo
{
    /** @param ValueType::String|ValueType::Closure $type */
    public function __construct(
        public readonly Node\PropertyItem $node,
        public readonly string $name,
        public readonly ValueType $type,
        public ?CallbackShape $shape = null,
    ) {
    }
}

final class ClassInfo
{
    /** @var array<string, int|string> */
    public array $constants = [];
    /** @var array<string, PropertyInfo> */
    public array $properties = [];
    /** @var array<string, RoutineInfo> */
    public array $methods = [];

    public function __construct(public readonly ParsedSource $file, public readonly Stmt\Class_ $node, public readonly string $symbol)
    {
    }
}

final readonly class ModuleInfo
{
    /** @param list<Import> $imports @param list<RoutineInfo|ClassInfo> $declarations */
    public function __construct(
        public ParsedSource $file,
        public Stmt\Namespace_ $namespace,
        public array $imports,
        public array $declarations,
    ) {
    }
}

final readonly class CheckedProgram
{
    /** @param non-empty-list<ModuleInfo> $modules */
    public function __construct(public array $modules)
    {
    }
}
