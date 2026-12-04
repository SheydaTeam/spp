<?php
declare(strict_types=1);

namespace Spp\Format;

final class VerifiedModule
{
    /** @param array<int, array<int, Instruction>> $instructions */
    public function __construct(public Module $module, public array $instructions)
    {
    }
}

final class Verifier
{
    private Module $module;
    private ImportPolicy $policy;
    private VerificationWork $work;
    /** @var array<int, array{int, PropertyDescriptor}> */
    private array $properties = [];
    /** @var array<int, int> */
    private array $closureParents = [];
    /** @var array<int, true> */
    private array $throwingConstructors = [];
    /** @var array<int, array<int, true>> */
    private array $calls = [];

    /** @param array<string, string> $sections */
    public function verify(array $sections, ?ImportPolicy $policy = null): VerifiedModule
    {
        $this->policy = $policy ?? new ImportPolicy();
        $this->work = new VerificationWork();
        $this->module = ModuleCodec::decode($sections);
        $this->properties = $this->closureParents = $this->throwingConstructors = $this->calls = [];
        $this->descriptors();

        $decoded = [];
        $total = 0;
        foreach ($this->module->functions as $index => $function) {
            $name = $this->module->symbols[$function->symbol]->name;
            try {
                $instructions = Opcode::decode(substr($this->module->code, $function->offset, $function->length));
                $total += count($instructions);
                $this->need($total <= 32_768, 'Module instruction limit exceeded.');
                foreach ($instructions as $instruction) {
                    if ($instruction->opcode === Opcode::THROW_) {
                        $this->throwingConstructors[$index] = true;
                    }
                }
                $decoded[$index] = $instructions;
            } catch (InvalidBytecode $failure) {
                throw new InvalidBytecode($name . ': ' . $failure->getMessage(), $index);
            }
            foreach ($instructions as $offset => $instruction) {
                foreach ($this->successors($instruction) as $target) {
                    if ($target <= $offset || !isset($instructions[$target])) {
                        throw new InvalidBytecode(
                            sprintf('%s @%04x: Expected a later instruction boundary within this function.', $name, $offset),
                            $index,
                            $offset,
                        );
                    }
                }
            }
        }
        foreach ($decoded as $index => $instructions) {
            $this->flow($index, $instructions);
        }
        $visited = [];
        foreach ($this->module->functions as $index => $function) {
            $this->visitCalls($index, $visited);
        }
        return new VerifiedModule($this->module, $decoded);
    }

