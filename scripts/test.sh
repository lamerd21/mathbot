#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
php_bin="${PHP_BIN:-php}"
while IFS= read -r -d '' src; do
  "$php_bin" -l "$src" >/dev/null
done < <(find app public tests -name '*.php' -print0)
echo 'PHP syntax OK'
"$php_bin" tests/core_test.php
"$php_bin" tests/install_test.php
if [[ ${1:-} == --unit ]]; then exit 0; fi

# Create an isolated instance. No network listener, no access to the host database.
base="${MARIADB_BASE:-/usr}"
dir=$(mktemp -d)
cleanup() {
  if [[ -n ${pid:-} ]]; then
    kill "$pid" 2>/dev/null || true
    wait "$pid" || true
  fi
  rm -rf -- "${dir:?}"
}
trap cleanup EXIT
"$base/bin/mariadb-install-db" --no-defaults --basedir="$base" --datadir="$dir/db" \
  --auth-root-authentication-method=normal >"$dir/install.log" || { cat "$dir/install.log"; exit 1; }
"$base/sbin/mariadbd" --no-defaults --basedir="$base" --datadir="$dir/db" \
  --socket="$dir/db.sock" --pid-file="$dir/db.pid" --skip-networking >"$dir/server.log" 2>&1 &
pid=$!
for i in {1..100}; do
  if "$base/bin/mariadb" --no-defaults --socket="$dir/db.sock" -uroot -e 'SELECT 1' &>/dev/null; then
    "$php_bin" tests/integration_test.php "$dir/db.sock"
    if [[ ${MATHBOT_LOAD:-0} == 1 ]]; then "$php_bin" tests/load_test.php "$dir/db.sock"; fi
    exit 0
  fi
  kill -0 "$pid" 2>/dev/null || break
  sleep .2
done
cat "$dir/server.log"
exit 1
