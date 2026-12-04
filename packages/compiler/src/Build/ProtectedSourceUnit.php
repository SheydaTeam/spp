<?php
declare(strict_types=1);

namespace Spp\Build;

use Spp\Compiler\Source\SourceFile;

final readonly class ProtectedSourceUnit
{
    public array $functions;
    public array $classes;

    /** @param list<string> $functions @param array<string, list<string>> $classes */
    public function __construct(public SourceFile $source, array $functions = [], array $classes = [])
    {
        [$this->functions, $this->classes] = self::exports($functions, $classes);
    }

    /** @internal @return array{list<string>, array<string, list<string>>} */
    public static function exports(array $functions, array $classes): array
    {
        $functions = self::names($functions, true);
        if (count($classes) > 128) {
            throw new BuildInputError('Too many exported classes.');
        }
        self::names(array_keys($classes), true);
        $validated = [];
        foreach ($classes as $class => $methods) {
            if (!is_array($methods)) {
                throw new BuildInputError('Provide public method names as lists.');
            }
            $validated[$class] = self::names($methods, false);
        }
        return [$functions, $validated];
    }

    private static function names(array $list, bool $qualified): array
    {
        if (!array_is_list($list) || count($list) > 512) {
            throw new BuildInputError('Provide unique export names as bounded lists.');
        }
        $seen = [];
        $names = [];
        foreach ($list as $name) {
            if (!is_string($name) || strlen($name) > 255) {
                throw new BuildInputError('An export name is invalid.');
            }
            foreach ($qualified ? explode('\\', $name) : [$name] as $part) {
                if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/D', $part) !== 1) {
                    throw new BuildInputError('An export name is invalid.');
                }
            }
            $folded = strtolower($name);
            if (isset($seen[$folded])) {
                throw new BuildInputError('An export name is listed more than once.');
            }
            $seen[$folded] = true;
            $names[] = $name;
        }
        return $names;
    }
}