    private function descriptors(): void
    {
        $previousImport = 0;
        foreach ($this->module->imports as $capability) {
            $this->need($capability > $previousImport && $this->policy->enabled($capability),
                'Imports must be known, policy enabled, and strictly increasing.');
            $previousImport = $capability;
        }
        $used = [];
        $names = [];
        foreach ($this->module->symbols as $symbol) {
            $this->need($this->validName($symbol), 'Invalid symbol kind or qualified name.');
            $key = $symbol->kind . ':' . ($symbol->kind === Symbol::PROPERTY ? $symbol->name : Symbol::fold($symbol->name));
            $this->need(!isset($names[$key]), 'Duplicate symbol name.');
            $names[$key] = true;
        }
        foreach ($this->module->classes as $classIndex => $class) {
            $symbol = $this->claim($class->symbol, Symbol::CLASS_, $used);
            $constructor = $this->module->functions[$class->constructor] ?? null;
            $this->need($constructor !== null && $constructor->owner === $classIndex
                && $constructor->baseFlags() === FunctionDescriptor::CONSTRUCTOR,
                'Class constructor descriptor has the wrong owner or flag.');
            foreach ($class->properties as $property) {
                $name = $this->claim($property->symbol, Symbol::PROPERTY, $used);
                $this->need(str_starts_with($name, $symbol . '::')
                    && ($property->type === Type::STRING && $property->callback === 0
                        || $property->type === Type::CLOSURE && in_array($property->callback, [1, 2], true)),
                    'Invalid property owner, type or callback shape.');
                $this->properties[$property->symbol] = [$classIndex, $property];
            }
        }
        $next = 0;
        $routines = [];
        $ordinals = [];
        foreach ($this->module->functions as $index => $function) {
            $this->need($function->offset === $next && $function->length > 0
                && $function->length <= strlen($this->module->code) - $next, 'Function code ranges must be contiguous and in bounds.');
            $next += $function->length;
            $this->need(in_array($function->baseFlags(), [0, 1, 2], true)
                && ($function->flags & ~(FunctionDescriptor::WEAK | 3)) === 0 && isset(Type::NAMES[$function->result])
                && $function->result !== Type::CLOSURE, 'Invalid function flags or result type.');
            $owner = $function->owner === null ? null : ($this->module->classes[$function->owner] ?? null);
            $this->need($function->owner === null || $owner !== null, 'Unknown class owner.');
            foreach ($function->parameters as $type) {
                $this->need($type >= Type::BOOL && $type <= Type::LIST, 'Invalid parameter type.');
            }
            $this->need($function->locals >= count($function->parameters) + count($function->captures) + (int) ($owner !== null),
                'Function local count cannot hold its frame inputs.');
            if ($function->baseFlags() === FunctionDescriptor::CLOSURE) {
                $name = $this->claim($function->symbol, Symbol::CLOSURE, $used);
                $this->need($owner === null && $function->captures !== []
                    && count(array_filter($function->captures, static fn (int $type): bool => $type !== Type::STRING)) === 0
                    && Type::callback($function->parameters, $function->result) !== 0, 'Invalid static closure signature.');
                $split = strrpos($name, '#');
                $parentName = substr($name, 0, $split);
                $parent = $routines[$parentName] ?? null;
                $ordinal = $ordinals[$parentName] ?? 0;
                $this->need($parent !== null && substr($name, $split + 1) === (string) $ordinal,
                    'Closure symbol must have an earlier parent and contiguous ordinal.');
                $ordinals[$parentName] = $ordinal + 1;
                $this->closureParents[$index] = $parent;
            } else {
                $name = $this->claim($function->symbol, $owner === null ? Symbol::FUNCTION_ : Symbol::METHOD, $used);
                $this->need($function->captures === [], 'Only closures can declare captures.');
                if ($owner !== null) {
                    $prefix = $this->module->symbols[$owner->symbol]->name . '::';
                    $method = Symbol::fold(substr($name, strlen($prefix)));
                    $this->need(str_starts_with($name, $prefix), 'Method symbol has the wrong owner.');
                    if ($function->baseFlags() === FunctionDescriptor::CONSTRUCTOR) {
                        $this->need($method === '__construct' && $owner->constructor === $index && $function->result === Type::VOID,
                            'Invalid constructor descriptor.');
                    } else {
                        $this->need(!str_starts_with($method, '__'), 'Unsupported magic method.');
                    }
                } else {
                    $this->need($function->baseFlags() === FunctionDescriptor::ORDINARY, 'Free function has an invalid flag.');
                }
            }
            $routines[$name] = $index;
        }
        $this->need($next === strlen($this->module->code), 'Trailing bytes outside function code ranges.');
        $this->need(count($used) === count($this->module->symbols), 'A symbol has no descriptor.');
    }

    private function validName(Symbol $symbol): bool
    {
        $segment = '[A-Za-z_][A-Za-z_0-9]*';
        $qualified = $segment . '(?:\\\\' . $segment . ')*';
        $member = $qualified . '::' . $segment;
        $pattern = match ($symbol->kind) {
            Symbol::CLASS_, Symbol::FUNCTION_ => $qualified,
            Symbol::PROPERTY, Symbol::METHOD => $member,
            Symbol::CLOSURE => '(?:' . $member . '|' . $qualified . ')(?:#(?:0|[1-9][0-9]*))+',
            default => '',
        };
        return $pattern !== '' && preg_match('~\A' . $pattern . '\z~D', $symbol->name) === 1;
    }

    /** @param array<int, true> $used */
    private function claim(int $index, int $kind, array &$used): string
    {
        $symbol = $this->module->symbols[$index] ?? null;
        $this->need($symbol !== null && $symbol->kind === $kind && !isset($used[$index]),
            'Invalid symbol reference or duplicate descriptor.');
        $used[$index] = true;
        return $symbol->name;
    }

