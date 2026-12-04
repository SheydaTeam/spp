<?php
declare(strict_types=1);

namespace Spp\Runtime\VM;

use Spp\Format\FunctionDescriptor;
use Spp\Format\Spb\VerifiedPackage;
use Spp\Format\Symbol;
use Spp\Format\Type;
use Spp\Runtime\CallbackHandle;
use Spp\Runtime\ExecutionBudget;
use Spp\Runtime\ModuleConfig;
use Spp\Runtime\RuntimeError;

final class LoadedModule
{
    /** @var array<string, int> */
    public array $functions = [];
    /** @var array<string, int> */
    public array $classes = [];
    /** @var array<int, array<string, int>> */
    public array $methods = [];
    /** @var array<int, true> */
    public array $throwing = [];
    /** @var array<int, array<int, \Spp\Format\PropertyDescriptor>> */
    public array $properties = [];

    public function __construct(public VerifiedPackage $package, public ModuleConfig $config)
    {
        $module = $package->module()->module;
        $free = [];
        $member = [];
        foreach ($module->classes as $index => $class) {
            foreach ($class->properties as $property) {
                $this->properties[$index][$property->symbol] = $property;
            }
        }
        foreach ($module->functions as $index => $function) {
            $symbol = $module->symbols[$function->symbol];
            if ($symbol->kind === Symbol::FUNCTION_) {
                $free[Symbol::fold($symbol->name)] = $index;
            } elseif ($function->baseFlags() === FunctionDescriptor::ORDINARY && $function->owner !== null) {
                $name = substr($symbol->name, strrpos($symbol->name, '::') + 2);
                $member[$function->owner][Symbol::fold($name)] = $index;
            }
            if ($function->baseFlags() === FunctionDescriptor::CONSTRUCTOR) {
                foreach ($package->module()->instructions[$index] as $instruction) {
                    if ($instruction->opcode === \Spp\Format\Opcode::THROW_) {
                        $this->throwing[$index] = true;
                        break;
                    }
                }
            }
        }
        foreach ($config->functions() as $name) {
            $key = is_string($name) ? Symbol::fold($name) : '';
            $index = $free[$key] ?? null;
            if ($index === null || !self::exportsScalar($module->functions[$index])) {
                throw new RuntimeError(RuntimeError::ENTRY);
            }
            $this->functions[$key] = $index;
        }
        $classNames = [];
        foreach ($module->classes as $index => $class) {
            $classNames[Symbol::fold($module->symbols[$class->symbol]->name)] = $index;
        }
        foreach ($config->classes() as $name => $methods) {
            $key = Symbol::fold((string) $name);
            $index = $classNames[$key] ?? null;
            if ($index === null || !is_array($methods)
                || !self::exportsScalar($module->functions[$module->classes[$index]->constructor])) {
                throw new RuntimeError(RuntimeError::ENTRY);
            }
            $this->classes[$key] = $index;
            foreach ($methods as $method) {
                $methodKey = is_string($method) ? Symbol::fold($method) : '';
                $target = $member[$index][$methodKey] ?? null;
                if ($target === null || !self::exportsScalar($module->functions[$target])) {
                    throw new RuntimeError(RuntimeError::ENTRY);
                }
                $this->methods[$index][$methodKey] = $target;
            }
        }
    }

    private static function exportsScalar(FunctionDescriptor $function): bool
    {
        return $function->result !== Type::LIST && !in_array(Type::LIST, $function->parameters, true);
    }
}

final class VmObject
{
    /** @var array<int, string|CallbackHandle> */
    public array $properties = [];
    /** @var array<int, \WeakReference<CallbackHandle>> */
    public array $callbacks = [];
    public bool $initialized = false;

    public function __construct(public LoadedModule $module, public int $class)
    {
    }
}

final class BoundCallback
{
    /** @param list<string> $captures */
    public function __construct(
        public LoadedModule $module,
        public int $function,
        public int $shape,
        public ?VmObject $receiver,
        public array $captures,
    ) {
    }
}

final class Frame
{
    /** @var array<int, mixed> */
    private array $locals = [];
    /** @var list<mixed> */
    private array $stack = [];
    public int $offset = 0;

    /** @param list<mixed> $inputs */
    public function __construct(public FunctionDescriptor $descriptor, array $inputs, private ExecutionBudget $budget)
    {
        if ($descriptor->locals > 64 || count($inputs) > $descriptor->locals) {
            throw new RuntimeError(RuntimeError::BYTECODE);
        }
        $this->locals = $inputs;
    }

    public function local(int $slot): mixed
    {
        if (!array_key_exists($slot, $this->locals)) {
            throw new RuntimeError(RuntimeError::BYTECODE);
        }
        return $this->locals[$slot];
    }

    public function store(int $slot, mixed $value): void
    {
        if ($slot < 0 || $slot >= $this->descriptor->locals || ($slot === 0 && $this->descriptor->owner !== null)) {
            throw new RuntimeError(RuntimeError::BYTECODE);
        }
        $this->locals[$slot] = $value;
    }

    public function height(): int { return count($this->stack); }

    public function push(mixed $value): void
    {
        if (count($this->stack) >= $this->budget->limits->cap('stack')) {
            $this->budget->exhaust();
        }
        $this->stack[] = $value;
    }

    /** @return list<mixed> */
    public function take(int $count): array
    {
        if ($count < 0 || $count > count($this->stack)) {
            throw new RuntimeError(RuntimeError::BYTECODE);
        }
        return $count === 0 ? [] : array_splice($this->stack, -$count);
    }
}
