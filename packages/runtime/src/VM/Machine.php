<?php
declare(strict_types=1);

namespace Spp\Runtime\VM;

use Spp\Format\Capability;
use Spp\Format\FunctionDescriptor;
use Spp\Format\Opcode;
use Spp\Format\Type;
use Spp\Runtime\CallbackHandle;
use Spp\Runtime\ExecutionBudget;
use Spp\Runtime\InstanceHandle;
use Spp\Runtime\NativeDispatcher;
use Spp\Runtime\RuntimeError;
use Throwable;
use WeakMap;
use WeakReference;

/** Private control transfer from an approved constructor throw to the host entry. */
final class DeclaredThrow extends \RuntimeException {}

/** @internal Executes modules privately owned by the request runtime. */
final class Machine
{
    /** @var WeakMap<InstanceHandle, VmObject> */
    private WeakMap $handles;
    /** @var WeakMap<VmObject, true> */
    private WeakMap $instances;
    /** @var WeakMap<CallbackHandle, BoundCallback> */
    private WeakMap $callbacks;

    public function __construct(private ?NativeDispatcher $dispatcher)
    {
        $this->handles = new WeakMap();
        $this->instances = new WeakMap();
        $this->callbacks = new WeakMap();
    }

    public function export(VmObject $object): InstanceHandle
    {
        $handle = new InstanceHandle();
        $this->handles[$handle] = $object;
        return $handle;
    }

    public function object(InstanceHandle $handle): VmObject
    {
        return $this->handles[$handle] ?? throw new RuntimeError(RuntimeError::ENTRY);
    }

    public function bound(CallbackHandle $handle): BoundCallback
    {
        return $this->callbacks[$handle] ?? throw new RuntimeError(RuntimeError::ENTRY);
    }

    /** @param list<mixed> $args */
    public function construct(LoadedModule $loaded, int $class, array $args, ExecutionBudget $budget, bool $host, bool $weak = false): VmObject
    {
        $entry = $loaded->package->module()->module->classes[$class] ?? null;
        if ($entry === null || (!$host && isset($loaded->throwing[$entry->constructor]))) {
            throw new RuntimeError(RuntimeError::BYTECODE);
        }
        if (count($this->instances) >= $budget->limits->cap('instances')) {
            $budget->exhaust();
        }
        $budget->allocate(0, 1);
        $object = new VmObject($loaded, $class);
        $this->call($loaded, $entry->constructor, $args, $budget, $object, [], $weak);
        if (count($object->properties) !== count($entry->properties)) {
            throw new RuntimeError(RuntimeError::BYTECODE);
        }
        $object->initialized = true;
        $this->instances[$object] = true;
        return $object;
    }

    /** @param list<mixed> $args @param list<string> $captures */
    public function call(
        LoadedModule $loaded,
        int $index,
        array $args,
        ExecutionBudget $budget,
        ?VmObject $receiver = null,
        array $captures = [],
        bool $weak = false,
    ): mixed {
        $module = $loaded->package->module()->module;
        $function = $module->functions[$index] ?? throw new RuntimeError(RuntimeError::BYTECODE);
        $budget->enter();
        try {
            if (count($args) !== count($function->parameters) || count($args) > 16
                || count($captures) !== count($function->captures) || count($captures) > 16) {
                throw new RuntimeError(RuntimeError::TYPE);
            }
            if ($function->owner === null ? $receiver !== null : (
                $receiver === null || $receiver->module !== $loaded || $receiver->class !== $function->owner
                || $receiver->initialized === ($function->baseFlags() === FunctionDescriptor::CONSTRUCTOR)
            )) {
                throw new RuntimeError(RuntimeError::BYTECODE);
            }
            $inputs = $receiver === null ? [] : [$receiver];
            foreach ($function->parameters as $position => $type) {
                $args[$position] = Value::coerce($type, $args[$position], $weak, $budget);
                $inputs[] = $args[$position];
            }
            foreach ($function->captures as $position => $type) {
                Value::type($type, $captures[$position], $budget);
                $inputs[] = $captures[$position];
            }
            return $this->execute($loaded, $index, new Frame($function, $inputs, $budget), $budget, $receiver);
        } catch (RuntimeError $error) {
            throw $error->withDetails($this->details($loaded));
        } finally {
            $budget->leave();
        }
    }

