<?php
declare(strict_types=1);

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;
use Spp\Build\ProtectedArtifactService;
use Spp\Build\ProtectedProductConfig;
use Spp\Build\ProtectedSourceUnit;
use Spp\Compiler\Package\SodiumReleaseSigner;
use Spp\Compiler\Source\ParserAdapter;
use Spp\Compiler\Source\SourceFile;
use Spp\Format\Spb\PackageError;
use Spp\Runtime\Bridge\WordPressDispatcher;
use Spp\Runtime\ModuleConfig;
use Spp\Runtime\Runtime;
use Spp\Runtime\RuntimeError;

$repo = dirname(__DIR__, 2);
require $repo . '/Libs/vendor/autoload.php';
require $repo . '/tests/package/fixtures.php';

if ($argc !== 3 || ($wordpress = realpath($argv[1])) === false
    || !is_file($wordpress . '/wp-includes/option.php') || !mkdir($argv[2], 0700)) {
    fwrite(STDERR, "Usage: php hamarz-static-callback.php <WordPress root> <new fixture directory>\n");
    exit(2);
}
$output = realpath($argv[2]);

function confirm(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$source = file_get_contents($repo . '/example/sheyda-hamarz/Init.php');
$parsed = (new ParserAdapter())->parse(new SourceFile('Init.php', $source));
$namespace = $parsed->statements[0] ?? null;
confirm($namespace instanceof Node\Stmt\Namespace_ && $namespace->name?->toString() === 'Sheyda\HamArz',
    'Unexpected HamArz source namespace.');
$class = (new NodeFinder())->findFirst($namespace->stmts,
    static fn (Node $node): bool => $node instanceof Node\Stmt\Class_ && $node->name?->toString() === 'Init');
$method = $class?->getMethod('flush_wp_cron_status_cache');
confirm($method !== null && $method->isPublic() && $method->isStatic() && $method->params === []
    && $method->returnType === null && !$method->byRef && count($method->stmts ?? []) === 1,
    'The fixture requires the original public static, zero-argument HamArz callback.');
$statement = $method->stmts[0];
$call = $statement instanceof Node\Stmt\Expression ? $statement->expr : null;
$argument = $call instanceof Node\Expr\FuncCall ? ($call->args[0] ?? null) : null;
confirm($call instanceof Node\Expr\FuncCall && $call->name instanceof Node\Name
    && $call->name->toString() === 'delete_transient' && count($call->args) === 1
    && $argument instanceof Node\Arg && $argument->value instanceof Node\Scalar\String_
    && $argument->value->value === 'sheyda_hamarz-cron-test-ok'
    && !$argument->byRef && !$argument->unpack && $argument->name === null,
    'The fixture only extracts the checked native transient deletion.');
$call->name = new Node\Name\FullyQualified('delete_transient');
$printer = new Standard();
$unit = new ProtectedSourceUnit(new SourceFile('callback.php',
    "<?php\nnamespace Spp\\Fixture\\HamArz;\nfunction flush(): void {\n" . $printer->prettyPrint([$statement]) . "\n}\n"),
    ['Spp\Fixture\HamArz\flush']);
$peer = new ProtectedSourceUnit(new SourceFile('peer.php', <<<'PHP'
<?php
namespace Spp\Fixture\HamArz;

function ready(): string {
    return 'hamarz-group-peer-ready';
}
PHP), ['Spp\Fixture\HamArz\ready']);
$config = ProtectedProductConfig::fromArray([
    'productId' => TEST_PRODUCT, 'buildId' => 'hamarz-callback-fixture', 'uuid' => TEST_UUID, 'keyId' => TEST_KEY,
    'hooks' => ['delete_transient' => [$argument->value->value]],
]);
$stream = fopen('php://memory', 'w+b');
$secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(
    hex2bin('9d61b19deffd5a60ba844af492ec2cc44449c5697b326919703bac031cae7f60'),
));
fwrite($stream, $secret);
sodium_memzero($secret);
rewind($stream);
$signer = SodiumReleaseSigner::fromStream($stream);
fclose($stream);
$keys = testContext()->keys();
$service = new ProtectedArtifactService();
try {
    $failed = $service->build(ProtectedProductConfig::fromArray([
        'productId' => TEST_PRODUCT, 'buildId' => 'hamarz-callback-fixture', 'uuid' => TEST_UUID, 'keyId' => TEST_KEY,
    ]), [$unit], $keys, $signer);
    confirm(!$failed->isSuccessful() && $failed->diagnostics[0]->feature === 'native-import'
        && $failed->deploymentFiles() === [], 'A product must explicitly allow the native transient name.');
    $result = $service->build($config, [$unit], $keys, $signer);
    confirm($result->isSuccessful(), json_encode($result, JSON_THROW_ON_ERROR));
    $service->validate($result, $config, $keys);
    $group = $service->build($config, [$unit, $peer], $keys, $signer);
    confirm($group->isSuccessful(), json_encode($group, JSON_THROW_ON_ERROR));
    $service->validate($group, $config, $keys);
    confirm(array_intersect_key($group->files, $result->files) === $result->files,
        'Adding an independent unit must preserve the exact original callback artifact.');
} finally {
    $signer->close();
}

foreach ($group->deploymentFiles() as $path => $bytes) {
    $target = $output . '/' . $path;
    $directory = dirname($target);
    confirm(is_dir($directory) || mkdir($directory, 0700, true), 'Create fixture directories.');
    confirm(file_put_contents($target, $bytes) === strlen($bytes), 'Write verified fixture files.');
}

// This test facade models one method's PHP ABI. Its implementation resides in callback.spb.
$facade = <<<'PHP'
<?php
namespace Sheyda\HamArz;

