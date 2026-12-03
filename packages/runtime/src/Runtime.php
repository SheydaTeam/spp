<?php
declare(strict_types=1);

namespace Spp\Runtime;

use InvalidArgumentException;
use Spp\Format\Capability;
use Spp\Format\Symbol;
use Spp\Format\Spb\Limits;
use Spp\Format\Spb\Manifest;
use Spp\Format\Spb\PackageError;
use Spp\Format\Spb\PackageReader;
use Spp\Format\Spb\ReadContext;
use Spp\Format\Spb\Version;
use Spp\Runtime\Crypto\PurePhpEd25519;
use Spp\Runtime\VM\DeclaredThrow;
use Spp\Runtime\VM\LoadedModule;
use Spp\Runtime\VM\Machine;
use Throwable;

final class Runtime
{
    public const VERSION = '1.0.0';

    /** @var array<string, LoadedModule> */
    private array $loaded = [];
    /** @var array<string, true> */
    private array $loading = [];
    private Machine $machine;
    private ExecutionLimits $limits;
    private Limits $packageLimits;
    private ?ExecutionBudget $active = null;
    private int $lastInstructions = 0;
    private int $retainedInstructions = 0;
    private int $retainedStringBytes = 0;
    private bool $closed = false;

    /** @param array<string, ModuleConfig> $modules */
    public function __construct(
        private string $root,
        private array $modules,
        private ?NativeDispatcher $dispatcher = null,
        ?ExecutionLimits $limits = null,
        ?Limits $packageLimits = null,
    ) {
        $this->limits = $limits ?? new ExecutionLimits();
        $this->packageLimits = $packageLimits ?? new Limits();
        $this->machine = new Machine($dispatcher);
        if ($dispatcher instanceof RequestNativeDispatcher) {
            $dispatcher->attach($this);
        }
    }

    public function load(string $module): Manifest
    {
        return $this->module($module)->package->manifest();
    }

    /** @param list<mixed> $args */
    public function invoke(string $module, string $function, array $args = []): mixed
    {
        return $this->rootCall(function (ExecutionBudget $budget) use ($module, $function, $args): mixed {
            $loaded = $this->module($module);
            $index = $loaded->functions[Symbol::fold($function)] ?? throw new RuntimeError(RuntimeError::ENTRY);
            return $this->machine->call($loaded, $index, $this->hostArguments($args), $budget);
        });
    }

    /** @param list<mixed> $args */
    public function construct(string $module, string $class, array $args = []): InstanceHandle
    {
        try {
            return $this->rootCall(function (ExecutionBudget $budget) use ($module, $class, $args): InstanceHandle {
                $loaded = $this->module($module);
                $index = $loaded->classes[Symbol::fold($class)] ?? throw new RuntimeError(RuntimeError::ENTRY);
                return $this->machine->export($this->machine->construct($loaded, $index, $this->hostArguments($args), $budget, true));
            });
        } catch (DeclaredThrow $error) {
            throw new InvalidArgumentException($error->getMessage());
        }
    }

    /** @param list<mixed> $args */
    public function invokeMethod(InstanceHandle $handle, string $method, array $args = []): mixed
    {
        return $this->rootCall(function (ExecutionBudget $budget) use ($handle, $method, $args): mixed {
            $object = $this->machine->object($handle);
            $target = $object->module->methods[$object->class][Symbol::fold($method)] ?? throw new RuntimeError(RuntimeError::ENTRY);
            return $this->machine->call($object->module, $target, $this->hostArguments($args), $budget, $object);
        });
    }

    public function callbackShape(CallbackHandle $handle): int
    {
        $this->ensureOpen();
        return $this->machine->bound($handle)->shape;
    }

    /** @param list<mixed> $args Strict arguments already bound by the trusted dispatcher. */
    public function invokeCallback(CallbackHandle $handle, array $args = []): mixed
    {
        return $this->rootCall(function (ExecutionBudget $budget) use ($handle, $args): mixed {
            $bound = $this->machine->bound($handle);
            return $this->machine->call($bound->module, $bound->function, $this->hostArguments($args), $budget,
                $bound->receiver, $bound->captures);
        });
    }

    public function lastInstructionCount(): int { return $this->lastInstructions; }

    /** Charge a trusted request adapter for a native wrapper before it allocates one. */
    public function reserveNativeCallback(): void
    {
        $this->ensureOpen();
        $budget = $this->active ?? throw new RuntimeError(RuntimeError::ENTRY);
        $budget->allocate(0, 1);
    }

    public function close(): void
    {
        if ($this->active !== null || $this->loading !== []) {
            throw new RuntimeError(RuntimeError::ENTRY);
        }
        if ($this->dispatcher instanceof RequestNativeDispatcher) {
            $this->dispatcher->close();
        }
        $this->closed = true;
        $this->loaded = [];
        $this->modules = [];
        $this->dispatcher = null;
        $this->machine = new Machine(null);
    }

