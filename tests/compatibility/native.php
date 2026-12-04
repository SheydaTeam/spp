<?php
declare(strict_types=1);

require __DIR__ . '/semantic-source.php';

if (PHP_INT_SIZE !== 8) {
    fwrite(STDERR, "The PoC compatibility fixture needs a 64-bit PHP build.\n");
    exit(1);
}

foreach ([true, false] as $flag) {
    $expected = [
        $flag ? 'yes' : 'no',
        ["\x00\xff", true],
        true,
        22,
        "prefix:\x00\xff",
        true,
        null,
        false,
        PHP_INT_MIN,
        !$flag,
        true,
        false,
    ];
    if (\Spp\Fixture\PhaseOne\values($flag) !== $expected) {
        fwrite(STDERR, "Native PHP values diverged from the Phase 1 semantic fixture.\n");
        exit(1);
    }
}
printf("PASS: native Phase 1 semantics on PHP %s (%d-bit)\n", PHP_VERSION, PHP_INT_SIZE * 8);