    /** @param array<int, Instruction> $instructions */
    private function flow(int $index, array $instructions): void
    {
        $function = $this->module->functions[$index];
        $owner = $function->owner;
        $entry = new ProofState();
        if ($owner !== null) {
            $entry->locals[] = new ValueProof(ValueProof::OBJECT, owner: $owner, receiver: true);
        }
        foreach ([$function->parameters, $function->captures] as $inputs) {
            foreach ($inputs as $type) {
                $entry->locals[] = new ValueProof($type);
            }
        }
        $entries = [0 => $entry];
        $name = $this->module->symbols[$function->symbol]->name;
        foreach ($instructions as $offset => $instruction) {
            try {
                $this->work->charge();
                $this->need(isset($entries[$offset]), 'Dead instruction.');
                $state = $entries[$offset];
                unset($entries[$offset]);
                $this->step($index, $function, $state, $instruction);
                $this->need(count($state->stack) <= 256, 'Operand stack exceeds its limit.');
                foreach ($this->successors($instruction) as $target) {
                    $this->work->charge($state->cost());
                    $entries[$target] = isset($entries[$target]) ? $entries[$target]->merge($state, $this->work) : clone $state;
                }
            } catch (InvalidBytecode $failure) {
                throw new InvalidBytecode(sprintf('%s @%04x: %s', $name, $offset, $failure->getMessage()), $index, $offset);
            }
        }
    }

    /** @return list<int> */
    private function successors(Instruction $instruction): array
    {
        return match (Opcode::definition($instruction->opcode)[4]) {
            Opcode::NEXT => [$instruction->end],
            Opcode::CONDITIONAL => [$instruction->end, $instruction->operands[0]],
            Opcode::BRANCH => [$instruction->operands[0]],
            Opcode::TERMINATE => [],
        };
    }

