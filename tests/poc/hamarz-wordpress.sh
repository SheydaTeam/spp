#!/usr/bin/env bash
set -euo pipefail

if [[ $# -ne 4 ]]; then
    printf '%s\n' 'Usage: HAMARZ_TEST_PHP=php bash hamarz-wordpress.sh <WordPress tree with WooCommerce and Elementor> <original or packaged HamArz tree> <Sheyda Panel tree> <new evidence directory>' >&2
    exit 2
fi

core=$(realpath -- "$1")
plugin=$(realpath -- "$2")
panel=$(realpath -- "$3")
mkdir -- "$4"
evidence=$(realpath -- "$4")
repo=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
cli=${HAMARZ_TEST_PHP:-php}
targets=(Init.php Utils.php ApplyPrice.php Panel.php)
for file in "$core/wp-load.php" "$core/wp-settings.php" "$core/wp-content/plugins/woocommerce/woocommerce.php" \
    "$core/wp-content/plugins/elementor/elementor.php" "$plugin/HamArz.php" "$panel/Init.php"; do
    if [[ ! -f "$file" ]]; then
        printf 'Required fixture file is unavailable: %s\n' "$file" >&2
        exit 2
    fi
done
"$cli" -r 'exit(extension_loaded("mysqli") ? 0 : 1);'

umask 077
(cd -- "$plugin" && sha256sum -- "${targets[@]}") > "$evidence/input-sha256.txt"
stage=$(mktemp -d /tmp/spp-hamarz-site.XXXXXXXX)
server_pid=
cleanup() {
    if [[ -n "$server_pid" ]]; then
        kill "$server_pid" 2>/dev/null || true
        wait "$server_pid" 2>/dev/null || true
    fi
    rm -rf -- "$stage"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

site=$stage/site
plugins=$site/wp-content/plugins
theme=$site/wp-content/themes/spp-hamarz-fixture
mkdir -p "$plugins/sheyda-hamarz" "$site/wp-content/mu-plugins" "$theme" "$stage/data" "$stage/db-tmp"
touch "$site/.spp-test-site" "$evidence/wp-debug.log"
cp -RL -- "$core/wp-includes" "$core/wp-admin" "$site/"
cp -- "$core/"{index,wp-load,wp-settings,wp-blog-header}.php "$site/"
cp -RL -- "$core/wp-content/plugins/"{woocommerce,elementor} "$plugins/"
rsync --recursive --exclude='/.git/' --exclude='/.github/' --exclude='/.opencode/' \
    --exclude='/.vscode/' --exclude='/panel/' "$plugin/" "$plugins/sheyda-hamarz/"
rsync --recursive "$panel/" "$plugins/sheyda-hamarz/panel/"
(cd -- "$plugins/sheyda-hamarz" && sha256sum --check --strict "$evidence/input-sha256.txt")
printf '/* Theme Name: SPP HamArz Fixture */\n' > "$theme/style.css"
printf '<?php\n' > "$theme/index.php"
cat > "$site/wp-content/mu-plugins/spp-hamarz-offline.php" <<'PHP'
<?php
add_filter('pre_http_request', static fn () => new WP_Error('spp_offline', 'The fixture blocks HTTP requests.'), PHP_INT_MAX);
PHP
cat > "$site/wp-config.php" <<'PHP'
<?php
define('DB_NAME', 'spp_hamarz');
define('DB_USER', 'root');
define('DB_PASSWORD', '');
define('DB_HOST', 'localhost:' . getenv('SPP_HAMARZ_SOCKET'));
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('WP_HOME', 'http://spp.test');
define('WP_SITEURL', WP_HOME);
define('WP_DEFAULT_THEME', 'spp-hamarz-fixture');
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('DISABLE_WP_CRON', true);
define('AUTOMATIC_UPDATER_DISABLED', true);
define('WP_ENVIRONMENT_TYPE', 'local');
define('WP_DEBUG', true);
define('WP_DEBUG_DISPLAY', false);
define('WP_DEBUG_LOG', getenv('SPP_HAMARZ_DEBUG_LOG'));
$table_prefix = 'spp_';
require ABSPATH . 'wp-settings.php';
PHP

export SPP_HAMARZ_SOCKET="$stage/db.sock" SPP_HAMARZ_DEBUG_LOG="$evidence/wp-debug.log"
mariadb-install-db --no-defaults --datadir="$stage/data" --tmpdir="$stage/db-tmp" \
    --auth-root-authentication-method=normal --skip-test-db > "$evidence/db-install.log" 2>&1
mariadbd --no-defaults --user="$(id -un)" --datadir="$stage/data" --tmpdir="$stage/db-tmp" --socket="$SPP_HAMARZ_SOCKET" \
    --pid-file="$stage/db.pid" --skip-networking --skip-log-bin --innodb-buffer-pool-size=32M > "$evidence/db.log" 2>&1 &
server_pid=$!
db=(mariadb --no-defaults --protocol=socket --socket="$SPP_HAMARZ_SOCKET" -u root)
ready=false
for ((attempt=0; attempt<100; ++attempt)); do
    if "${db[@]}" -e 'SELECT 1' >/dev/null 2>&1; then ready=true; break; fi
    kill -0 "$server_pid" 2>/dev/null || break
    sleep .1
done
if [[ "$ready" != true ]]; then cat "$evidence/db.log" >&2; exit 1; fi
"${db[@]}" -e 'CREATE DATABASE spp_hamarz CHARACTER SET utf8mb4'
"${db[@]}" -N -e 'SELECT VERSION()'

php_flags=(-d memory_limit=256M -d allow_url_fopen=0 -d disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect)
"$cli" "${php_flags[@]}" "$repo/tests/integration-wordpress/site.php" install "$site"
for step in activate exercise deactivate inactive; do
    "$cli" "${php_flags[@]}" "$repo/tests/poc/hamarz-wordpress.php" "$step" "$site"
done
(cd -- "$plugin" && sha256sum --check --strict "$evidence/input-sha256.txt")
(cd -- "$plugins/sheyda-hamarz" && sha256sum --check --strict "$evidence/input-sha256.txt")
echo 'PASS: four HamArz inputs byte-identical to the staged files'
