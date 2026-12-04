<?php
declare(strict_types=1);

use Spp\Format\Capability;
use Spp\Format\ImportPolicy;
use Spp\Runtime\Bridge\WordPressDispatcher;
use Spp\Runtime\ModuleConfig;
use Spp\Runtime\Runtime;
use Spp\Runtime\RuntimeError;
use Spp\Tests\WordPress\ReferenceRuntime as Ref;

if ($argc !== 3 || ($wordpress = realpath($argv[1])) === false || ($fixtures = realpath($argv[2])) === false) {
    fwrite(STDERR, "Usage: php signed-poc.php <WordPress core directory> <signed fixture directory>\n");
    exit(2);
}

require dirname(__DIR__, 2) . '/packages/runtime/autoload.php';
require dirname(__DIR__, 2) . '/tests/package/fixtures.php';
require __DIR__ . '/fixture/ReferenceRuntime.php';

function expectSame($expected, $actual, string $scenario): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($scenario . ': expected ' . var_export($expected, true)
            . ', got ' . var_export($actual, true));
    }
}

function expectError(string $code, callable $call): RuntimeError
{
    try {
        $call();
    } catch (RuntimeError $error) {
        expectSame($code, $error->errorCode(), 'Stable runtime error');
        return $error;
    }
    throw new RuntimeException('Expected ' . $code);
}

// Exercise loading before WordPress exports are available.
$early = Ref::create($fixtures);
expectError(RuntimeError::NATIVE_UNAVAILABLE, fn () => $early->load('labels'));
foreach (['version.php', 'plugin.php', 'pomo/translations.php', 'l10n.php'] as $file) {
    require $wordpress . '/wp-includes/' . $file;
}
$early->load('labels');
$early->close();

require dirname(__DIR__) . '/runtime/weak-native-source.php';
$weakPolicy = new ImportPolicy(['do_action' => [Ref::REFRESHED]]);
$weakRuntime = new Runtime($fixtures, [
    'dispatch' => new ModuleConfig('weak-native.spb', testContext()->keys(), ['Spp\Fixture\WeakNative\dispatch'], [], $weakPolicy),
], new WordPressDispatcher($weakPolicy));
$payloads = [];
$observePayload = static function (mixed $payload) use (&$payloads): void {
    $payloads[] = $payload;
};
add_action(Ref::REFRESHED, $observePayload);
do_action(Ref::REFRESHED, 7);
\Spp\Fixture\WeakNative\dispatch('7');
$weakRuntime->invoke('dispatch', 'Spp\Fixture\WeakNative\dispatch', ['7']);
expectSame([7, '7', '7'], $payloads, 'WordPress forwards untyped action arguments unchanged');
remove_action(Ref::REFRESHED, $observePayload);
$weakRuntime->close();

$dispatcher = new WordPressDispatcher(Ref::policy());
$host = new Runtime($fixtures, [], $dispatcher);
expectError(RuntimeError::NATIVE_UNAVAILABLE, fn () => $dispatcher->dispatch(65535, []));
expectError(RuntimeError::TYPE, fn () => $dispatcher->dispatch(1, [Ref::FILTER]));
expectError(RuntimeError::TYPE, fn () => $dispatcher->dispatch(5, [Ref::REFRESH, 'undeclared for dispatch']));
expectError(RuntimeError::TYPE, fn () => $dispatcher->dispatch(5, [Ref::REFRESHED, 1]));
$host->close();

$disabled = Ref::create($fixtures, 'poc.spb', new ImportPolicy());
expectError(RuntimeError::BYTECODE, fn () => $disabled->load('labels'));
$disabled->close();
foreach (['unknown-import.spb', 'missing-import.spb'] as $invalidImport) {
    $invalid = Ref::create($fixtures, $invalidImport);
    expectError(RuntimeError::BYTECODE, fn () => $invalid->load('labels'));
    $invalid->close();
}
$tampered = Ref::create($fixtures, 'tampered.spb');
expectError('SPP_SIGNATURE', fn () => $tampered->load('labels'));
$tampered->close();
expectSame(false, has_filter(Ref::FILTER), 'Rejected module adds no callbacks');