    private function step(int $index, FunctionDescriptor $function, ProofState $state, Instruction $instruction): void
    {
        $opcode = $instruction->opcode;
        $operand = $instruction->operands[0] ?? 0;
        $captures = 0;
        if ($opcode === Opcode::CLOSURE_CREATE) {
            $closure = $this->module->functions[$operand] ?? null;
            $this->need($closure !== null && ($this->closureParents[$operand] ?? null) === $index, 'Invalid closure target.');
            $captures = count($closure->captures);
        }
        [$pops, $pushes] = Opcode::effect($instruction, $captures);
        $height = count($state->stack);
        $this->need($pops <= $height, 'Operand stack underflow.');
        $this->work->charge($pops + $height);
        $args = $pops === 0 ? [] : array_splice($state->stack, -$pops);
        $constructor = $function->baseFlags() === FunctionDescriptor::CONSTRUCTOR;
        if ($constructor) {
            $this->need(!in_array($opcode, [Opcode::OBJECT_NEW, Opcode::METHOD_CALL, Opcode::FUNCTION_CALL,
                Opcode::NATIVE_CALL, Opcode::METHOD_CALLBACK], true), 'Constructor may not perform this operation.');
        }
        switch ($opcode) {
            case Opcode::CONST_:
                $this->need(array_key_exists($operand, $this->module->constants), 'Invalid constant index.');
                $state->stack[] = ValueProof::constant($this->module->constants[$operand]);
                break;
            case Opcode::LOCAL_GET:
                $this->need(isset($state->locals[$operand]), 'Uninitialized or invalid local index.');
                $state->stack[] = $state->locals[$operand];
                break;
            case Opcode::LOCAL_SET:
                $this->need($operand < $function->locals && ($function->owner === null || $operand !== 0),
                    'Invalid writable local index.');
                $state->locals[$operand] = $args[0];
                break;
            case Opcode::DUP:
                $state->stack[] = $args[0];
                $state->stack[] = $args[0];
                break;
            case Opcode::POP:
            case Opcode::JUMP:
                break;
            case Opcode::ADD:
            case Opcode::SUB:
            case Opcode::MUL:
                $state->stack[] = $args[0]->arithmetic($opcode, $args[1]);
                break;
            case Opcode::CONCAT:
                $this->types($args, [Type::STRING, Type::STRING]);
                $state->stack[] = new ValueProof(Type::STRING);
                break;
            case Opcode::IDENTICAL:
                $this->need($args[0]->closed() && $args[1]->closed(), 'Strict identity requires closed values.');
                $state->stack[] = new ValueProof(Type::BOOL);
                break;
            case Opcode::JUMP_IF_FALSE:
                $this->types($args, [Type::BOOL]);
                break;
            case Opcode::ARRAY_NEW:
                $state->stack[] = ValueProof::list($args);
                break;
            case Opcode::ARRAY_GET:
                $this->need($args[0]->type === Type::LIST && isset($args[0]->items[$operand]), 'List index is not proven present.');
                $state->stack[] = $args[0]->items[$operand];
                break;
            case Opcode::PROPERTY_GET:
            case Opcode::PROPERTY_SET:
                $this->property($function, $state, $operand, $args, $opcode === Opcode::PROPERTY_SET);
                break;
            case Opcode::OBJECT_NEW:
            case Opcode::METHOD_CALL:
            case Opcode::FUNCTION_CALL:
                $state->stack[] = $this->protectedCall($index, $opcode, $operand, $args, $function->isWeak());
                break;
            case Opcode::NATIVE_CALL:
                $state->stack[] = $this->nativeCall($function, $operand, $args);
                break;
            case Opcode::CLOSURE_CREATE:
                $this->types($args, $closure->captures);
                $state->stack[] = new ValueProof(Type::CLOSURE, shape: Type::callback($closure->parameters, $closure->result));
                break;
            case Opcode::METHOD_CALLBACK:
                $method = $this->module->functions[$operand] ?? null;
                $this->need($method !== null && $method->owner !== null && $method->owner === $function->owner
                    && $method->baseFlags() === FunctionDescriptor::ORDINARY && $args[0]->type === ValueProof::OBJECT
                    && $args[0]->receiver && $args[0]->owner === $method->owner, 'Invalid method callback target or receiver.');
                $shape = Type::callback($method->parameters, $method->result);
                $this->need($shape !== 0, 'Invalid method callback signature.');
                $state->stack[] = new ValueProof(ValueProof::CALLBACK, shape: $shape);
                break;
            case Opcode::RETURN_:
                $returns = $function->result !== Type::VOID;
                $this->need($state->stack === [] && $operand === (int) $returns, 'Wrong return flag or stack height.');
                if ($returns) {
                    $this->types($args, [$function->result], $function->isWeak());
                }
                if ($constructor) {
                    $properties = $this->module->classes[$function->owner]->properties;
                    $this->need(count($properties) === count($state->initialized), 'Constructor leaves an uninitialized property.');
                }
                break;
            case Opcode::THROW_:
                $message = $this->module->constants[$instruction->operands[1]] ?? null;
                $this->need($constructor && $state->stack === [] && ($this->module->imports[$operand] ?? null) === Capability::EXCEPTION
                    && is_string($message) && $this->policy->message($message), 'Invalid constructor throw or unapproved message.');
                break;
        }
        $this->need(count($state->stack) === $height - $pops + $pushes, 'Instruction violated its declared stack effect.');
    }

    /** @param list<ValueProof> $args */
    private function property(FunctionDescriptor $function, ProofState $state, int $symbol, array $args, bool $store): void
    {
        [$owner, $property] = $this->properties[$symbol] ?? [null, null];
        $receiver = $args[0];
        $this->need($property !== null && $owner === $function->owner
            && $receiver->type === ValueProof::OBJECT && $receiver->owner === $owner, 'Invalid private property reference or receiver.');
        $constructor = $function->baseFlags() === FunctionDescriptor::CONSTRUCTOR;
        if ($constructor) {
            $this->need($receiver->receiver && ($store || isset($state->initialized[$symbol])),
                'Constructor property access needs the implicit instance and initialized reads.');
        }
        if ($store) {
            $this->need(($args[1]->type === $property->type
                    || ($function->isWeak() && Type::coercible($args[1]->type, $property->type)))
                && $args[1]->shape === $property->callback, 'Wrong property type or callback shape.');
            if ($constructor) {
                $state->initialized[$symbol] = true;
            }
        } else {
            $state->stack[] = new ValueProof($property->type, shape: $property->callback);
        }
    }

