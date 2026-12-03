<?php
declare(strict_types=1);

if ($argc !== 4) {
    exit(2);
}
define('ABSPATH', rtrim($argv[3], '/') . '/');
define('SPP_LABELS_AUTOLOAD', $argv[1] . '/packages/runtime/autoload.php');
define('SPP_LABELS_PUBLIC_KEYS', [
    'test-rfc8032' => hex2bin('d75a980182b10ab7d54bfed3c964073a0ee172f3daa62325af021a68f707511a'),
]);
define('SPP_LABELS_SHA256', hash_file('sha256', $argv[2] . '/spp/labels.spb'));
require ABSPATH . 'wp-includes/plugin.php';
require $argv[2] . '/spp-labels.php';
do_action('plugins_loaded');
if (has_filter('gettext_spp-poc') || has_action('spp_poc_refresh_labels')) {
    throw new RuntimeException('Bootstrap registered a protected hook after verification failed.');
}
