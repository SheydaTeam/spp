<?php
declare(strict_types=1);

namespace Spp\Compiler\Bytecode;

use Spp\Format\Capability;
use Spp\Format\Instruction;
use Spp\Format\ImportPolicy;
use Spp\Format\Module;
use Spp\Format\Opcode;
use Spp\Format\Type;
use Spp\Format\Verifier;

final class Disassembler
{
    public function render(Artifact $artifact, ?ImportPolicy $policy = null): string
    {
        $verified = (new Verifier())->verify($artifact->sections, $policy);
        $module = $verified->module;
        $lines = ['SPP bytecode ' . Module::VERSION];
        foreach (array_keys(\Spp\Format\ModuleCodec::LIMITS) as $name) {
            if (isset($artifact->sections[$name])) {
                $lines[] = sprintf('%s %d bytes', $name, strlen($artifact->sections[$name]));
            }
        }
        $lines[] = '';
        foreach ($module->constants as $index => $value) {
            $lines[] = sprintf('constant #%d %s', $index, $this->literal($value));
        }
        foreach ($module->symbols as $index => $symbol) {
            $lines[] = sprintf('symbol #%d %s [%d]', $index, $symbol->name, $symbol->kind);
        }
        foreach ($module->imports as $index => $id) {
            $lines[] = sprintf('import #%d %s [capability %d]', $index, Capability::TABLE[$id][0], $id);
        }
        foreach ($module->classes as $index => $class) {
            $lines[] = sprintf('class #%d final %s constructor #%d', $index, $module->symbols[$class->symbol]->name, $class->constructor);
            foreach ($class->properties as $property) {
                $lines[] = sprintf('  private %s %s callback=%d', Type::NAMES[$property->type],
                    $module->symbols[$property->symbol]->name, $property->callback);
            }
        }
        foreach ($module->functions as $index => $function) {
            $lines[] = '';
            $name = $module->symbols[$function->symbol]->name;
            $line = sprintf('function #%d %s(%s): %s code=%04x+%d locals=%d flags=%d',
                $index, $name, $this->types($function->parameters), Type::NAMES[$function->result],
                $function->offset, $function->length, $function->locals, $function->flags);
            if ($function->captures !== []) {
                $line .= ' captures=(' . $this->types($function->captures) . ')';
            }
            $lines[] = $line;
            foreach ($verified->instructions[$index] as $instruction) {
                $mnemonic = Opcode::definition($instruction->opcode)[0];
                $arguments = $this->arguments($module, $instruction);
                $line = sprintf('  %04x  %s%s', $instruction->offset, $mnemonic, $arguments === '' ? '' : ' ' . $arguments);
                $range = $artifact->locations[$index][$instruction->offset] ?? null;
                if ($range !== null) {
                    $line .= '  @ ' . $range->file;
                    if ($range->startLine !== null) {
                        $line .= ':' . $range->startLine;
                        if ($range->startColumn !== null) {
                            $line .= ':' . $range->startColumn;
                        }
                    }
                }
                $lines[] = $line;
            }
        }
        return implode("\n", $lines) . "\n";
    }

    /** @param list<int> $types */
    private function types(array $types): string
    {
        return implode(', ', array_map(static fn (int $type): string => Type::NAMES[$type], $types));
    }

    private function literal(null|bool|int|string $value): string
    {
        if (is_string($value) && preg_match('/[^\x20-\x7e]/', $value) === 1) {
            return 'string hex(' . bin2hex($value) . ')';
        }
        $display = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        return match (true) {
            is_string($value) => 'string ' . $display,
            is_int($value) => 'int ' . $display,
            default => $display,
        };
    }

    private function arguments(Module $module, Instruction $instruction): string
    {
        $operands = $instruction->operands;
        $first = $operands[0] ?? null;
        $text = implode(' ', $operands);
        return match ($instruction->opcode) {
            Opcode::CONST_ => $text . ' (' . $this->literal($module->constants[$first]) . ')',
            Opcode::JUMP, Opcode::JUMP_IF_FALSE => sprintf('-> %04x', $first),
            Opcode::PROPERTY_GET, Opcode::PROPERTY_SET => $text . ' (' . $module->symbols[$first]->name . ')',
            Opcode::CLOSURE_CREATE, Opcode::METHOD_CALLBACK, Opcode::FUNCTION_CALL, Opcode::METHOD_CALL =>
                $text . ' (' . $module->symbols[$module->functions[$first]->symbol]->name . ')',
            Opcode::OBJECT_NEW => $text . ' (' . $module->symbols[$module->classes[$first]->symbol]->name . ')',
            Opcode::NATIVE_CALL => $text . ' (' . Capability::TABLE[$module->imports[$first]][0] . ')',
            Opcode::THROW_ => $text . ' (' . Capability::TABLE[$module->imports[$first]][0]
                . ', ' . $this->literal($module->constants[$operands[1]]) . ')',
            default => $text,
        };
    }
}