    private function execute(LoadedModule $loaded, int $index, Frame $frame, ExecutionBudget $budget, ?VmObject $receiver): mixed
    {
        $verified = $loaded->package->module();
        $module = $verified->module;
        $instructions = $verified->instructions[$index] ?? [];
        $function = $frame->descriptor;
        while (true) {
            $offset = $frame->offset;
            try {
                $instruction = $instructions[$offset] ?? throw new RuntimeError(RuntimeError::BYTECODE);
                $budget->instruction();
                $opcode = $instruction->opcode;
                $operands = $instruction->operands;
                $operand = $operands[0] ?? 0;
                $next = $instruction->end;

                $target = null;
                $captures = 0;
                if ($opcode === Opcode::CLOSURE_CREATE) {
                    $target = $module->functions[$operand] ?? null;
                    if ($target === null || $target->baseFlags() !== FunctionDescriptor::CLOSURE) {
                        throw new RuntimeError(RuntimeError::BYTECODE);
                    }
                    $captures = count($target->captures);
                }
                [$pops, $pushes] = Opcode::effect($instruction, $captures);
                $height = $frame->height();
                if ($opcode === Opcode::ARRAY_NEW) {
                    if ($pops > $height) {
                        throw new RuntimeError(RuntimeError::BYTECODE);
                    }
                    if ($pops > $budget->limits->cap('listLength')) {
                        $budget->exhaust();
                    }
                    $budget->allocate(8 * $pops, 1);
                }
                $args = $frame->take($pops);
                if ($function->baseFlags() === FunctionDescriptor::CONSTRUCTOR && in_array($opcode, [
                    Opcode::OBJECT_NEW, Opcode::METHOD_CALL, Opcode::FUNCTION_CALL, Opcode::NATIVE_CALL, Opcode::METHOD_CALLBACK,
                ], true)) {
                    throw new RuntimeError(RuntimeError::BYTECODE);
                }
                switch ($opcode) {
                    case Opcode::CONST_:
                        if (!array_key_exists($operand, $module->constants)) {
                            throw new RuntimeError(RuntimeError::BYTECODE);
                        }
                        $value = $module->constants[$operand];
                        Value::closed($value, $budget);
                        $frame->push($value);
                        break;
                    case Opcode::LOCAL_GET:
                        $frame->push($frame->local($operand));
                        break;
                    case Opcode::LOCAL_SET:
                        $frame->store($operand, $args[0]);
                        break;
                    case Opcode::DUP:
                        $frame->push($args[0]);
                        $frame->push($args[0]);
                        break;
                    case Opcode::POP:
                        break;
                    case Opcode::ADD:
                    case Opcode::SUB:
                    case Opcode::MUL:
                        Value::type(Type::INT, $args[0], $budget);
                        Value::type(Type::INT, $args[1], $budget);
                        $value = match ($opcode) {
                            Opcode::ADD => $args[0] + $args[1],
                            Opcode::SUB => $args[0] - $args[1],
                            Opcode::MUL => $args[0] * $args[1],
                        };
                        if (!is_int($value)) {
                            throw new RuntimeError(RuntimeError::ARITHMETIC);
                        }
                        $frame->push($value);
                        break;
                    case Opcode::CONCAT:
                        Value::type(Type::STRING, $args[0], $budget);
                        Value::type(Type::STRING, $args[1], $budget);
                        $bytes = strlen($args[0]) + strlen($args[1]);
                        if ($bytes > $budget->limits->cap('stringBytes')) {
                            $budget->exhaust();
                        }
                        $budget->allocate($bytes);
                        $frame->push($args[0] . $args[1]);
                        break;
                    case Opcode::IDENTICAL:
                        Value::closed($args[0], $budget);
                        Value::closed($args[1], $budget);
                        $frame->push(Value::identical($args[0], $args[1], $budget));
                        break;
                    case Opcode::JUMP:
                        $next = $operand;
                        break;
                    case Opcode::JUMP_IF_FALSE:
                        Value::type(Type::BOOL, $args[0], $budget);
                        if ($args[0] === false) {
                            $next = $operand;
                        }
                        break;
                    case Opcode::ARRAY_NEW:
                        // The popped ordered group becomes the new list via PHP copy-on-write.
                        Value::type(Type::LIST, $args, $budget);
                        $frame->push($args);
                        break;
                    case Opcode::ARRAY_GET:
                        if (!is_array($args[0]) || !array_key_exists($operand, $args[0])) {
                            throw new RuntimeError(RuntimeError::BYTECODE);
                        }
                        $frame->push($args[0][$operand]);
                        break;
                    case Opcode::OBJECT_NEW:
                        $frame->push($this->construct($loaded, $operand, $args, $budget, false, $function->isWeak()));
                        break;
                    case Opcode::PROPERTY_GET:
                    case Opcode::PROPERTY_SET:
                        $object = $args[0];
                        $property = $function->owner === null ? null : ($loaded->properties[$function->owner][$operand] ?? null);
                        if (!$object instanceof VmObject || $property === null || $object->module !== $loaded
                            || $object->class !== $function->owner || (!$object->initialized && $object !== $receiver)) {
                            throw new RuntimeError(RuntimeError::BYTECODE);
                        }
                        if ($opcode === Opcode::PROPERTY_GET) {
                            if (!array_key_exists($operand, $object->properties)) {
                                throw new RuntimeError(RuntimeError::BYTECODE);
                            }
                            $frame->push($object->properties[$operand]);
                        } else {
                            if ($property->type === Type::CLOSURE) {
                                if (!$args[1] instanceof CallbackHandle || $this->bound($args[1])->receiver !== null
                                    || $this->bound($args[1])->shape !== $property->callback) {
                                    throw new RuntimeError(RuntimeError::TYPE);
                                }
                            } else {
                                $args[1] = Value::coerce($property->type, $args[1], $function->isWeak(), $budget);
                            }
                            $object->properties[$operand] = $args[1];
                        }
                        break;
                    case Opcode::METHOD_CALL:
                    case Opcode::FUNCTION_CALL:
                        $target = $module->functions[$operand] ?? null;
                        $object = $opcode === Opcode::METHOD_CALL ? array_shift($args) : null;
                        if ($target === null || $target->baseFlags() !== FunctionDescriptor::ORDINARY
                            || (($opcode === Opcode::METHOD_CALL) !== ($target->owner !== null))
                            || ($opcode === Opcode::METHOD_CALL && !$object instanceof VmObject)) {
                            throw new RuntimeError(RuntimeError::BYTECODE);
                        }
                        $frame->push($this->call($loaded, $operand, $args, $budget, $object, [], $function->isWeak()));
                        break;
                    case Opcode::NATIVE_CALL:
                        $frame->push($this->native($loaded, $operand, $args, $budget, $function->isWeak()));
                        break;
                    case Opcode::CLOSURE_CREATE:
                        foreach ($args as $value) {
                            Value::type(Type::STRING, $value, $budget);
                        }
                        $frame->push($this->callback($loaded, $operand, $target, $budget, null, $args));
                        break;
                    case Opcode::METHOD_CALLBACK:
                        $target = $module->functions[$operand] ?? null;
                        $object = $args[0];
                        if ($target === null || !$object instanceof VmObject || $object !== $receiver
                            || !$object->initialized || $object->class !== $target->owner
                            || $target->baseFlags() !== FunctionDescriptor::ORDINARY) {
                            throw new RuntimeError(RuntimeError::BYTECODE);
                        }
                        $handle = ($object->callbacks[$operand] ?? null)?->get();
                        if ($handle === null) {
                            $handle = $this->callback($loaded, $operand, $target, $budget, $object, []);
                            $object->callbacks[$operand] = WeakReference::create($handle);
                        }
                        $frame->push($handle);
                        break;
                    case Opcode::RETURN_:
                        if ($frame->height() !== 0 || $operand !== (int) ($function->result !== Type::VOID)) {
                            throw new RuntimeError(RuntimeError::BYTECODE);
                        }
                        $value = $args[0] ?? null;
                        return Value::coerce($function->result, $value, $function->isWeak(), $budget);
                    case Opcode::THROW_:
                        $message = $module->constants[$operands[1]] ?? null;
                        if ($function->baseFlags() !== FunctionDescriptor::CONSTRUCTOR || $frame->height() !== 0
                            || ($module->imports[$operand] ?? null) !== Capability::EXCEPTION || !is_string($message)
                            || !$loaded->config->imports()->message($message)) {
                            throw new RuntimeError(RuntimeError::BYTECODE);
                        }
                        Value::type(Type::STRING, $message, $budget);
                        throw new DeclaredThrow($message);
                    default:
                        throw new RuntimeError(RuntimeError::BYTECODE);
                }
                if ($frame->height() !== $height - $pops + $pushes || $next <= $offset || !isset($instructions[$next])) {
                    throw new RuntimeError(RuntimeError::BYTECODE);
                }
                $frame->offset = $next;
            } catch (RuntimeError $error) {
                $info = $this->details($loaded);
                if ($loaded->config->diagnosticOffsets() && isset($instructions[$offset])) {
                    $info['functionIndex'] = $index;
                    $info['instructionOffset'] = $offset;
                }
                throw $error->withDetails($info);
            }
        }
    }

