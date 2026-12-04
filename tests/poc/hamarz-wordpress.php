<?php
declare(strict_types=1);

use Sheyda\HamArz\ApplyPrice;
use Sheyda\HamArz\Init;
use Sheyda\HamArz\Panel;
use Sheyda\HamArz\Utils;

if ($argc !== 3 || !in_array($argv[1], ['activate', 'exercise', 'deactivate', 'inactive'], true)
    || !is_file($argv[2] . '/.spp-test-site') || !is_file($argv[2] . '/wp-load.php')) {
    fwrite(STDERR, "Run hamarz-wordpress.php through hamarz-wordpress.sh.\n");
    exit(2);
}

function expectHamArz(bool $passed, string $scenario): void
{
    if (!$passed) {
        throw new RuntimeException($scenario);
    }
}

$sppStage = $argv[1];
$_SERVER['HTTP_HOST'] = 'spp.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require $argv[2] . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$plugin = 'sheyda-hamarz/HamArz.php';

if ($sppStage === 'activate') {
    foreach (['woocommerce/woocommerce.php', 'elementor/elementor.php', $plugin] as $file) {
        $result = activate_plugin($file);
        expectHamArz(!is_wp_error($result), 'Activation failed for ' . $file
            . (is_wp_error($result) ? ': ' . $result->get_error_message() : ''));
        expectHamArz(is_plugin_active($file), 'Plugin did not become active: ' . $file);
    }
    echo "PASS: WordPress activates HamArz, WooCommerce and Elementor\n";
    exit(0);
}

if ($sppStage === 'inactive') {
    expectHamArz(!is_plugin_active($plugin), 'WordPress persists deactivation');
    expectHamArz(!class_exists(Init::class, false), 'Fresh inactive request omits HamArz Init');
    expectHamArz(!has_action('init', [Init::class, 'init']), 'Fresh inactive request omits HamArz initialization hook');
    echo "PASS: fresh WordPress request after HamArz deactivation\n";
    exit(0);
}

expectHamArz(is_plugin_active($plugin), 'WordPress loads the active HamArz plugin in a new request');
if ($sppStage === 'deactivate') {
    deactivate_plugins($plugin);
    expectHamArz(!is_plugin_active($plugin), 'WordPress deactivates HamArz');
    echo "PASS: WordPress deactivates HamArz\n";
    exit(0);
}

expectHamArz(has_action('init', [Init::class, 'init']) === 2, 'HamArz registers its native initialization callback');
expectHamArz(\Sheyda\HamArz\PreInit::$panel_loaded, 'The fixture loads the real Sheyda Panel dependency');
foreach ([Init::class, Utils::class, ApplyPrice::class, Panel::class] as $class) {
    $legacy = 'SheydaHamArz' . substr($class, strrpos($class, '\\') + 1);
    expectHamArz(class_exists($class, false) && is_subclass_of($legacy, $class),
        'HamArz exposes the native class and its legacy subclass: ' . $class);
}

$panel = \Sheyda\PanelFactory::panel(SHEYDA_HAMARZ_PANEL_NAME);
expectHamArz($panel instanceof Panel && $panel instanceof \Sheyda\Panel, 'HamArz registers a real panel instance');
expectHamArz(Utils::convert_ir_currency(1230, 'IRR', 'IRT') === 123, 'Native currency conversion returns 123 toman');

$product = new WC_Product_Simple();
$product->set_name('SPP HamArz baseline product');
$product->set_regular_price('1000');
$product->set_sale_price('700');
$product->set_price('700');
$productId = $product->save();
expectHamArz($productId > 0, 'WooCommerce saves the fixture product');
$product = wc_get_product($productId);
expectHamArz($product instanceof WC_Product_Simple, 'WooCommerce reloads the fixture product');

$price = new ApplyPrice([
    'product_id' => $productId,
    'product' => $product,
    'options' => ['currency' => 'TEST', 'additional_price' => 5],
    'base_regular_price' => 100,
    'base_sale_price' => 80,
    'currencies' => ['TEST' => (object) ['value' => 20, 'calc_order' => 'add', 'additional_value' => 10]],
    'wc_currency' => 'IRR',
]);
$price->convert_price();
expectHamArz(!$price->error && $price->regular_price === 3005 && $price->sale_price === 2405
    && $price->get_active_price() === 2405, 'HamArz computes regular, sale and active prices from a real product');
$emissions = [];
add_action('sheyda/hamarz/product/price_updated', static function (int $id) use (&$emissions): void {
    $emissions[] = $id;
});
expectHamArz($price->save() === true, 'HamArz saves the calculated prices');
$product = wc_get_product($productId);
expectHamArz($product->get_regular_price('edit') === '3005'
    && $product->get_sale_price('edit') === '2405' && $product->get_price('edit') === '2405',
    'WooCommerce persists the converted prices');
expectHamArz($emissions === [$productId], 'HamArz dispatches its price-updated hook');

printf("PASS: HamArz %s class ABI, panel and persisted pricing on WordPress %s, WooCommerce %s, Elementor %s, Sheyda Panel %s, PHP %s\n",
    SHEYDA_HAMARZ_VERSION, $wp_version, WC_VERSION, ELEMENTOR_VERSION, SHEYDA_VERSION, PHP_VERSION);
