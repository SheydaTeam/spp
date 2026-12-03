<?php
declare(strict_types=1);

use Sheyda\Spp\Fixture\LabelFilter;

if ($argc !== 2) {
    fwrite(STDERR, "Usage: php reference-poc.php /path/to/wordpress\n");
    exit(2);
}

$root = realpath($argv[1]);
$coreFiles = ['version.php', 'plugin.php', 'pomo/translations.php', 'l10n.php'];
if ($root === false) {
    fwrite(STDERR, "Provide an existing WordPress core directory.\n");
    exit(2);
}

foreach ($coreFiles as $file) {
    if (!is_file($root . '/wp-includes/' . $file)) {
        fwrite(STDERR, "The WordPress directory is missing wp-includes/$file.\n");
        exit(2);
    }
}

foreach ($coreFiles as $file) {
    require $root . '/wp-includes/' . $file;
}
require dirname(__DIR__, 2) . '/packages/test-fixtures/wordpress/LabelFilter.php';

function expectSame($expected, $actual, string $scenario): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($scenario . ': expected ' . var_export($expected, true)
            . ', got ' . var_export($actual, true));
    }
}

$catalog = new Translations();
$catalog->add_entry(['singular' => 'Inventory', 'translations' => ['Stock']]);
$catalog->add_entry(['singular' => 'Orders', 'translations' => ['Order history']]);
$l10n['spp-poc'] = $catalog;
$l10n['other-plugin'] = new NOOP_Translations();

$observed = [];
$observer = static function (string $prefix) use (&$observed): void {
    $observed[] = [$prefix, translate('Inventory', 'spp-poc')];
};
add_action('spp_poc_labels_refreshed', $observer, 10, 1);

$early = static function (mixed $translated, string $original): mixed {
    return $original === 'Inventory' && is_string($translated) ? strtoupper($translated) : $translated;
};
add_filter('gettext_spp-poc', $early, 9, 2);

$first = new LabelFilter('Retail: ');
$second = new LabelFilter('Warehouse: ');
$first->register();
$first->register();
$second->register();

expectSame(false, remove_filter('gettext_spp-poc', $early, 11), 'Wrong priority');
expectSame('Warehouse: Retail: STOCK', translate('Inventory', 'spp-poc'), 'Decorate the translated label in hook order');
expectSame('Order history', translate('Orders', 'spp-poc'), 'Unrelated labels retain their translation');
expectSame('Inventory', translate('Inventory', 'other-plugin'), 'Unrelated text domain');
expectSame('Warehouse: Retail: 42', apply_filters('gettext_spp-poc', 42, 'Inventory', 'spp-poc'), 'Native weak string binding');

do_action('spp_poc_refresh_labels', 'ignored by the zero-argument callbacks');
expectSame([
    ['Retail: ', 'Warehouse: Retail: STOCK'],
    ['Warehouse: ', 'Warehouse: Retail: STOCK'],
], $observed, 'Distinct closure identities and reentrant filters');

$first->unregister();
expectSame('Warehouse: STOCK', translate('Inventory', 'spp-poc'), 'Remove one method identity');
do_action('spp_poc_refresh_labels');
expectSame(['Warehouse: ', 'Warehouse: STOCK'], $observed[2] ?? null, 'Remaining closure receives zero arguments');
expectSame(3, count($observed), 'Remove one closure identity');

$second->unregister();
expectSame(true, remove_filter('gettext_spp-poc', $early, 9), 'Remove the priority control');
expectSame('Stock', translate('Inventory', 'spp-poc'), 'Both protected filters removed');
do_action('spp_poc_refresh_labels');
expectSame(3, count($observed), 'Both protected actions removed');
expectSame(true, remove_action('spp_poc_labels_refreshed', $observer, 10), 'Remove the native observer');

try {
    new LabelFilter('');
    throw new RuntimeException('Empty prefix should throw');
} catch (InvalidArgumentException $exception) {
    expectSame('The label prefix must be non-empty.', $exception->getMessage(), 'Declared constructor error');
}

printf("PASS: native WordPress %s translation and hook fixture on PHP %s\n", $wp_version, PHP_VERSION);
