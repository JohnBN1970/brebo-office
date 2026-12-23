#!/usr/bin/env bash
set -Eeuo pipefail

cd "$(git rev-parse --show-toplevel)"

TMP=$(mktemp -d /tmp/brebo-kozijn-db.XXXXXXXX)
SOCKET="$TMP/mariadb.sock"
DB_PID=""

cleanup() {
    if [ -n "$DB_PID" ]; then
        kill "$DB_PID" 2>/dev/null || true
        wait "$DB_PID" 2>/dev/null || true
    fi

    case "$TMP" in
        /tmp/brebo-kozijn-db.*)
            rm -rf -- "$TMP"
            ;;
    esac
}

trap cleanup EXIT

mkdir "$TMP/data"

mariadb-install-db \
    --no-defaults \
    --datadir="$TMP/data" \
    --auth-root-authentication-method=normal \
    --skip-test-db \
    > "$TMP/install.log" 2>&1

mariadbd \
    --no-defaults \
    --user="$(id -un)" \
    --datadir="$TMP/data" \
    --socket="$SOCKET" \
    --pid-file="$TMP/mariadb.pid" \
    --skip-networking \
    --log-error="$TMP/error.log" \
    > "$TMP/server.log" 2>&1 &

DB_PID=$!

db() {
    mariadb \
        --no-defaults \
        --protocol=SOCKET \
        --socket="$SOCKET" \
        -u root "$@"
}

READY=0

for i in $(seq 1 60); do
    if db -e "SELECT 1" >/dev/null 2>&1; then
        READY=1
        break
    fi

    sleep 1
done

if [ "$READY" != 1 ]; then
    tail -60 "$TMP/error.log" || true
    exit 1
fi

test "$(db -Nse 'SELECT @@skip_networking')" = 1

db -e "
    CREATE DATABASE office_kozijn_ci
        CHARACTER SET utf8mb4
        COLLATE utf8mb4_unicode_ci;

    CREATE USER 'kozijn_fixture'@'localhost'
        IDENTIFIED BY 'disposable-kozijn-fixture';

    GRANT ALL PRIVILEGES
        ON office_kozijn_ci.*
        TO 'kozijn_fixture'@'localhost';
"

export OFFICE_KOZIJN_TEST_DSN="mysql:unix_socket=$SOCKET;dbname=office_kozijn_ci;charset=utf8mb4"
export OFFICE_KOZIJN_TEST_USER=kozijn_fixture
export OFFICE_KOZIJN_TEST_PASSWORD=disposable-kozijn-fixture

php office-independent/tests/OfficeCl204KozijnMariaDbTest.php

echo "KOZIJNOPNAME_ISOLATED_CI=PASS"
