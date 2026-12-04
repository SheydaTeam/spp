<?php

namespace Spp\Fixture\WeakNative;

function dispatch(string $value): void
{
    \do_action('spp_poc_labels_refreshed', $value);
}
