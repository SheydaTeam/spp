<?php
declare(strict_types=1);

namespace Spp\Format;

final class Instruction
{
    /** @param list<int> $operands */
    public function __construct(
        public int $offset,
        public int $end,
        public int $opcode,
        public array $operands,
    ) {
    }
}

final class Opcode
{
    public const CONST_ = 0x01;
    public const LOCAL_GET = 0x02;
    public const LOCAL_SET = 0x03;
    public const DUP = 0x04;
    public const POP = 0x05;
    public const ADD = 0x06;
    public const SUB = 0x07;
    public const MUL = 0x08;
    public const CONCAT = 0x09;
    public const IDENTICAL = 0x0a;
    public const JUMP = 0x0b;
    public const JUMP_IF_FALSE = 0x0c;
    public const ARRAY_NEW = 0x0d;
    public const ARRAY_GET = 0x0e;
    public const OBJECT_NEW = 0x0f;
    public const PROPERTY_GET = 0x10;
    public const PROPERTY_SET = 0x11;
    public const METHOD_CALL = 0x12;
    public const FUNCTION_CALL = 0x13;
    public const NATIVE_CALL = 0x14;
    public const CLOSURE_CREATE = 0x15;
    public const METHOD_CALLBACK = 0x16;
    public const RETURN_ = 0x17;
    public const THROW_ = 0x18;

    public const NEXT = 'next';
    public const BRANCH = 'branch';
    public const CONDITIONAL = 'conditional';
    public const TERMINATE = 'terminate';

    // Mnemonic, named operand widths, fixed pops or dynamic pop rule, pushes, control flow.
    public const TABLE = [
        self::CONST_ => ['CONST', ['constant' => 2], 0, 1, self::NEXT],
        self::LOCAL_GET => ['LOCAL_GET', ['local' => 2], 0, 1, self::NEXT],
        self::LOCAL_SET => ['LOCAL_SET', ['local' => 2], 1, 0, self::NEXT],
        self::DUP => ['DUP', [], 1, 2, self::NEXT],
        self::POP => ['POP', [], 1, 0, self::NEXT],
        self::ADD => ['ADD', [], 2, 1, self::NEXT],
        self::SUB => ['SUB', [], 2, 1, self::NEXT],
        self::MUL => ['MUL', [], 2, 1, self::NEXT],
        self::CONCAT => ['CONCAT', [], 2, 1, self::NEXT],
        self::IDENTICAL => ['IDENTICAL', [], 2, 1, self::NEXT],
        self::JUMP => ['JUMP', ['target' => 4], 0, 0, self::BRANCH],
        self::JUMP_IF_FALSE => ['JUMP_IF_FALSE', ['target' => 4], 1, 0, self::CONDITIONAL],
        self::ARRAY_NEW => ['ARRAY_NEW', ['count' => 2], 'count', 1, self::NEXT],
        self::ARRAY_GET => ['ARRAY_GET', ['index' => 2], 1, 1, self::NEXT],
        self::OBJECT_NEW => ['OBJECT_NEW', ['class' => 2, 'arity' => 1], 'arity', 1, self::NEXT],
        self::PROPERTY_GET => ['PROPERTY_GET', ['property-symbol' => 2], 1, 1, self::NEXT],
        self::PROPERTY_SET => ['PROPERTY_SET', ['property-symbol' => 2], 2, 0, self::NEXT],
        self::METHOD_CALL => ['METHOD_CALL', ['function' => 2, 'arity' => 1], 'receiver-and-arity', 1, self::NEXT],
        self::FUNCTION_CALL => ['FUNCTION_CALL', ['function' => 2, 'arity' => 1], 'arity', 1, self::NEXT],
        self::NATIVE_CALL => ['NATIVE_CALL', ['import' => 2, 'arity' => 1], 'arity', 1, self::NEXT],
        self::CLOSURE_CREATE => ['CLOSURE_CREATE', ['function' => 2], 'captures', 1, self::NEXT],
        self::METHOD_CALLBACK => ['METHOD_CALLBACK', ['function' => 2], 1, 1, self::NEXT],
        self::RETURN_ => ['RETURN', ['value-flag' => 1], 'return', 0, self::TERMINATE],
        self::THROW_ => ['THROW', ['import' => 2, 'constant' => 2], 0, 0, self::TERMINATE],
    ];

    /** @param list<int> $operands */
    public static function encode(int $id, array $operands = []): string
    {
        $definition = self::definition($id);
        if (count($definition[1]) !== count($operands) || array_values($operands) !== $operands) {
            throw new InvalidBytecode('Invalid operand count for ' . $definition[0] . '.');
        }
        if ($id === self::RETURN_ && !in_array($operands[0], [0, 1], true)) {
            throw new InvalidBytecode('Invalid RETURN value flag.');
        }
        $bytes = chr($id);
        foreach (array_values($definition[1]) as $index => $width) {
            $bytes .= Wire::unsigned($width, $operands[$index]);
        }
        return $bytes;
    }

    /** @return array{string, array<string, int>, int|string, int, string} */
    public static function definition(int $id): array
    {
        return self::TABLE[$id] ?? throw new InvalidBytecode(sprintf('Unknown opcode 0x%02x.', $id));
    }

    /** @return array{int, int} */
    public static function effect(Instruction $instruction, int $captures = 0): array
    {
        [, , $rule, $pushes] = self::definition($instruction->opcode);
        $operands = $instruction->operands;
        $pops = match ($rule) {
            'count', 'return' => $operands[0],
            'arity' => $operands[1],
            'receiver-and-arity' => $operands[1] + 1,
            'captures' => $captures,
            default => $rule,
        };
        return [$pops, $pushes];
    }

    /** @return array<int, Instruction> Indexed by function-relative byte offset. */
    public static function decode(string $code): array
    {
        $reader = new Reader($code);
        $instructions = [];
        while (!$reader->done()) {
            if (count($instructions) >= 4096) {
                throw new InvalidBytecode('Function instruction limit exceeded.');
            }
            $offset = $reader->position();
            $id = $reader->u8();
            [, $widths] = self::definition($id);
            $operands = [];
            foreach ($widths as $width) {
                $operands[] = $reader->unsigned($width);
            }
            if ($id === self::RETURN_ && $operands[0] > 1) {
                throw new InvalidBytecode('Invalid RETURN value flag.');
            }
            $instructions[$offset] = new Instruction($offset, $reader->position(), $id, $operands);
        }
        return $instructions;
    }
}
