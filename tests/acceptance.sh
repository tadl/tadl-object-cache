#!/usr/bin/env bash
set -euo pipefail

if [[ $# -lt 2 || $# -gt 3 ]]; then
  printf '%s\n' 'Usage: tests/acceptance.sh WORDPRESS_ZIP SQLITE_PLUGIN_ZIP [SITE_VERSIONS_CHECKOUT]' >&2
  exit 2
fi

plugin_dir=$(cd "$(dirname "$0")/.." && pwd)
php_bin=${TADL_TEST_PHP:-php}
php_exec=("$php_bin")
if [[ -n ${TADL_TEST_REDIS_EXTENSION:-} ]]; then
  php_exec+=(-d "extension=$TADL_TEST_REDIS_EXTENSION")
fi
"${php_exec[@]}" -r 'exit(extension_loaded("redis") && extension_loaded("pdo_sqlite") ? 0 : 1);'
site_versions=${3:-"$plugin_dir/../tadl-site-versions"}
wordpress_zip=$1
sqlite_zip=$2
test_dir=$(mktemp -d)
redis_pid=
worker_pid=
cleanup() {
  if [[ -n $worker_pid ]]; then kill "$worker_pid" 2>/dev/null || true; fi
  if [[ -n $redis_pid ]]; then
    kill -CONT "$redis_pid" 2>/dev/null || true
    kill "$redis_pid" 2>/dev/null || true
    wait "$redis_pid" 2>/dev/null || true
  fi
  rm -rf -- "$test_dir"
}
trap cleanup EXIT

prepare_wordpress() {
  local fixture_dir=$1
  local root="$fixture_dir/wordpress"
  mkdir -p "$fixture_dir/database"
  unzip -q "$wordpress_zip" -d "$fixture_dir"
  unzip -q "$sqlite_zip" -d "$root/wp-content/plugins"
  cp "$root/wp-content/plugins/sqlite-database-integration/db.copy" "$root/wp-content/db.php"
  mkdir -p "$root/wp-content/plugins/tadl-object-cache"
  cp -R "$plugin_dir/includes" "$plugin_dir/tadl-object-cache.php" "$root/wp-content/plugins/tadl-object-cache/"
  cp -R "$site_versions" "$root/wp-content/plugins/tadl-site-versions"
}

write_config() {
  local root=$1
  {
    cat <<'PHP'
<?php
define( 'DB_PATH', dirname( __DIR__ ) . '/database/wordpress.sqlite' );
define( 'DB_NAME', 'wordpress-test' );
define( 'DB_USER', 'fixture' );
define( 'DB_PASSWORD', 'fixture' );
define( 'DB_HOST', 'localhost' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HOME', 'http://wordpress.example.test' );
define( 'WP_SITEURL', 'http://wordpress.example.test' );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
$table_prefix = 'wp_';
PHP
    cat
    printf '%s\n' "require_once ABSPATH . 'wp-settings.php';"
  } > "$root/wp-config.php"
}

write_authenticated_config() {
  write_config "$1" <<'PHP'
define( 'TADL_OBJECT_CACHE_ENABLED', '1' !== getenv( 'TADL_TEST_BYPASS' ) );
define( 'TADL_OBJECT_CACHE_PREFIX', 'test-site' );
define( 'TADL_OBJECT_CACHE_DATABASE', 1 );
define( 'TADL_OBJECT_CACHE_PORT', (int) getenv( 'TADL_TEST_REDIS_PORT' ) );
define( 'TADL_OBJECT_CACHE_USERNAME', 'fixture' );
define( 'TADL_OBJECT_CACHE_PASSWORD', 'fixture-redis-password' );
define( 'TADL_OBJECT_CACHE_STATE_DIR', dirname( __DIR__ ) . '/state' );
PHP
}

# Prefer Redis's default TCP port so the no-config path can use it as-is.
# Only use the server after it answers on our private Unix socket.
redis_port=$("${php_exec[@]}" -r '
  $socket = @stream_socket_server("tcp://127.0.0.1:6379") ?: stream_socket_server("tcp://127.0.0.1:0");
  echo substr(strrchr(stream_socket_get_name($socket, false), ":"), 1);
')
export TADL_TEST_REDIS_PORT="$redis_port"
cat > "$test_dir/redis.acl" <<'ACL'
user default on nopass ~* +@all
user fixture on >fixture-redis-password ~tadl:test-site:* -@all +ping +select +get +mget +set +del +exists +watch +unwatch +multi +exec
user other on >fixture-other-password ~tadl:other-site:* -@all +ping +select +get +mget +set +del +exists +watch +unwatch +multi +exec
ACL
redis_socket="$test_dir/r"
redis-server --bind 127.0.0.1 --port "$redis_port" --unixsocket "$redis_socket" --unixsocketperm 700 \
  --save '' --appendonly no --maxmemory 32mb --maxmemory-policy allkeys-lru \
  --aclfile "$test_dir/redis.acl" --dir "$test_dir" >"$test_dir/redis.log" 2>&1 &
redis_pid=$!
redis_admin() {
  redis-cli -s "$redis_socket" "$@"
}
for (( attempt=0; attempt<100; attempt++ )); do
  if [[ $(redis_admin ping 2>/dev/null) == PONG ]]; then break; fi
  sleep 0.02
done
if [[ $(redis_admin ping 2>/dev/null) != PONG ]]; then cat "$test_dir/redis.log" >&2; exit 1; fi

worker_at() {
  "${php_exec[@]}" "$plugin_dir/tests/fixture.php" "$@"
}
worker() {
  worker_at "$wp_root" "$@"
}
wait_for_worker() {
  local marker=$1
  for (( attempt=0; attempt<500; attempt++ )); do
    if [[ -f "$marker.ready" ]]; then return; fi
    if ! kill -0 "$worker_pid" 2>/dev/null; then wait "$worker_pid"; return 1; fi
    sleep 0.02
  done
  printf '%s\n' 'Timed out waiting for fixture readiness.' >&2
  return 1
}
release_worker() {
  touch "$1.release"
  wait "$worker_pid"
  worker_pid=
}

prepare_wordpress "$test_dir"
wp_root="$test_dir/wordpress"
write_authenticated_config "$wp_root"
TADL_TEST_BYPASS=1 worker install
drop_in="$wp_root/wp-content/object-cache.php"
printf '%s\n' '<?php /* Unrelated synthetic drop-in. */' > "$drop_in"
worker conflict
[[ $(cat "$drop_in") == '<?php /* Unrelated synthetic drop-in. */' ]]
rm -- "$drop_in"
worker enable "$test_dir/first-enable" &
worker_pid=$!
wait_for_worker "$test_dir/first-enable"
worker inactive
release_worker "$test_dir/first-enable"
worker seed "$test_dir/post-id"
legacy_keys=$(redis_admin -n 1 --scan --pattern 'tadl:test-site:*')
while IFS= read -r key; do
  [[ $key =~ ^tadl:test-site:[a-f0-9]{16}:[a-f0-9]{32}: ]]
done <<< "$legacy_keys"
sleep 1.05
worker api
worker stats-seed
worker stats-read
worker stats-screen
[[ $(REDISCLI_AUTH=fixture-redis-password redis_admin --user fixture -n 1 SCAN 0) == NOPERM* ]]
stats_file="$test_dir/state/.tadl-object-cache-stats.php"
stats_snapshot=$(< "$stats_file")
[[ $stats_snapshot != *fixture-stats-private-key* && $stats_snapshot != *fixture-stats-private-value* ]]
[[ $stats_snapshot != *fixture-stats-runtime* && $stats_snapshot != *'fixture stats private group'* ]]
mv -- "$stats_file" "$test_dir/stats-backup"
mkdir -- "$stats_file"
worker stats-unavailable-set
worker stats-unavailable-read
rmdir -- "$stats_file"
mv -- "$test_dir/stats-backup" "$stats_file"

[[ $(redis_admin -n 1 SET tadl:other-site:sentinel one) == OK ]]
[[ $(REDISCLI_AUTH=fixture-other-password redis_admin --user other -n 1 GET tadl:other-site:sentinel) == one ]]
[[ $(REDISCLI_AUTH=fixture-redis-password redis_admin --user fixture -n 1 GET tadl:other-site:sentinel) == NOPERM* ]]
[[ $(REDISCLI_AUTH=fixture-redis-password redis_admin --user fixture -n 1 SET tadl:other-site:sentinel blocked) == NOPERM* ]]
[[ $(REDISCLI_AUTH=fixture-other-password redis_admin --user other -n 1 GET tadl:test-site:sentinel) == NOPERM* ]]
[[ $(REDISCLI_AUTH=fixture-other-password redis_admin --user other -n 1 SET tadl:test-site:sentinel blocked) == NOPERM* ]]
[[ $(redis_admin -n 2 SET tadl:test-site:sentinel two) == OK ]]
worker group-writer "$test_dir/group" &
worker_pid=$!
wait_for_worker "$test_dir/group"
worker group-flush
release_worker "$test_dir/group"
worker group-check
worker flush
[[ $(redis_admin -n 1 GET tadl:other-site:sentinel) == one ]]
[[ $(redis_admin -n 2 GET tadl:test-site:sentinel) == two ]]

worker outage-writer "$test_dir/outage" "$test_dir/post-id" &
worker_pid=$!
wait_for_worker "$test_dir/outage"
# Pause the test server without clearing its data. Redis restarts that discard
# the old cache would hide bugs in the plugin's outage invalidation.
kill -STOP "$redis_pid"
release_worker "$test_dir/outage"
kill -CONT "$redis_pid"
[[ $(redis_admin -n 1 GET tadl:other-site:sentinel) == one ]]
worker inactive
worker fresh "$test_dir/post-id"

worker lease "$test_dir/lease" &
worker_pid=$!
wait_for_worker "$test_dir/lease"
worker resume
worker inactive
release_worker "$test_dir/lease"
worker active
worker fresh "$test_dir/post-id"

TADL_TEST_BYPASS=1 worker inactive
worker inactive
worker resume
worker active

if [[ $redis_port == 6379 ]]; then
  worker legacy-state "$test_dir/state/.tadl-object-cache-state.php"
  worker active
  write_config "$wp_root" <<'PHP'
define( 'TADL_OBJECT_CACHE_STATE_DIR', dirname( __DIR__ ) . '/state' );
PHP
  worker inactive
  write_authenticated_config "$wp_root"
  worker resume
  worker active
fi

worker disable
worker inactive
[[ ! -e $drop_in ]]
printf '%s\n' 'Object cache API, isolation, invalidation, outage fallback, recovery, and stats passed.'

prepare_wordpress "$test_dir/auto"
auto_root="$test_dir/auto/wordpress"
write_authenticated_config "$auto_root"
auto_drop_in="$auto_root/wp-content/object-cache.php"
printf '%s\n' '<?php /* Unrelated synthetic drop-in. */' > "$auto_drop_in"
worker_at "$auto_root" install
worker_at "$auto_root" inactive
[[ $(cat "$auto_drop_in") == '<?php /* Unrelated synthetic drop-in. */' ]]
worker_at "$auto_root" deactivate
rm -- "$auto_drop_in"
worker_at "$auto_root" activate
worker_at "$auto_root" active
worker_at "$auto_root" deactivate
[[ ! -e $auto_drop_in ]]
worker_at "$auto_root" activate
worker_at "$auto_root" inactive
[[ ! -e $auto_drop_in ]]
printf '%s\n' 'Explicit configuration enabled a fresh activation and preserved existing drop-in and bypass state.'

if [[ $redis_port != 6379 ]]; then
  printf '%s\n' 'No-config checks skipped because loopback Redis port 6379 is occupied.' >&2
  exit 0
fi

for site in local-a local-b; do
  prepare_wordpress "$test_dir/$site"
  local_root="$test_dir/$site/wordpress"
  write_config "$local_root" </dev/null
  worker_at "$local_root" install
  worker_at "$local_root" inactive
  [[ ! -e "$local_root/wp-content/object-cache.php" ]]
  [[ $(worker_at "$local_root" settings-enable enabled) == enabled ]]
  worker_at "$local_root" namespace-write "$site"
done

local_a_root="$test_dir/local-a/wordpress"
local_b_root="$test_dir/local-b/wordpress"
worker_at "$local_a_root" namespace-read local-a
worker_at "$local_b_root" namespace-read local-b
namespaces=$(redis_admin -n 0 --scan --pattern 'tadl:*' | cut -d : -f 1-3 | sort -u)
[[ $(printf '%s\n' "$namespaces" | wc -l) -eq 2 ]]
while IFS= read -r namespace; do
  [[ $namespace =~ ^tadl:local:[a-f0-9]{16}$ ]]
done <<< "$namespaces"
worker_at "$local_a_root" flush
worker_at "$local_a_root" namespace-miss
worker_at "$local_b_root" namespace-read local-b

worker_at "$local_a_root" disable
redis_admin ACL SETUSER default resetpass '>fixture-required-password' >/dev/null
[[ $(worker_at "$local_a_root" settings-enable error) == error ]]
worker_at "$local_a_root" inactive
[[ ! -e "$local_a_root/wp-content/object-cache.php" ]]
printf '%s\n' 'No-config opt-in, separate DB 0 namespaces, and fallback when authentication is required passed.'
