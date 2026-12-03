<?php
declare(strict_types=1);

namespace Spp\Format;

final class ModuleCodec
{
    public const LIMITS = ['CONST' => 4_194_304, 'SYMB' => 4_194_304, 'CLAS' => 65_538, 'FUNC' => 25_602, 'CODE' => 294_912, 'IMPT' => 66];

    /** @return array<string, string> */
    public static function encode(Module $module): array
    {
        $parts = ['CONST' => self::table($module->constants, [self::class, 'constant']),
            'SYMB' => self::table($module->symbols, static fn (Symbol $symbol): string =>
                Wire::unsigned(1, $symbol->kind) . Wire::string($symbol->name))];
        if ($module->classes !== []) {
            $parts['CLAS'] = self::table($module->classes, static fn (ClassDescriptor $class): string =>
                self::u16($class->symbol) . self::u16($class->constructor)
                . self::table($class->properties, static fn (PropertyDescriptor $property): string =>
                    self::u16($property->symbol) . Wire::unsigned(1, $property->type) . Wire::unsigned(1, $property->callback)));
        }
        $parts['FUNC'] = self::table($module->functions, static function (FunctionDescriptor $function): string {
            $header = self::u16($function->symbol) . self::u16($function->owner ?? Wire::ABSENT)
                . Wire::unsigned(1, $function->flags) . Wire::unsigned(1, $function->result)
                . Wire::unsigned(1, count($function->parameters)) . Wire::unsigned(1, count($function->captures))
                . self::u16($function->locals) . Wire::unsigned(4, $function->offset) . Wire::unsigned(4, $function->length);
            foreach ([...$function->parameters, ...$function->captures] as $type) {
                $header .= Wire::unsigned(1, $type);
            }
            return $header;
        });
        $parts['CODE'] = $module->code;
        if ($module->imports !== []) {
            $parts['IMPT'] = self::table($module->imports, [self::class, 'u16']);
        }
        return $parts;
    }

    /** @param array<string, string> $sections */
    public static function decode(array $sections): Module
    {
        foreach (['CONST', 'SYMB', 'FUNC', 'CODE'] as $required) {
            if (!isset($sections[$required])) {
                throw new InvalidBytecode('Missing bytecode section ' . $required . '.');
            }
        }
        foreach ($sections as $name => $bytes) {
            if (!isset(self::LIMITS[$name]) || !is_string($bytes) || strlen($bytes) > self::LIMITS[$name]) {
                throw new InvalidBytecode('Unknown or over-limit bytecode section.');
            }
        }
        $constants = self::readTable($sections['CONST'], 4096, static fn (Reader $reader) => match ($reader->u8()) {
            0 => null, 1 => false, 2 => true, 3 => $reader->i64(), 4 => $reader->string(16_384),
            default => throw new InvalidBytecode('Unknown constant tag.'),
        });
        $symbols = self::readTable($sections['SYMB'], 4096, static fn (Reader $reader): Symbol =>
            new Symbol($reader->u8(), $reader->string(255)));
        $classes = isset($sections['CLAS'])
            ? self::readTable($sections['CLAS'], 128, [self::class, 'readClass'], true) : [];
        $functions = self::readTable($sections['FUNC'], 512, [self::class, 'readFunction'], true);
        $imports = isset($sections['IMPT'])
            ? self::readTable($sections['IMPT'], 32, static fn (Reader $r): int => $r->u16(), true) : [];
        return new Module($constants, $symbols, $classes, $functions, $sections['CODE'], $imports);
    }

    private static function readClass(Reader $reader): ClassDescriptor
    {
        $symbol = $reader->u16();
        $constructor = $reader->u16();
        $properties = [];
        $count = self::count($reader, 64);
        for ($index = 0; $index < $count; ++$index) {
            $properties[] = new PropertyDescriptor($reader->u16(), $reader->u8(), $reader->u8());
        }
        return new ClassDescriptor($symbol, $constructor, $properties);
    }

    private static function readFunction(Reader $reader): FunctionDescriptor
    {
        $symbol = $reader->u16();
        $owner = $reader->u16();
        $flags = $reader->u8();
        $result = $reader->u8();
        $parameters = $reader->u8();
        $captures = $reader->u8();
        $locals = $reader->u16();
        $offset = $reader->u32();
        $length = $reader->u32();
        if ($parameters > 16 || $captures > 16 || $locals > 64) {
            throw new InvalidBytecode('Function frame exceeds its format limits.');
        }
        $inputs = [];
        for ($index = 0; $index < $parameters + $captures; ++$index) {
            $inputs[] = $reader->u8();
        }
        return new FunctionDescriptor(
            $symbol, $owner === Wire::ABSENT ? null : $owner, $flags, $result,
            array_slice($inputs, 0, $parameters), array_slice($inputs, $parameters), $locals, $offset, $length,
        );
    }

    private static function constant(null|bool|int|string $constant): string
    {
        return match (true) {
            $constant === null => "\x00",
            $constant === false => "\x01",
            $constant === true => "\x02",
            is_int($constant) => "\x03" . Wire::i64($constant),
            default => "\x04" . Wire::string($constant),
        };
    }

    private static function u16(int $value): string
    {
        return Wire::unsigned(2, $value);
    }

    private static function count(Reader $reader, int $limit, bool $required = false): int
    {
        $count = $reader->u16();
        if ($count > $limit || ($required && $count === 0)) {
            throw new InvalidBytecode('Invalid bytecode record count.');
        }
        return $count;
    }

    private static function table(array $records, callable $encode): string
    {
        return self::u16(count($records)) . implode('', array_map($encode, $records));
    }

    private static function readTable(string $bytes, int $limit, callable $decode, bool $required = false): array
    {
        $reader = new Reader($bytes);
        $count = self::count($reader, $limit, $required);
        $result = [];
        for ($index = 0; $index < $count; ++$index) {
            $result[] = $decode($reader);
        }
        $reader->finish();
        return $result;
    }
}
