<?php
declare(strict_types=1);

namespace Spp\Tests\WordPress;

use Spp\Format\ImportPolicy;
use Spp\Runtime\Bridge\WordPressDispatcher;
use Spp\Runtime\ModuleConfig;
use Spp\Runtime\Runtime;

final class ReferenceRuntime
{
    public const LABEL_CLASS = 'Sheyda\\Spp\\Fixture\\LabelFilter';
    public const FILTER = 'gettext_spp-poc';
    public const REFRESH = 'spp_poc_refresh_labels';
    public const REFRESHED = 'spp_poc_labels_refreshed';
    public const EMPTY_PREFIX = 'The label prefix must be non-empty.';

    public static function policy(): ImportPolicy
    {
        return new ImportPolicy([
            'add_filter' => [self::FILTER],
            'remove_filter' => [self::FILTER],
            'add_action' => [self::REFRESH],
            'remove_action' => [self::REFRESH],
            'do_action' => [self::REFRESHED],
        ], [self::EMPTY_PREFIX]);
    }

    public static function create(
        string $dir,
        string $file = 'poc.spb',
        ?ImportPolicy $policy = null,
        int $registrationLimit = 256
    ): Runtime {
        $policy ??= self::policy();
        $config = new ModuleConfig($file, \testContext()->keys(), [], [
            self::LABEL_CLASS => ['register', 'unregister', 'decorate'],
        ], $policy);
        return new Runtime($dir, ['labels' => $config], new WordPressDispatcher($policy, 256, $registrationLimit));
    }
}
