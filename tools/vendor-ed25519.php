<?php
declare(strict_types=1);

// Reproduce the checked-in verifier from the pinned upstream source archive.
$source = $argv[1] ?? '';
$target = $argv[2] ?? '';
if (!is_dir($source . '/src/Core/Curve25519/Ge') || !is_dir($target)) {
    fwrite(STDERR, "Usage: php tools/vendor-ed25519.php <extracted-upstream> <existing-output-directory>\n");
    exit(2);
}
$files = [
    'SodiumException.php', 'Core/Util.php', 'Core/Curve25519/Fe.php', 'Core/Curve25519/H.php',
    'Core/Curve25519/Ge/Cached.php', 'Core/Curve25519/Ge/P1p1.php', 'Core/Curve25519/Ge/P2.php',
    'Core/Curve25519/Ge/P3.php', 'Core/Curve25519/Ge/Precomp.php', 'Core/Curve25519.php', 'Core/Ed25519.php',
];
foreach ($files as $file) {
    $dir = dirname($target . '/' . $file);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new RuntimeException('Could not create provider directory.');
    }
    $php = file_get_contents($source . '/src/' . $file);
    if ($php === false) {
        throw new RuntimeException('Missing upstream provider file: ' . $file);
    }
    $scoped = preg_replace_callback('/\b(?:ParagonIE_Sodium_(?:Core_\w+|Compat)|SodiumException)\b/',
        static fn (array $match): string => $match[0] === 'ParagonIE_Sodium_Compat'
            ? 'SppSodium1251_VerificationState' : 'SppSodium1251_' . $match[0], $php);
    if (file_put_contents($target . '/' . $file, $scoped) !== strlen($scoped)) {
        throw new RuntimeException('Could not write scoped provider file.');
    }
}
if (!copy($source . '/LICENSE', $target . '/LICENSE')) {
    throw new RuntimeException('Could not copy provider license.');
}
