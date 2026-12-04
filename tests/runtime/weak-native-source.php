<?php

namespace Spp\Fixture\WeakNative;

function dispatch(): void
{
    \do_action('spp_poc_labels_refreshed', 7);
}
