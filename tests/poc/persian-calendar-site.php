<?php
declare(strict_types=1);

if ($argc !== 3 || !is_file($argv[2] . '/.spp-test-site')) {
    exit(2);
}
$sppPocAction = $argv[1];
$_SERVER['HTTP_HOST'] = 'spp.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
require $argv[2] . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

function expect(bool $test, string $message): void
{
    if (!$test) {
        throw new RuntimeException($message);
    }
}

$file = 'persian-calendar/persian-calendar.php';
$data = get_plugins();
expect(isset($data[$file]) && $data[$file]['Name'] === 'Persian Calendar', 'WordPress discovers the source plugin.');
if ($sppPocAction === 'activate' || $sppPocAction === 'reactivate') {
    update_option('WPLANG', 'fa_IR');
    $result = activate_plugin($file);
    expect(!is_wp_error($result), 'WordPress could not activate the copied plugin.');
    expect(is_plugin_active($file), 'Activation did not persist.');
    $settings = get_option('persca_options');
    expect(is_array($settings) && $settings['enable_jalali'] === true
        && $settings['enable_persian_digits'] === true, 'Activation did not persist the expected settings.');
    printf("PASS: %s Persian Calendar %s on WordPress %s / PHP %s\n", $sppPocAction, $data[$file]['Version'], $wp_version, PHP_VERSION);
} elseif ($sppPocAction === 'deactivate') {
    deactivate_plugins($file);
    expect(!is_plugin_active($file) && is_array(get_option('persca_options')), 'Deactivation should keep settings.');
    echo "PASS: deactivation persisted and left settings intact\n";
} elseif ($sppPocAction === 'cookie') {
    $admin = get_user_by('login', 'sppadmin');
    expect($admin instanceof WP_User && user_can($admin, 'manage_options'), 'The fresh test site needs its synthetic administrator.');
    echo AUTH_COOKIE . '=' . wp_generate_auth_cookie($admin->ID, time() + 300, 'auth');
} else {
    exit(2);
}