$catalog = new Translations();
$catalog->add_entry(['singular' => 'Inventory', 'translations' => ['Stock']]);
$catalog->add_entry(['singular' => 'Orders', 'translations' => ['Order history']]);
$l10n['spp-poc'] = $catalog;

$runtime = Ref::create($fixtures);
try {
    $runtime->construct('labels', Ref::LABEL_CLASS, ['']);
    throw new RuntimeException('Expected the approved constructor exception');
} catch (InvalidArgumentException $error) {
    expectSame(Ref::EMPTY_PREFIX, $error->getMessage(), 'Approved constructor exception');
}

$first = $runtime->construct('labels', Ref::LABEL_CLASS, ['Retail: ']);
$second = $runtime->construct('labels', Ref::LABEL_CLASS, ['Warehouse: ']);
$observed = [];
add_action(Ref::REFRESHED, static function (string $prefix) use (&$observed): void {
    $observed[] = [$prefix, translate('Inventory', 'spp-poc')];
}, 10, 1);
add_filter(Ref::FILTER, static function (string $value): string {
    return strtoupper($value);
}, 9, 1);

// An earlier native action installs the first protected action during dispatch.
$install = static function () use ($runtime, $first): void {
    $runtime->invokeMethod($first, 'register');
};
add_action(Ref::REFRESH, $install, 5, 0);
do_action(Ref::REFRESH, 'ignored');
expectSame([['Retail: ', 'Retail: STOCK']], $observed, 'Registration during an active hook');
remove_action(Ref::REFRESH, $install, 5);

$method = array_values($wp_filter[Ref::FILTER]->callbacks[10])[0]['function'];
$action = array_values($wp_filter[Ref::REFRESH]->callbacks[10])[0]['function'];
$runtime->invokeMethod($first, 'register');
expectSame($method, array_values($wp_filter[Ref::FILTER]->callbacks[10])[0]['function'], 'Stable method identity');
expectSame($action, array_values($wp_filter[Ref::REFRESH]->callbacks[10])[0]['function'], 'Stable closure identity');
$runtime->invokeMethod($second, 'register');
expectSame(2, count($wp_filter[Ref::FILTER]->callbacks[10]), 'Repeated filter registration replaces one entry');
expectSame(2, count($wp_filter[Ref::REFRESH]->callbacks[10]), 'Repeated action registration replaces one entry');
expectSame(false, remove_filter(Ref::FILTER, $method, 11), 'Wrong filter priority');
expectSame(false, remove_action(Ref::REFRESH, $action, 9), 'Wrong action priority');
expectSame('Warehouse: Retail: STOCK', translate('Inventory', 'spp-poc'), 'Filter order and return propagation');
expectSame('ORDER HISTORY', translate('Orders', 'spp-poc'), 'Original label is forwarded separately');
expectSame('Warehouse: Retail: 42', apply_filters(Ref::FILTER, 42, 'Inventory', 'unused'), 'Weak binding and accepted arguments');

do_action(Ref::REFRESH, 'unused by the zero-argument wrappers');
expectSame([
    ['Retail: ', 'Retail: STOCK'],
    ['Retail: ', 'Warehouse: Retail: STOCK'],
    ['Warehouse: ', 'Warehouse: Retail: STOCK'],
], $observed, 'Capture identity, action argument count and synchronous filter re-entry');

