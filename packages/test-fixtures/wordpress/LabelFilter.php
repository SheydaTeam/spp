<?php
declare(strict_types=1);

namespace Sheyda\Spp\Fixture;

final class LabelFilter
{
    private string $prefix;
    private \Closure $onRefresh;

    public function __construct(string $prefix)
    {
        if ($prefix === '') {
            throw new \InvalidArgumentException('The label prefix must be non-empty.');
        }

        $this->prefix = $prefix;
        $this->onRefresh = static function () use ($prefix): void {
            \do_action('spp_poc_observed', $prefix);
        };
    }

    public function register(): void
    {
        \add_filter('spp_poc_label', [$this, 'decorate'], 10, 2);
        \add_action('spp_poc_refresh', $this->onRefresh, 10, 0);
    }

    public function unregister(): void
    {
        \remove_filter('spp_poc_label', [$this, 'decorate'], 10);
        \remove_action('spp_poc_refresh', $this->onRefresh, 10);
    }

    public function decorate(string $label, string $suffix): string
    {
        return $this->prefix . $label . $suffix;
    }
}
