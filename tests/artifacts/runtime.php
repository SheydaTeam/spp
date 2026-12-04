<?php
declare(strict_types=1);

// This suite loads only the deployed runtime copies.
if ($argc < 2 || $argc > 3 || ($root = realpath($argv[1])) === false) {
    exit(2);
}

function confirm(bool $result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $test, string $code): void
{
    try {
        $test();
    } catch (RuntimeException $error) {
        $actual = method_exists($error, 'errorCode') ? $error->errorCode() : $error->getMessage();
        confirm($actual === $code, 'Expected ' . $code . ', got ' . $actual);
        return;
    }
    throw new RuntimeException('Expected failure ' . $code);
}

confirm(!class_exists('Composer\Autoload\ClassLoader', false), 'Composer is absent.');
if (getenv('SPP_TEST_NO_NATIVE') === '1') {
    confirm(!function_exists('sodium_crypto_sign_verify_detached') && !function_exists('openssl_verify'),
        'Native crypto verification is disabled.');
}
$main = require $root . '/multi/plugin.php';
confirm($main->invoke('Fixture\Plugin\label') === 'plugin-value', 'Module load binds a trusted export.');
$z = require $root . '/multi/Z/Admin.php';
confirm($z->invoke('Fixture\Z\label') === 'nested-z', 'Nested path and same-unit alias use the verified module.');
rejects(static fn () => $z->invoke('Fixture\Z\format'), 'SPP_ENTRY');
$a = require $root . '/multi/A/Admin.PHP';
$box = $a->construct('Fixture\A\Box', ['native-host']);
confirm($a->invokeMethod($box, 'label') === 'native-host', 'Scoped class and method handles.');
$repeat = require $root . '/multi/plugin.php';
$other = require $root . '/other/plugin.php';
confirm($repeat->invoke('Fixture\Plugin\label') === 'plugin-value'
    && $other->invoke('Fixture\Plugin\label') === 'plugin-value'
    && get_class($main) === get_class($repeat) && get_class($main) !== get_class($other),
    'Repeated loads and separate product bundles coexist.');
confirm(!function_exists('Fixture\Plugin\label') && !class_exists('Fixture\A\Box', false),
    'Protected declarations remain in the VM.');
foreach ([$main, $z, $a, $repeat, $other] as $handle) {
    $handle->close();
}

$single = $root . '/single';
$entry = $single . '/plugin.php';
$artifact = require $entry;
confirm($artifact->invoke('Fixture\Plugin\label') === 'plugin-value', 'Single build works in its own layout.');
$artifact->close();
$weak = require $root . '/weak/Weak.php';
confirm($weak->invoke('Fixture\Weak\argument') === 42, 'Weak distributed artifact coerces a protected argument.');
confirm($weak->invoke('Fixture\Weak\returned') === 34, 'Weak distributed artifact coerces a protected return.');
$box = $weak->construct('Fixture\Weak\Box');
confirm($weak->invokeMethod($box, 'value') === '7', 'Weak distributed artifact coerces a typed-property store.');
$weak->close();
if ($argc === 3) {
    define('ABSPATH', rtrim($argv[2], '/') . '/');
    define('WPINC', 'wp-includes');
    define('KB_IN_BYTES', 1024);
    require ABSPATH . 'wp-includes/plugin.php';
    require ABSPATH . 'wp-includes/functions.php';
    require ABSPATH . 'wp-includes/pomo/translations.php';
    require ABSPATH . 'wp-includes/l10n.php';
    require ABSPATH . 'wp-admin/includes/plugin.php';
    $metadata = get_plugin_data($entry, false, false);
    confirm($metadata['Name'] === 'SPP Protected Fixture' && $metadata['Version'] === '1.2.3'
        && $metadata['TextDomain'] === 'spp-artifact-fixture' && $metadata['RequiresPHP'] === '8.0',
        'Native WordPress discovers generated metadata.');
    echo "PASS: WordPress plugin header discovery\n";
    $l10n['spp-poc'] = new NOOP_Translations();
    $runtime = require $root . '/wordpress/Labels.php';
    $labels = $runtime->construct('Sheyda\Spp\Fixture\LabelFilter', ['Shop: ']);
    $runtime->invokeMethod($labels, 'register');
    confirm(translate('Inventory', 'spp-poc') === 'Shop: Inventory', 'Scoped runtime dispatches a native WordPress filter.');
    $runtime->invokeMethod($labels, 'unregister');
    confirm(translate('Inventory', 'spp-poc') === 'Inventory', 'Scoped runtime removes its callback by identity.');
    $runtime->close();
    echo "PASS: native WordPress bridge through the generated artifact\n";
}

// Modify only this process's disposable copy and restore it after each assertion.
$runtimePath = $single . '/spp-runtime/bootstrap.php';
rename($runtimePath, $runtimePath . '.saved');
try {
    rejects(static fn () => require $entry, 'SPP_RUNTIME_UNAVAILABLE');
} finally {
    rename($runtimePath . '.saved', $runtimePath);
}
$spb = $single . '/plugin.spb';
$bytes = file_get_contents($spb);
unlink($spb);
try {
    rejects(static fn () => require $entry, 'SPP_PACKAGE_IO');
    symlink($root . '/other/plugin.spb', $spb);
    rejects(static fn () => require $entry, 'SPP_PACKAGE_IO');
} finally {
    if (is_link($spb)) {
        unlink($spb);
    }
    file_put_contents($spb, $bytes);
}

foreach ([
    ['fixture', 'SPP_FORMAT'],
    [substr($bytes, 0, -1) . chr(ord(substr($bytes, -1)) ^ 1), 'SPP_SIGNATURE'],
    [substr_replace($bytes, "\x00\x02", 8, 2), 'SPP_FORMAT'],
    [file_get_contents($root . '/future.spb'), 'SPP_COMPATIBILITY'],
    [file_get_contents($root . '/multi/Z/Admin.spb'), 'SPP_COMPATIBILITY'],
] as [$rejected, $code]) {
    file_put_contents($spb, $rejected);
    try {
        rejects(static fn () => require $entry, $code);
    } finally {
        file_put_contents($spb, $bytes);
    }
}
$load = require $runtimePath;
$id = 'unit-' . substr(hash('sha256', 'spp-fixture' . "\0" . 'plugin.php'), 0, 59);
rejects(static fn () => $load($id, $root . '/other/plugin.php'), 'SPP_PACKAGE_IO');
$loader = get_class($artifact);
foreach (['../plugin.php', '/plugin.php', 'spp-runtime/plugin.php', 'spp/plugin.php'] as $path) {
    rejects(static fn () => $loader::packagePath($path), 'SPP_PACKAGE_IO');
}
printf("PASS: isolated generated bootstraps, pure-PHP verification, execution and failure cases on PHP %s\n", PHP_VERSION);