if (!\class_exists(Init::class)) {
    (require __DIR__ . '/callback.php')->close();
    class Init {
        public static function flush_wp_cron_status_cache() {
            static $module;
            $module ??= require __DIR__ . '/callback.php';
            $module->invoke('Spp\Fixture\HamArz\flush');
        }
    }
}
PHP;
$entry = $output . '/init-callback-adapter.php';
confirm(file_put_contents($entry, $facade) === strlen($facade), 'Write callback ABI fixture.');
define('ABSPATH', $wordpress . '/');
define('WPINC', 'wp-includes');
foreach (['load.php', 'plugin.php', 'cache.php', 'option.php'] as $file) {
    require ABSPATH . WPINC . '/' . $file;
}
wp_cache_init();
wp_using_ext_object_cache(true);

$package = $output . '/callback.spb';
rename($package, $package . '.saved');
try {
    try {
        require $entry;
        throw new LogicException('The class was published without its SPB.');
    } catch (RuntimeException $error) {
        confirm(method_exists($error, 'errorCode') && $error->errorCode() === 'SPP_PACKAGE_IO'
            && !class_exists('Sheyda\HamArz\Init', false), 'Load errors must precede native class publication.');
    }
} finally {
    rename($package . '.saved', $package);
}
require $entry;
class SppHamArzLegacyInit extends \Sheyda\HamArz\Init {}
$callback = ['Sheyda\HamArz\Init', 'flush_wp_cron_status_cache'];
$hook = 'spp_hamarz_fixture_flush';
$transient = $argument->value->value;
wp_cache_set($transient, 'present', 'transient');
add_action($hook, $callback, 10, 0);
do_action($hook);
confirm(wp_cache_get($transient, 'transient') === false, 'The signed callback must delete the WordPress transient.');
confirm(remove_action($hook, $callback, 10), 'The native static callback must have removable identity.');
wp_cache_set($transient, 'present', 'transient');
do_action($hook);
confirm(wp_cache_get($transient, 'transient') === 'present', 'The removed callback must not run.');
SppHamArzLegacyInit::flush_wp_cron_status_cache();
confirm(wp_cache_get($transient, 'transient') === false, 'The legacy subclass must retain native access.');
printf("PASS: signed HamArz cache-reset method, native PHP class and WordPress hook identity on PHP %s\n", PHP_VERSION);

// The trusted test host pins the verified Build API inventory and preloads all
// signed SPBs within one Runtime before declaring a native class.
$policy = $config->base()->nativePolicy->bytecodePolicy();
$modules = [];
$ids = [];
foreach ($group->manifest['units'] as $record) {
    $id = $record['artifactId'];
    $ids[$record['source']] = $id;
    $modules[$id] = new ModuleConfig($record['package']['path'], $keys, $record['functions'],
        $record['classes'], $policy, $record['package']['sha256']);
}
confirm(array_keys($ids) === ['callback.php', 'peer.php'], 'Verify the callback before its peer.');
$publishGroup = static function () use ($output, $modules, $ids, $policy): Runtime {
    $runtime = new Runtime($output, $modules, new WordPressDispatcher($policy));
    try {
        foreach (array_keys($modules) as $id) {
            $runtime->load($id);
        }
    } catch (Throwable $error) {
        $runtime->close();
        throw $error;
    }

    class SppHamArzGroupInit {
        public static Closure $flush;

        public static function flush_wp_cron_status_cache() {
            (self::$flush)();
        }
    }
    SppHamArzGroupInit::$flush = static fn () => $runtime->invoke($ids['callback.php'], 'Spp\Fixture\HamArz\flush');
    return $runtime;
};

$peerPackage = $output . '/peer.spb';
$peerBytes = $group->files['peer.spb'];
$modified = str_replace('hamarz-group-peer-ready', 'hamarz-group-peer-xeady', $peerBytes, $changes);
confirm($changes === 1, 'Change exactly one occurrence in the signed peer payload.');
wp_cache_set($transient, 'present', 'transient');
foreach ([
    'SPP_PACKAGE_IO' => null,
    'SPP_DIGEST' => $modified,
    'SPP_COMPATIBILITY' => $group->files['callback.spb'],
] as $code => $replacement) {
    try {
        confirm($replacement === null ? unlink($peerPackage)
            : file_put_contents($peerPackage, $replacement) === strlen($replacement), 'Stage the rejected peer case.');
        try {
            $publishGroup();
            throw new LogicException('A failed group published its first class.');
        } catch (RuntimeError | PackageError $error) {
            confirm($error->errorCode() === $code && !class_exists('SppHamArzGroupInit', false)
                && wp_cache_get($transient, 'transient') === 'present',
                'Reject the peer before class publication or protected effects. Observed ' . $error->errorCode());
        }
    } finally {
        confirm(file_put_contents($peerPackage, $peerBytes) === strlen($peerBytes), 'Restore the signed peer.');
    }
}

$runtime = $publishGroup();
try {
    confirm($runtime->invoke($ids['peer.php'], 'Spp\Fixture\HamArz\ready') === 'hamarz-group-peer-ready',
        'Call the verified peer at its exact module and symbol.');
    add_action($hook, [SppHamArzGroupInit::class, 'flush_wp_cron_status_cache'], 10, 0);
    do_action($hook);
    confirm(wp_cache_get($transient, 'transient') === false,
        'The callback must run through the Runtime that verified both members.');
    confirm(remove_action($hook, [SppHamArzGroupInit::class, 'flush_wp_cron_status_cache'], 10),
        'The group class must preserve WordPress callback identity.');
} finally {
    $runtime->close();
}
printf("PASS: signed two-unit preload and fail-closed class publication on PHP %s\n", PHP_VERSION);