    /** @param list<string> $captures */
    private function callback(
        LoadedModule $loaded, int $index, FunctionDescriptor $function, ExecutionBudget $budget,
        ?VmObject $receiver, array $captures
    ): CallbackHandle {
        $shape = Type::callback($function->parameters, $function->result);
        if ($shape === 0) {
            throw new RuntimeError(RuntimeError::BYTECODE);
        }
        if (count($this->callbacks) >= $budget->limits->cap('callbacks')) {
            $budget->exhaust();
        }
        $budget->allocate(0, 1);
        $handle = new CallbackHandle();
        $this->callbacks[$handle] = new BoundCallback($loaded, $index, $shape, $receiver, $captures);
        return $handle;
    }

    /** @param list<mixed> $args */
    private function native(LoadedModule $loaded, int $index, array $args, ExecutionBudget $budget, bool $weak): mixed
    {
        $id = $loaded->package->module()->module->imports[$index] ?? null;
        if ($id === null || $id === Capability::EXCEPTION || !isset(Capability::TABLE[$id])) {
            throw new RuntimeError(RuntimeError::BYTECODE);
        }
        [, $arity, $shape, $result] = Capability::TABLE[$id];
        if (count($args) !== $arity || !is_string($args[0]) || !$loaded->config->imports()->hook($id, $args[0])) {
            throw new RuntimeError(RuntimeError::BYTECODE);
        }
        Value::type(Type::STRING, $args[0], $budget);
        if ($shape === 0) {
            $args[1] = Value::coerce(Type::STRING, $args[1], $weak, $budget);
        } else {
            $args[2] = Value::coerce(Type::INT, $args[2], $weak, $budget);
            if ($arity === 4) {
                $args[3] = Value::coerce(Type::INT, $args[3], $weak, $budget);
            }
            if (!$args[1] instanceof CallbackHandle || $this->bound($args[1])->shape !== $shape
                || $this->bound($args[1])->module !== $loaded
                || ($arity === 4 && $args[3] !== ($shape === 1 ? 0 : 2))) {
                throw new RuntimeError(RuntimeError::BYTECODE);
            }
        }
        if ($this->dispatcher === null) {
            throw new RuntimeError(RuntimeError::NATIVE_UNAVAILABLE);
        }
        try {
            $resultValue = $this->dispatcher->dispatch($id, $args);
        } catch (RuntimeError $error) {
            if ($error->errorCode() === RuntimeError::LIMIT) {
                $budget->poison();
                throw $error;
            }
            $budget->check();
            throw $error;
        } catch (Throwable $error) {
            $budget->check();
            throw new RuntimeError(RuntimeError::NATIVE_FAILURE);
        }
        $budget->check();
        try {
            Value::type($result, $resultValue, $budget);
        } catch (RuntimeError $error) {
            if ($error->errorCode() === RuntimeError::TYPE) {
                throw new RuntimeError(RuntimeError::NATIVE_FAILURE);
            }
            throw $error;
        }
        return $resultValue;
    }

    /** @return array<string, string> */
    public function details(LoadedModule $loaded): array
    {
        $manifest = $loaded->package->manifest();
        return [
            'runtimeVersion' => \Spp\Runtime\Runtime::VERSION,
            'phpVersion' => PHP_VERSION,
            'productId' => $manifest->productId(),
            'packageUuid' => \Spp\Format\Spb\Uuid::format($manifest->uuid()),
            'buildId' => $manifest->buildId(),
            'artifactSha256' => $loaded->package->sha256(),
        ];
    }
}
