<?php
declare(strict_types=1);

use Spp\Tests\WordPress\FixturePlugin;
use Spp\Tests\WordPress\ReferenceRuntime;

if ($argc !== 3 || !in_array($argv[1], ['install', 'activate', 'shutdown', 'exercise', 'inactive'], true)
    || !is_file($argv[2] . '/wp-load.php') || !is_file($argv[2] . '/.spp-test-site')) {
    fwrite(STDERR, "Run site.php through run-site.sh.\n");
    exit(2);
}

function checkSite(bool $passed, string $scenario): void
{
    if (!$passed) {
        throw new RuntimeException($scenario);
    }
}

$sppStage = $argv[1];
$sppPlugin = 'spp-fixture/spp-bridge-fixture.php';
$_SERVER['HTTP_HOST'] = 'spp.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
if ($sppStage === 'install') {
    define('WP_INSTALLING', true);
}
require $argv[2] . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

if ($sppStage === 'install') {
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    add_filter('pre_wp_mail', '__return_true');
    $installation = wp_install('SPP integration fixture', 'sppadmin', 'admin@spp.test', false,
        '', bin2hex(random_bytes(24)));
    checkSite((int) $installation['user_id'] > 0, 'WordPress installation failed');
} elseif ($sppStage === 'activate') {
    foreach (['woocommerce/woocommerce.php', 'elementor/elementor.php', $sppPlugin] as $file) {
        $result = activate_plugin($file);
        checkSite(!is_wp_error($result), 'Activation failed for ' . $file
            . (is_wp_error($result) ? ': ' . $result->get_error_message() : ''));
        checkSite(is_plugin_active($file), 'Plugin did not become active: ' . $file);
    }
    checkSite(get_option(FixturePlugin::OPTION) === FixturePlugin::PREFIX, 'Activation wrote the WordPress option');
} elseif ($sppStage === 'shutdown') {
    checkSite(translate('Inventory', 'spp-poc') === FixturePlugin::PREFIX . 'Inventory', 'Protected filter is active');
    add_action('shutdown', static function (): void {
        checkSite(translate('Inventory', 'spp-poc') === 'Inventory', 'Shutdown removes the protected filter');
        checkSite(!has_action(ReferenceRuntime::REFRESH), 'Shutdown removes the protected action');
        echo "PASS: WordPress shutdown cleans up protected registrations\n";
    }, PHP_INT_MAX, 0);
} elseif ($sppStage === 'exercise') {
    checkSite(is_plugin_active($sppPlugin), 'WordPress loads the active fixture in a fresh request');
    checkSite(get_option(FixturePlugin::OPTION) === FixturePlugin::PREFIX, 'WordPress persisted the activation option');
    checkSite(translate('Inventory', 'spp-poc') === FixturePlugin::PREFIX . 'Inventory', 'Protected gettext filter runs');

    $refreshes = [];
    add_action(ReferenceRuntime::REFRESHED, static function (string $prefix) use (&$refreshes): void {
        $refreshes[] = $prefix;
    }, 10, 1);
    do_action(ReferenceRuntime::REFRESH);
    checkSite($refreshes === [FixturePlugin::PREFIX], 'Protected action forwards the captured option');

    $product = new WC_Product_Simple();
    $product->set_name('Inventory');
    checkSite($product->get_name('view') === FixturePlugin::PREFIX . 'Inventory', 'WooCommerce view getter uses the protected result');
    checkSite($product->get_name('edit') === 'Inventory', 'WooCommerce edit getter reads the stored value');

    $widget = Elementor\Plugin::$instance->elements_manager->create_element_instance([
        'id' => 'abcdef0', 'elType' => 'widget', 'widgetType' => 'spp-phase5-label', 'settings' => [],
    ]);
    checkSite($widget instanceof \Spp\Tests\WordPress\LabelWidget, 'Elementor discovers and constructs the registered widget');
    ob_start();
    $widget->render_content();
    $html = ob_get_clean();
    checkSite(strpos($html, '<span class="spp-phase5-label">Shop &lt;&amp;&gt;: Inventory</span>') !== false,
        'Elementor renders the escaped protected result');

    deactivate_plugins($sppPlugin);
    checkSite(!is_plugin_active($sppPlugin), 'WordPress deactivates the fixture');
    do_action(ReferenceRuntime::REFRESH);
    checkSite(count($refreshes) === 1, 'Deactivation removes the protected action in the same request');
    checkSite(translate('Inventory', 'spp-poc') === 'Inventory', 'Deactivation removes the protected filter');
    checkSite($product->get_name('view') === 'Inventory', 'Deactivation removes the native WooCommerce adapter');
    printf("PASS: WordPress %s, WooCommerce %s and Elementor %s on PHP %s\n",
        $wp_version, WC_VERSION, ELEMENTOR_VERSION, PHP_VERSION);
} else {
    checkSite(!is_plugin_active($sppPlugin), 'WordPress persists the deactivation');
    checkSite(!class_exists(FixturePlugin::class, false), 'Fresh request does not load the deactivated fixture');
    checkSite(translate('Inventory', 'spp-poc') === 'Inventory', 'Fresh request has no protected hook');
    echo "PASS: fresh WordPress request after deactivation\n";
}