$runtime->invokeMethod($first, 'unregister');
$runtime->invokeMethod($first, 'unregister');
expectSame(false, has_filter(Ref::FILTER, $method), 'Protected removal resolves the registered method wrapper');
expectSame(false, has_action(Ref::REFRESH, $action), 'Protected removal resolves the registered closure wrapper');
expectSame('Warehouse: STOCK', translate('Inventory', 'spp-poc'), 'Removed method no longer runs');
do_action(Ref::REFRESH);
expectSame(4, count($observed), 'Removed action no longer runs');
expectSame(['Warehouse: ', 'Warehouse: STOCK'], $observed[3], 'Remaining action runs');

$failing = static function (): void {
    throw new LogicException('Fixture-private native message');
};
add_action(Ref::REFRESHED, $failing, 5, 0);
$error = expectError(RuntimeError::NATIVE_FAILURE, fn () => do_action(Ref::REFRESH));
expectSame(null, $error->getPrevious(), 'Unexpected throwable has no retained cause');
expectSame(false, strpos($error->getMessage(), 'Fixture-private'), 'Unexpected throwable message is redacted');
remove_action(Ref::REFRESHED, $failing, 5);

$runtime->close();
expectSame(false, has_action(Ref::REFRESH), 'Request close removes remaining action');
expectSame('STOCK', translate('Inventory', 'spp-poc'), 'Request close leaves unrelated native callbacks intact');
expectError(RuntimeError::ENTRY, fn () => $runtime->invokeMethod($second, 'decorate', ['Stock', 'Inventory']));

$capped = Ref::create($fixtures, 'poc.spb', null, 1);
$limited = $capped->construct('labels', Ref::LABEL_CLASS, ['Limited: ']);
expectError(RuntimeError::LIMIT, fn () => $capped->invokeMethod($limited, 'register'));
expectSame('Limited: STOCK', translate('Inventory', 'spp-poc'), 'Earlier native side effect is tracked after a limit');
$capped->close();
expectSame('STOCK', translate('Inventory', 'spp-poc'), 'Close cleans up partial registration');

$transient = 'sheyda_hamarz-cron-test-ok';
$otherTransient = 'spp-unapproved-transient';
$transientPolicy = new ImportPolicy(['delete_transient' => [$transient]]);
$transientDispatcher = new WordPressDispatcher($transientPolicy);
$transientRuntime = new Runtime($fixtures, [], $transientDispatcher);
expectError(RuntimeError::NATIVE_UNAVAILABLE, fn () => $transientDispatcher->dispatch(Capability::DELETE_TRANSIENT, [$transient]));

// Use WordPress's own in-memory cache path so these tests need no database.
define('ABSPATH', $wordpress . '/');
define('WPINC', 'wp-includes');
foreach (['load.php', 'cache.php', 'option.php'] as $file) {
    require_once ABSPATH . WPINC . '/' . $file;
}
wp_cache_init();
wp_using_ext_object_cache(true);
wp_cache_set($transient, 'erase', 'transient');
wp_cache_set($otherTransient, 'preserve', 'transient');
expectError(RuntimeError::TYPE, fn () => $transientDispatcher->dispatch(Capability::DELETE_TRANSIENT, [$otherTransient]));
expectError(RuntimeError::TYPE, fn () => $transientDispatcher->dispatch(Capability::DELETE_TRANSIENT, [$transient, 0]));
expectError(RuntimeError::TYPE, fn () => $transientDispatcher->dispatch(Capability::DELETE_TRANSIENT, [1]));
expectSame(true, $transientDispatcher->dispatch(Capability::DELETE_TRANSIENT, [$transient]), 'WordPress reports deletion');
expectSame(false, wp_cache_get($transient, 'transient'), 'Approved transient was deleted');
expectSame('preserve', wp_cache_get($otherTransient, 'transient'), 'Other transient remains');
expectSame(false, $transientDispatcher->dispatch(Capability::DELETE_TRANSIENT, [$transient]), 'WordPress reports missing transient');
$transientRuntime->close();

printf("PASS: signed bridge with native WordPress %s hooks on PHP %s\n", $wp_version, PHP_VERSION);
