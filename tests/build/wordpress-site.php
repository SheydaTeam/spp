<?php
declare(strict_types=1);

if ($argc !== 3 || !in_array($argv[1], ['activate', 'exercise', 'inactive'], true)
    || !is_file($argv[2] . '/wp-load.php') || !is_file($argv[2] . '/.spp-test-site')) {
    fwrite(STDERR, "Run wordpress-site.php through the disposable site harness.\n");
    exit(2);
}

function checkProduct(bool $passed, string $scenario): void
{
    if (!$passed) {
        throw new RuntimeException($scenario);
    }
}

$sppStage = $argv[1];
$sppPlugin = 'spp-labels/spp-labels.php';
$_SERVER['HTTP_HOST'] = 'spp.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require $argv[2] . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

if ($sppStage === 'activate') {
    $result = activate_plugin($sppPlugin);
    checkProduct(!is_wp_error($result) && is_plugin_active($sppPlugin), 'Activate the published product directory');
} elseif ($sppStage === 'exercise') {
    checkProduct(is_plugin_active($sppPlugin), 'A fresh WordPress request loads the product');
    checkProduct(translate('Inventory', 'spp-poc') === 'Shop: Inventory', 'Published plugin runs the signed filter');
    $observed = [];
    add_action('spp_poc_labels_refreshed', static function (string $value) use (&$observed): void {
        $observed[] = $value;
    });
    do_action('spp_poc_refresh_labels');
    checkProduct($observed === ['Shop: '], 'Published plugin runs the signed closure');

    add_action('shutdown', static function (): void {
        checkProduct(translate('Inventory', 'spp-poc') === 'Inventory' && !has_action('spp_poc_refresh_labels'),
            'Request shutdown removes the released product hooks');
    }, PHP_INT_MAX, 0);
    deactivate_plugins($sppPlugin);
    printf("PASS: built product activation and protected execution on WordPress %s / PHP %s\n", $wp_version, PHP_VERSION);
} else {
    checkProduct(!is_plugin_active($sppPlugin) && translate('Inventory', 'spp-poc') === 'Inventory',
        'A new WordPress request after deactivation has no protected hooks');
    echo "PASS: built product deactivation persisted\n";
}
