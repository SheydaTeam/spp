<?php
declare(strict_types=1);

namespace Spp\Tests\WordPress;

final class LabelWidget extends \Elementor\Widget_Base
{
    public function get_name(): string
    {
        return 'spp-phase5-label';
    }

    public function get_title(): string
    {
        return 'SPP Label';
    }

    protected function render(): void
    {
        echo '<span class="spp-phase5-label">', esc_html(FixturePlugin::decorate('Inventory')), '</span>';
    }
}
