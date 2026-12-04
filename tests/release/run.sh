#!/usr/bin/env bash
set -euo pipefail
if [[ $# -lt 1 || $# -gt 2 ]]; then
    echo 'Usage: run.sh <fixtures-directory> [WordPress tree with WooCommerce and Elementor]' >&2
    exit 2
fi
fixture=$(realpath "$1")
wp_root=
if [[ $# -eq 2 ]]; then wp_root=$(realpath "$2"); fi
cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.."
spp_php=${SPP_TEST_PHP:-php}
autoload="$fixture/isolation/runtime/packages/runtime/autoload.php"
(cd "$fixture" && sha256sum --quiet -c SHA256SUMS)
while IFS= read -r file; do
    if [[ "$file" == *.php ]]; then "$spp_php" -n -l "$fixture/isolation/runtime/$file" >/dev/null; fi
done < packages/runtime/distribution-files.txt
"$spp_php" -n -l "$fixture/isolation/releases/reference/spp-labels.php" >/dev/null
disabled=$("$spp_php" -n -r 'echo implode(",", array_merge(get_extension_funcs("sodium") ?: [], get_extension_funcs("openssl") ?: []));')
plain=("$spp_php" -n -d "disable_functions=$disabled" -d ffi.enable=0 -d memory_limit=128M)
"${plain[@]}" tests/compatibility/native.php
"${plain[@]}" tests/bytecode/format.php "$fixture"/bytecode/*
"${plain[@]}" tests/fuzz/contracts.php binary "$fixture/bytecode/semantic"
"${plain[@]}" tests/package/reader.php --no-native
"${plain[@]}" tests/runtime/execute.php "$fixture/vm" --no-native
"${plain[@]}" tests/release/missing-provider.php "$fixture/isolation/missing-provider"

args=("$fixture/isolation/releases")
if [[ -n "$wp_root" ]]; then args+=("$wp_root"); fi
SPP_BUILD_TEST_NO_NATIVE=1 SPP_TEST_RUNTIME_AUTOLOAD="$autoload" "${plain[@]}" tests/build/read-release.php "${args[@]}"
if [[ -n "$wp_root" ]]; then
    "${plain[@]}" tests/integration-wordpress/reference-poc.php "$wp_root"
    "${plain[@]}" tests/integration-wordpress/signed-poc.php "$wp_root" "$fixture/vm"
    release="$fixture/isolation/releases/reference"
    diagnostic=$("${plain[@]}" -d log_errors=1 -d error_log= tests/release/bootstrap-failure.php \
        "$fixture/isolation/missing-provider" "$release" "$wp_root" 2>&1)
    if [[ "$diagnostic" != "SPP reference labels: SPP_CRYPTO_UNAVAILABLE" ]]; then
        echo 'Expected the reference bootstrap to report only the stable verification error.' >&2
        exit 1
    fi
    printf 'PASS: reference bootstrap reports a verified diagnostic without registering hooks\n'
    digest=$(sha256sum "$release/spp/labels.spb" | cut -d' ' -f1)
    SPP_TEST_RELEASE="$release" SPP_TEST_RELEASE_SHA256="$digest" SPP_TEST_RUNTIME_AUTOLOAD="$autoload" \
        bash tests/integration-wordpress/run-site.sh "$wp_root" "$fixture/vm"
else
    printf 'WordPress qualification requires an explicit dependency tree.\n'
fi
