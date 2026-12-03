<?php
/**
 * Plugin Name: SPP Bridge Integration Fixture
 * Description: Exercises a signed SPP reference package on a disposable WordPress site.
 */
declare(strict_types=1);

namespace Spp\Tests\WordPress;

use Elementor\Widgets_Manager;
use Spp\Runtime\InstanceHandle;
use Spp\Runtime\Runtime;
use Throwable;

if (!defined('ABSPATH')) {
    exit;
}

require_once SPP_TEST_REPO . '/packages/runtime/autoload.php';
require_once SPP_TEST_REPO . '/tests/package/fixtures.php';
require_once __DIR__ . '/ReferenceRuntime.php';

final class FixturePlugin
{
    public const OPTION = 'spp_phase5_prefix';
    public const PREFIX = 'Shop <&>: ';
    private static ?Runtime $runtime = null;
    private static ?InstanceHandle $label = null;

    public static function activate(): void
    {
        add_option(self::OPTION, self::PREFIX);
    }

    public static function start(): void
    {
        $prefix = get_option(self::OPTION);
        if (!is_string($prefix)) {
            throw new \RuntimeException('The fixture activation option is missing.');
        }

        $runtime = ReferenceRuntime::create(SPP_TEST_PACKAGES);
        try {
            $label = $runtime->construct('labels', ReferenceRuntime::LABEL_CLASS, [$prefix]);
            $runtime->invokeMethod($label, 'register');
        } catch (Throwable $error) {
            $runtime->close();
            throw $error;
        }
        self::$runtime = $runtime;
        self::$label = $label;
        add_filter('woocommerce_product_get_name', [self::class, 'decorate'], 10, 1);
        add_action('elementor/widgets/register', [self::class, 'registerWidget'], 10, 1);
    }

    public static function stop(): void
    {
        self::$runtime?->close();
        self::$runtime = null;
        self::$label = null;
        remove_filter('woocommerce_product_get_name', [self::class, 'decorate'], 10);
        remove_action('elementor/widgets/register', [self::class, 'registerWidget'], 10);
    }

    public static function registerWidget(Widgets_Manager $widgets): void
    {
        require_once __DIR__ . '/LabelWidget.php';
        $widgets->register(new LabelWidget());
    }

    public static function decorate(string $label): string
    {
        return self::$runtime->invokeMethod(self::$label, 'decorate', [$label, 'Inventory']);
    }
}

register_activation_hook(__FILE__, [FixturePlugin::class, 'activate']);
register_deactivation_hook(__FILE__, [FixturePlugin::class, 'stop']);
add_action('plugins_loaded', [FixturePlugin::class, 'start']);
add_action('shutdown', [FixturePlugin::class, 'stop']);
