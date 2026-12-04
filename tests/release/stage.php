<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
if ($argc !== 3 || !@mkdir($argv[2], 0700)) {
    fwrite(STDERR, "Usage: stage.php <fixture release root> <new isolation directory>\n");
    exit(2);
}
$source = $argv[1];
$stage = $argv[2];

/** @return list<string> */
function inventory(string $root): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $entry) {
        if ($entry->isLink() || !$entry->isFile()) {
            throw new RuntimeException('Expected a fixture containing only regular files.');
        }
        $files[] = substr($entry->getPathname(), strlen($root) + 1);
    }
    sort($files, SORT_STRING);
    return $files;
}

function copyFixture(string $source, string $destination): void
{
    $parent = dirname($destination);
    if (!is_dir($parent) && !mkdir($parent, 0700, true)) {
        throw new RuntimeException('Could not create an isolation fixture directory.');
    }
    if (is_link($source) || !is_file($source) || !copy($source, $destination)) {
        throw new RuntimeException('Could not copy an allowed fixture file.');
    }
}

$allow = file($root . '/packages/runtime/distribution-files.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
if (!is_array($allow) || $allow === [] || count(array_unique($allow)) !== count($allow)) {
    throw new RuntimeException('Expected an explicit runtime allowlist.');
}
foreach ($allow as $path) {
    if (!preg_match('~\Apackages/(?:runtime|format)/(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/)*[A-Za-z0-9_][A-Za-z0-9_.-]*\z~D', $path)
        || realpath($root . '/' . $path) !== $root . '/' . $path) {
        throw new RuntimeException('Invalid runtime allowlist entry.');
    }
    copyFixture($root . '/' . $path, $stage . '/runtime/' . $path);
    if (!str_starts_with($path, 'packages/runtime/vendor/')) {
        copyFixture($root . '/' . $path, $stage . '/missing-provider/' . $path);
    }
}
$releases = [
    'reference' => ['assets/labels.css', 'spp-labels.php', 'spp/labels.spb'],
    'single' => ['spp/sample.spb'],
    'linked' => ['spp/sample.spb'],
];
foreach ($releases as $name => $paths) {
    $release = rtrim($source, '/') . '/' . $name;
    sort($paths, SORT_STRING);
    if (inventory($release) !== $paths) {
        throw new RuntimeException('Unexpected product deployment file inventory.');
    }
    foreach ($paths as $path) {
        $file = $release . '/' . $path;
        if ($name === 'reference' && !str_ends_with($path, '.spb')) {
            $expected = $root . '/packages/test-fixtures/wordpress/' . $path;
            if (!hash_equals(hash_file('sha256', $expected), hash_file('sha256', $file))) {
                throw new RuntimeException('A product pass-through file changed.');
            }
        }
        copyFixture($file, $stage . '/releases/' . $name . '/' . $path);
    }
}
$protectedSource = file_get_contents($root . '/packages/test-fixtures/wordpress/LabelFilter.php');
$package = file_get_contents($stage . '/releases/reference/spp/labels.spb');
if (!is_string($protectedSource) || $protectedSource === '' || !is_string($package) || str_contains($package, $protectedSource)) {
    throw new RuntimeException('Reference package contains the protected source file.');
}
printf("PASS: audited %d deployed runtime files and %d allowlisted product files\n", count($allow), count($releases['reference']));
