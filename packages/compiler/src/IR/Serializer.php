<?php
declare(strict_types=1);

namespace Spp\Compiler\IR;

use BackedEnum;
use ReflectionClass;
use Spp\Compiler\Source\SourceRange;

final class Serializer
{
    public function serialize(Program $program): string
    {
        return json_encode(
            ['version' => 1, 'modules' => $this->encode($program->modules)],
            JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ) . "\n";
    }

    private function encode(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof SourceRange) {
            return get_object_vars($value);
        }
        if ($value instanceof Node) {
            $fields = ['node' => (new ReflectionClass($value))->getShortName()];
            foreach (get_object_vars($value) as $key => $field) {
                $fields[$key] = $value instanceof Literal && $key === 'value' && is_string($field)
                    ? ['base64' => base64_encode($field)]
                    : $this->encode($field);
            }
            return $fields;
        }
        return is_array($value) ? array_map($this->encode(...), $value) : $value;
    }
}
