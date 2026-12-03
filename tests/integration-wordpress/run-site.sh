#!/usr/bin/env bash
set -euo pipefail

if [[ $# -ne 2 ]]; then
    echo 'Usage: [SPP_TEST_PHP=php] run-site.sh <WordPress source directory> <signed fixture directory>' >&2
    exit 2
fi

core=$(realpath "$1")
packages=$(realpath "$2")
suite=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
repo=$(cd -- "$suite/../.." && pwd)
php_bin=${SPP_TEST_PHP:-php}
for file in wp-load.php wp-settings.php wp-content/plugins/woocommerce/woocommerce.php wp-content/plugins/elementor/elementor.php; do
    test -f "$core/$file"
done
test -f "$packages/poc.spb"
"$php_bin" -r 'foreach (["mysqli","dom","mbstring","curl"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "Missing PHP extension: $e\n"); exit(2); } }'

umask 077
stage=$(mktemp -d /tmp/spp-site.XXXXXXXX)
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
theme=$site/wp-content/themes/spp-fixture
mkdir -p "$plugins/spp-fixture" "$theme" "$stage/data"
touch "$site/.spp-test-site"
cp -RL -- "$core/wp-includes" "$core/wp-admin" "$site/"
for file in wp-load.php wp-settings.php wp-blog-header.php index.php; do
    cp -- "$core/$file" "$site/"
done
cp -RL -- "$core/wp-content/plugins/woocommerce" "$core/wp-content/plugins/elementor" "$plugins/"
cp -- "$suite/fixture/"*.php "$plugins/spp-fixture/"
if [[ -n ${SPP_TEST_RELEASE:-} ]]; then
    test -f "$SPP_TEST_RELEASE/spp-labels.php"
    test -f "$SPP_TEST_RELEASE/spp/labels.spb"
    test -n "${SPP_TEST_RELEASE_SHA256:-}"
    cp -R -- "$SPP_TEST_RELEASE" "$plugins/spp-labels"
fi
printf '/* Theme Name: SPP Test Theme */\n' > "$theme/style.css"
printf '<?php\n' > "$theme/index.php"
cat > "$site/wp-config.php" <<'PHP'
<?php
define('DB_NAME', 'spp_site');
define('DB_USER', 'root');
define('DB_PASSWORD', '');
define('DB_HOST', 'localhost:' . getenv('SPP_TEST_SOCKET'));
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
define('WP_HOME', 'http://spp.test');
define('WP_SITEURL', WP_HOME);
define('WP_DEFAULT_THEME', 'spp-fixture');
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('DISABLE_WP_CRON', true);
define('AUTOMATIC_UPDATER_DISABLED', true);
define('WP_ENVIRONMENT_TYPE', 'local');
define('SPP_TEST_REPO', getenv('SPP_TEST_REPO'));
define('SPP_TEST_PACKAGES', getenv('SPP_TEST_PACKAGES'));
if (getenv('SPP_TEST_RELEASE_SHA256')) {
    define('SPP_LABELS_AUTOLOAD', getenv('SPP_TEST_RUNTIME_AUTOLOAD') ?: SPP_TEST_REPO . '/packages/runtime/autoload.php');
    define('SPP_LABELS_PUBLIC_KEYS', [
        'test-rfc8032' => hex2bin('d75a980182b10ab7d54bfed3c964073a0ee172f3daa62325af021a68f707511a'),
    ]);
    define('SPP_LABELS_SHA256', getenv('SPP_TEST_RELEASE_SHA256'));
}
$table_prefix = 'spp_';
require ABSPATH . 'wp-settings.php';
PHP

export SPP_TEST_SOCKET="$stage/db.sock" SPP_TEST_REPO="$repo" SPP_TEST_PACKAGES="$packages"
mariadb-install-db --no-defaults --datadir="$stage/data" --auth-root-authentication-method=normal --skip-test-db \
    > "$stage/install.log" 2>&1 || { cat "$stage/install.log" >&2; exit 1; }
mariadbd --no-defaults --user="$(id -un)" --datadir="$stage/data" --socket="$SPP_TEST_SOCKET" \
    --pid-file="$stage/db.pid" --skip-networking --skip-log-bin --innodb-buffer-pool-size=32M \
    > "$stage/db.log" 2>&1 &
server_pid=$!
ready=false
for (( attempt=0; attempt<100; ++attempt )); do
    if mariadb --no-defaults --protocol=socket --socket="$SPP_TEST_SOCKET" -u root -e 'SELECT 1' >/dev/null 2>&1; then
        ready=true
        break
    fi
    kill -0 "$server_pid" 2>/dev/null || break
    sleep 0.1
done
if [[ $ready != true ]]; then
    cat "$stage/db.log" >&2
    exit 1
fi
mariadb --no-defaults --protocol=socket --socket="$SPP_TEST_SOCKET" -u root -e 'CREATE DATABASE spp_site CHARACTER SET utf8mb4'

for step in install activate shutdown exercise inactive; do
    "$php_bin" -d memory_limit=512M "$suite/site.php" "$step" "$site"
done
if [[ -n ${SPP_TEST_RELEASE:-} ]]; then
    for step in activate exercise inactive; do
        "$php_bin" -d memory_limit=512M "$repo/tests/build/wordpress-site.php" "$step" "$site"
        if [[ "$step" == activate && -n ${SPP_TEST_WEB_PHP:-} ]]; then
            response=$(SPP_TEST_SITE="$site" REQUEST_METHOD=GET REQUEST_URI=/ HTTP_HOST=spp.test \
                REDIRECT_STATUS=200 SCRIPT_FILENAME="$repo/tests/release/wordpress-web.php" \
                "$SPP_TEST_WEB_PHP" -q -d memory_limit=512M)
            body=${response#*$'\r\n\r\n'}
            if [[ "$body" != "PASS: installed reference WordPress CGI request" ]]; then
                echo 'The installed reference CGI request failed.' >&2
                exit 1
            fi
            printf '%s\n' "$body"
        fi
    done
fi