    /** @param list<ValueProof> $args */
    private function protectedCall(int $site, int $opcode, int $index, array $args, bool $weak): ValueProof
    {
        if ($opcode === Opcode::OBJECT_NEW) {
            $class = $this->module->classes[$index] ?? null;
            $this->need($class !== null && !isset($this->throwingConstructors[$class->constructor]), 'Invalid class or throw-enabled constructor.');
            $targetIndex = $class->constructor;
            $target = $this->module->functions[$targetIndex];
            $result = new ValueProof(ValueProof::OBJECT, owner: $index);
        } else {
            $targetIndex = $index;
            $target = $this->module->functions[$targetIndex] ?? null;
            $this->need($target !== null && $target->baseFlags() === FunctionDescriptor::ORDINARY
                && (($target->owner === null) === ($opcode === Opcode::FUNCTION_CALL)), 'Invalid protected function or method reference.');
            if ($opcode === Opcode::METHOD_CALL) {
                $receiver = array_shift($args);
                $this->need($receiver->type === ValueProof::OBJECT && $receiver->owner === $target->owner, 'Wrong method receiver.');
            }
            $result = new ValueProof($target->result === Type::VOID ? ValueProof::NULL_ : $target->result);
        }
        $this->types($args, $target->parameters, $weak);
        $this->calls[$site][$targetIndex] = true;
        return $result;
    }

    /** @param list<ValueProof> $args */
    private function nativeCall(FunctionDescriptor $function, int $index, array $args): ValueProof
    {
        $capability = $this->module->imports[$index] ?? null;
        $this->need($capability !== null && $capability !== Capability::EXCEPTION, 'Invalid native call capability.');
        [, $arity, $shape, $type] = Capability::TABLE[$capability];
        $this->need(count($args) === $arity && $args[0]->literal !== null
            && $this->policy->hook($capability, $args[0]->literal), 'Wrong arity or unapproved literal hook.');
        if ($shape === 0) {
            $this->types($args, [Type::STRING, Type::STRING], $function->isWeak());
        } else {
            $priority = $args[2]->type === Type::INT
                || ($function->isWeak() && Type::coercible($args[2]->type, Type::INT));
            $this->need(in_array($args[1]->type, [Type::CLOSURE, ValueProof::CALLBACK], true) && $args[1]->shape === $shape
                && $priority, 'Wrong native callback shape or priority.');
            if ($arity === 4) {
                $expected = $shape === 1 ? 0 : 2;
                $accepted = $args[3]->type === Type::INT
                    || ($function->isWeak() && Type::coercible($args[3]->type, Type::INT));
                $this->need($accepted && $args[3]->min === $expected && $args[3]->max === $expected,
                    'Wrong native accepted-argument count.');
            }
        }
        return new ValueProof($type === Type::VOID ? ValueProof::NULL_ : $type);
    }

    /** @param list<ValueProof> $values @param list<int> $types */
    private function types(array $values, array $types, bool $weak = false): void
    {
        $this->need(count($values) === count($types), 'Wrong stack argument count.');
        foreach ($types as $index => $type) {
            $this->need($values[$index]->type === $type
                || ($weak && Type::coercible($values[$index]->type, $type)), 'Wrong stack argument type.');
        }
    }

    /** @param array<int, bool> $visited */
    private function visitCalls(int $site, array &$visited): void
    {
        if ($visited[$site] ?? false) {
            return;
        }
        $visited[$site] = false;
        foreach ($this->calls[$site] ?? [] as $target => $unused) {
            $this->work->charge();
            $this->need(($visited[$target] ?? true) !== false, 'Protected call cycle.');
            $this->visitCalls($target, $visited);
        }
        $visited[$site] = true;
    }

    private function need(bool $valid, string $message): void
    {
        if (!$valid) {
            throw new InvalidBytecode($message);
        }
    }
}
