<?php
declare(strict_types=1);

$site = getenv('SPP_TEST_SITE');
if (PHP_SAPI !== 'cgi-fcgi' || $site === false || !is_file($site . '/.spp-test-site')) {
    http_response_code(500);
    exit;
}
require $site . '/wp-load.php';

$prefix = null;
add_action('spp_poc_labels_refreshed', static function (string $value) use (&$prefix): void {
    $prefix = $value;
});
do_action('spp_poc_refresh_labels');
if (translate('Inventory', 'spp-poc') !== 'Shop: Inventory' || $prefix !== 'Shop: ') {
    http_response_code(500);
    exit;
}
echo 'PASS: installed reference WordPress CGI request';
