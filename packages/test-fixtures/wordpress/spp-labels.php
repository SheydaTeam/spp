<?php
/**
 * Plugin Name: Sheyda SPP Labels Reference
 * Description: Uses a signed SPP module for the reference translation feature.
 * Requires PHP: 8.0
 */
declare(strict_types=1);

namespace Sheyda\Spp\ReferencePlugin;

use Spp\Format\ImportPolicy;
use Spp\Format\Spb\Keyring;
use Spp\Runtime\Bridge\WordPressDispatcher;
use Spp\Runtime\ModuleConfig;
use Spp\Runtime\Runtime;
use Spp\Runtime\RuntimeError;
use Throwable;

if (!defined('ABSPATH')) {
    exit;
}

function reportFailure(Throwable $error): void
{
    $code = $error instanceof RuntimeError ? $error->errorCode() : 'SPP_INTERNAL';
    error_log('SPP reference labels: ' . $code);
}

add_action('plugins_loaded', static function (): void {
    if (!defined('SPP_LABELS_AUTOLOAD') || !defined('SPP_LABELS_PUBLIC_KEYS') || !defined('SPP_LABELS_SHA256')) {
        return;
    }
    if (!is_string(SPP_LABELS_AUTOLOAD) || !is_file(SPP_LABELS_AUTOLOAD) || !is_readable(SPP_LABELS_AUTOLOAD)) {
        error_log('SPP reference labels: SPP_RUNTIME_UNAVAILABLE');
        return;
    }
    $runtime = null;
    try {
        require_once SPP_LABELS_AUTOLOAD;
        $class = 'Sheyda\\Spp\\Fixture\\LabelFilter';
        $policy = new ImportPolicy([
            'add_filter' => ['gettext_spp-poc'],
            'remove_filter' => ['gettext_spp-poc'],
            'add_action' => ['spp_poc_refresh_labels'],
            'remove_action' => ['spp_poc_refresh_labels'],
            'do_action' => ['spp_poc_labels_refreshed'],
        ], ['The label prefix must be non-empty.']);
        $config = new ModuleConfig('spp/labels.spb', new Keyring('spp-fixture', SPP_LABELS_PUBLIC_KEYS), [],
            [$class => ['register']], $policy, SPP_LABELS_SHA256);
        $runtime = new Runtime(__DIR__, ['labels' => $config], new WordPressDispatcher($policy));
        $labels = $runtime->construct('labels', $class, ['Shop: ']);
        $runtime->invokeMethod($labels, 'register');
    } catch (Throwable $error) {
        try {
            $runtime?->close();
        } catch (Throwable $cleanup) {
            reportFailure($cleanup);
        }
        reportFailure($error);
        return;
    }
    add_action('shutdown', static function () use ($runtime): void {
        try {
            $runtime->close();
        } catch (Throwable $error) {
            reportFailure($error);
        }
    });
});