    private function module(string $name): LoadedModule
    {
        $this->ensureOpen();
        if (isset($this->loaded[$name])) {
            return $this->loaded[$name];
        }
        $config = $this->modules[$name] ?? null;
        if (!$config instanceof ModuleConfig || isset($this->loading[$name])) {
            throw new RuntimeError(RuntimeError::ENTRY);
        }
        if (count($this->loaded) + count($this->loading) >= $this->limits->cap('modules')) {
            $this->active?->poison();
            throw new RuntimeError(RuntimeError::LIMIT);
        }
        $this->loading[$name] = true;
        try {
            $reader = new PackageReader(new PurePhpEd25519(), $this->packageLimits);
            $context = new ReadContext($config->keys(), Version::parse(self::VERSION), null, $config->imports());
            $package = $reader->read(PackageFile::snapshot($this->root, $config->path(), $this->packageLimits), $context);
            if ($config->expectedSha256() !== null && !hash_equals($config->expectedSha256(), $package->sha256())) {
                throw new RuntimeError('SPP_COMPATIBILITY');
            }
            $loaded = new LoadedModule($package, $config);
            $verified = $package->module();
            $instructions = 0;
            foreach ($verified->instructions as $stream) {
                $instructions += count($stream);
            }
            $bytes = 0;
            foreach ($verified->module->constants as $value) {
                if (is_string($value)) {
                    $bytes += strlen($value);
                }
            }
            foreach ($verified->module->imports as $capability) {
                if ($capability === Capability::EXCEPTION) {
                    continue;
                }
                try {
                    $supported = $this->dispatcher !== null && $this->dispatcher->supports($capability);
                } catch (Throwable $error) {
                    throw new RuntimeError(RuntimeError::NATIVE_FAILURE);
                }
                if (!$supported) {
                    throw new RuntimeError(RuntimeError::NATIVE_UNAVAILABLE);
                }
            }
            // Dispatcher probes may synchronously load another module. Check aggregate limits at commit.
            if ($instructions > $this->limits->cap('retainedInstructions') - $this->retainedInstructions
                || $bytes > $this->limits->cap('retainedStringBytes') - $this->retainedStringBytes) {
                throw new RuntimeError(RuntimeError::LIMIT);
            }
            // The request runtime uses the verifier's decoded streams exclusively.
            $verified->module->code = '';
            $this->retainedInstructions += $instructions;
            $this->retainedStringBytes += $bytes;
            return $this->loaded[$name] = $loaded;
        } catch (PackageError $error) {
            if ($error->errorCode() === PackageError::LIMIT) {
                $this->active?->poison();
            }
            throw new RuntimeError($error->errorCode(), $error->authenticatedContext() + [
                'productId' => $config->keys()->productId(), 'runtimeVersion' => self::VERSION, 'phpVersion' => PHP_VERSION,
            ]);
        } catch (RuntimeError $error) {
            if ($error->errorCode() === RuntimeError::LIMIT) {
                $this->active?->poison();
            }
            $details = isset($loaded) ? $this->machine->details($loaded) : [
                'productId' => $config->keys()->productId(), 'runtimeVersion' => self::VERSION, 'phpVersion' => PHP_VERSION,
            ];
            throw $error->withDetails($details);
        } finally {
            unset($this->loading[$name]);
        }
    }

    private function rootCall(callable $entry): mixed
    {
        $this->ensureOpen();
        $root = $this->active === null;
        $budget = $this->active ??= new ExecutionBudget($this->limits);
        try {
            $budget->check();
            $value = $entry($budget);
            $budget->check();
            return $value;
        } catch (RuntimeError | DeclaredThrow $error) {
            throw $error;
        } catch (Throwable $error) {
            $budget->check();
            throw new RuntimeError(RuntimeError::INTERNAL);
        } finally {
            if ($root) {
                $this->lastInstructions = $budget->instructions();
                $this->active = null;
            }
        }
    }

    /** @return list<mixed> */
    private function hostArguments(array $args): array
    {
        if (count($args) > 16 || $args !== array_values($args)) {
            throw new RuntimeError(RuntimeError::TYPE);
        }
        return $args;
    }

    private function ensureOpen(): void
    {
        if ($this->closed) {
            throw new RuntimeError(RuntimeError::ENTRY);
        }
    }

    private function __clone() {}

    public function __serialize(): array
    {
        throw new RuntimeError(RuntimeError::ENTRY);
    }

    public function __unserialize(array $data): void
    {
        throw new RuntimeError(RuntimeError::ENTRY);
    }
}
