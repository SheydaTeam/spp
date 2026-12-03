<?php
declare(strict_types=1);

use Sheyda\Spp\Fixture\LabelFilter;

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php reference-poc.php /path/to/wordpress\n");
    exit(2);
}

$root = realpath($argv[1]);
if ($root === false || !is_file($root . '/wp-includes/plugin.php') || !is_file($root . '/wp-includes/version.php')) {
    fwrite(STDERR, "Provide a WordPress core directory.\n");
    exit(2);
}

require $root . '/wp-includes/version.php';
require $root . '/wp-includes/plugin.php';
require dirname(__DIR__, 2) . '/packages/test-fixtures/wordpress/LabelFilter.php';

function expectSame($expected, $actual, string $scenario): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($scenario . ': expected ' . var_export($expected, true)
            . ', got ' . var_export($actual, true));
    }
}

$observed = [];
$observer = static function (string $prefix) use (&$observed): void {
    $observed[] = [$prefix, apply_filters('spp_poc_label', 'reentered', '!')];
};
add_action('spp_poc_observed', $observer, 10, 1);

$early = static function (mixed $label): mixed {
    return is_string($label) ? strtoupper($label) : $label;
};
add_filter('spp_poc_label', $early, 9, 1);

$first = new LabelFilter('inventory-');
$second = new LabelFilter('warehouse-');
$first->register();
$first->register();
$second->register();

expectSame(false, remove_filter('spp_poc_label', $early, 11), 'Wrong priority');
expectSame('warehouse-inventory-STOCK!!', apply_filters('spp_poc_label', 'stock', '!', 'ignored'), 'Filter ordering and arity');
expectSame('warehouse-inventory-4277', apply_filters('spp_poc_label', 42, 7), 'Native weak string binding');

do_action('spp_poc_refresh', 'ignored by the zero-argument callbacks');
expectSame([
    ['inventory-', 'warehouse-inventory-REENTERED!!'],
    ['warehouse-', 'warehouse-inventory-REENTERED!!'],
], $observed, 'Distinct closure identities and reentrant filters');

$first->unregister();
expectSame('warehouse-STOCK!', apply_filters('spp_poc_label', 'stock', '!'), 'Remove one method identity');
do_action('spp_poc_refresh');
expectSame(['warehouse-', 'warehouse-REENTERED!'], $observed[2] ?? null, 'Remaining closure receives zero arguments');
expectSame(3, count($observed), 'Remove one closure identity');

$second->unregister();
expectSame(true, remove_filter('spp_poc_label', $early, 9), 'Remove the priority control');
expectSame('stock', apply_filters('spp_poc_label', 'stock', '!'), 'Both protected filters removed');
do_action('spp_poc_refresh');
expectSame(3, count($observed), 'Both protected actions removed');
expectSame(true, remove_action('spp_poc_observed', $observer, 10), 'Remove the native observer');

try {
    new LabelFilter('');
    throw new RuntimeException('Empty prefix should throw');
} catch (InvalidArgumentException $exception) {
    expectSame('The label prefix must be non-empty.', $exception->getMessage(), 'Declared constructor error');
}

printf("PASS: native WordPress %s hook fixture on PHP %s\n", $wp_version, PHP_VERSION);
