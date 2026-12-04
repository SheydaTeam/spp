<?php
declare(strict_types=1);

use Spp\Compiler\CompilationException;
use Spp\Compiler\Compiler;
use Spp\Compiler\NativePolicy;
use Spp\Compiler\Source\SourceFile;

require dirname(__DIR__, 2) . '/Libs/vendor/autoload.php';

$compiler = new Compiler(new NativePolicy(['add_filter' => ['wp_date']]));
$cases = [
    ['same-unit alias', true, 'use function Poc\\Profile\\helper as local; function helper(): string { return "ok"; } function render(): string { return local(); }'],
    ['same-unit object', true, 'final class Converter { public function __construct() {} public function label(): string { return "date"; } } function render(): string { $value = new Converter(); return $value->label(); }'],
    ['external class provider', true, 'final class Converter { public function __construct() {} }'],
    ['external function provider', true, 'function render(): string { return "date"; }'],
    ['cross-file class', false, 'use Poc\\ClassProvider\\Converter; function render(): void { $value = new Converter(); }'],
    ['cross-file function', false, 'use function Poc\\FunctionProvider\\render as label; function page(): string { return label(); }'],
    ['shared constant', false, 'function label(): string { return \\PERSCA_PLUGIN_VERSION; }'],
    ['interface', false, 'interface Formatter { public function format(): string; }'],
    ['trait', false, 'trait Formatter { public function format(): string { return "date"; } }'],
    ['inheritance', false, 'final class Converter extends PlatformConverter { public function __construct() {} }'],
    ['static method', false, 'final class Converter { public function __construct() {} public static function label(): string { return "date"; } }'],
    ['autoload', false, 'function loader(): void { \\spl_autoload_register("Poc\\Profile\\loader"); }'],
    ['relative require', false, 'function load(): void { require __DIR__ . "/includes/Converter.php"; }'],
    ['relative include', false, 'function load(): void { include __DIR__ . "/include.php"; }'],
    ['native initialization', false, 'function boot(): void {} boot();'],
    ['duplicate declaration', false, 'function label(): string { return "a"; } function LABEL(): string { return "b"; }'],
    ['four-argument WordPress hook', false, <<<'SOURCE'
final class Converter {
    public function __construct() {}
    public function format(string $value, string $format): string { return $value; }
    public function bind(): void { \add_filter('wp_date', [$this, 'format'], 10, 4); }
}
SOURCE],
];

foreach ($cases as [$name, $accepted, $body]) {
    $namespace = match ($name) {
        'external class provider' => 'Poc\\ClassProvider',
        'external function provider' => 'Poc\\FunctionProvider',
        default => 'Poc\\Profile',
    };
    $source = new SourceFile('profile.php', '<?php declare(strict_types=1); namespace ' . $namespace . '; ' . $body);
    try {
        // Compile each unit on its own, including the two provider declarations.
        $compiler->compile([$source]);
    } catch (CompilationException $error) {
        if ($accepted) {
            throw $error;
        }
        $diagnostic = $error->diagnostics[0];
        printf("UNSUPPORTED %s | %s | %s\n", $name, $diagnostic->code->value, $diagnostic->featureId);
        continue;
    }
    if (!$accepted) {
        throw new RuntimeException('Unexpected acceptance of ' . $name);
    }
    printf("SUPPORTED %s\n", $name);
}
