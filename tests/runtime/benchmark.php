<?php
declare(strict_types=1);

use Spp\Runtime\ModuleConfig;
use Spp\Runtime\Runtime;

$root = dirname(__DIR__, 2);
require $root . '/packages/runtime/autoload.php';
require $root . '/tests/package/fixtures.php';
require __DIR__ . '/native-source.php';

$dir = $argv[1] ?? '';
if (!is_file($dir . '/core.spb')) {
    fwrite(STDERR, "Usage: php tests/runtime/benchmark.php <signed-fixtures-directory>\n");
    exit(2);
}
$entry = 'Spp\Fixture\PhaseFour\concat';
$args = ["a\x00", "\xffb"];
$make = static fn (): Runtime => new Runtime($dir, [
    'core' => new ModuleConfig('core.spb', testContext()->keys(), [$entry]),
]);

/** @return array{float, float} Median and p95, in milliseconds. */
function timings(callable $op, int $iterations): array
{
    $samples = [];
    for ($index = 0; $index < $iterations; ++$index) {
        $start = hrtime(true);
        $op();
        $samples[] = (hrtime(true) - $start) / 1e6;
    }
    sort($samples, SORT_NUMERIC);
    return [$samples[intdiv($iterations, 2)], $samples[(int) ceil(0.95 * $iterations) - 1]];
}

$baselineHeap = memory_get_usage();
[$load, $loadP95] = timings(static fn () => $make()->load('core'), 30);
[$cold, $coldP95] = timings(static fn () => $make()->invoke('core', $entry, $args), 30);
$runtime = $make();
$runtime->load('core');
if ($runtime->invoke('core', $entry, $args) !== $entry(...$args)) {
    throw new RuntimeException('Benchmark fixture diverges from native PHP.');
}
$count = 20_000;
$start = hrtime(true);
for ($index = 0; $index < $count; ++$index) {
    $runtime->invoke('core', $entry, $args);
}
$warm = (hrtime(true) - $start) / 1e9;
$instructions = $runtime->lastInstructionCount();
$start = hrtime(true);
for ($index = 0; $index < $count; ++$index) {
    $entry(...$args);
}
$native = (hrtime(true) - $start) / 1e9;
echo json_encode([
    'php' => PHP_VERSION,
    'sapi' => PHP_SAPI,
    'samplesCold' => 30,
    'samplesWarm' => $count,
    'loadMedianMs' => $load,
    'loadP95Ms' => $loadP95,
    'coldCallMedianMs' => $cold,
    'coldCallP95Ms' => $coldP95,
    'warmCallMeanUs' => 1e6 * $warm / $count,
    'nativeCallMeanUs' => 1e6 * $native / $count,
    'warmToNativeRatio' => $warm / $native,
    'instructionsPerCall' => $instructions,
    'instructionsPerSecond' => $count * $instructions / $warm,
    'peakHeapDeltaBytes' => max(0, memory_get_peak_usage() - $baselineHeap),
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
