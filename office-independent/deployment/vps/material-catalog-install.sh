#!/usr/bin/env bash
# Run only a separately hash-verified root-owned copy after reviewed merge.
set -euo pipefail
umask 077
test "$(id -u)" = 0
test "$#" = 3
mode="$1"
sha="$2"
confirmation="$3"
[[ "$sha" =~ ^[a-f0-9]{40}$ ]]
[[ "$mode" = --plan || "$mode" = --apply ]]
test "$confirmation" = CONFIRM-EMPTY-OFFICE-TEST-CATALOG
release="/srv/brebo/office-test/releases/$sha"
test "$(readlink -f /srv/brebo/office-test/current)" = "$release"
test "$(cat "$release/.office-source-sha")" = "$sha"
backup_dir=/var/backups/brebo-office-test
test ! -L "$backup_dir"
test "$(stat -c '%U:%a' "$backup_dir")" = root:700
stage="$(mktemp -d /run/office-catalog-XXXXXXXX)"
trap 'rm -rf -- "$stage"' EXIT
mkdir -p "$stage/schema" "$stage/deployment/hostinger/sql"
cp "$release/deployment/vps/material-catalog-migrate.php" "$stage/migrate.php"
test "$(git hash-object "$stage/migrate.php")" = 1f85000d6d268a5939869dfebb8118de13701ed4
cp "$release/schema/office-canonical-material-catalog.sql" "$stage/schema/"
cp "$release/deployment/hostinger/sql/material-import-review-ledger.sql" "$stage/deployment/hostinger/sql/"
php -l "$stage/migrate.php"
cat > "$stage/run.php" <<'PHP'
<?php
declare(strict_types=1);
require __DIR__.'/migrate.php';
if(posix_geteuid()!==0)throw new RuntimeException('ROOT_REQUIRED');
if(realpath('/srv/brebo/office-test/current')!==$argv[2])throw new RuntimeException('RELEASE_CHANGED');
$db=new PDO('mysql:host=localhost;dbname=brebo_office_test;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
echo materialCatalogMigrate($db,__DIR__,$argv[1]==='--apply'),PHP_EOL;
PHP
php "$stage/run.php" --plan "$release"
if [[ "$mode" = --plan ]]; then exit 0; fi
# Operator must separately establish that no authoritative data is being displaced.
backup="$(mktemp "$backup_dir/pre-material-catalog-XXXXXXXX")"
mariadb-dump --single-transaction --quick --skip-lock-tables brebo_office_test | gzip -9 > "$backup"
gzip -t "$backup"
test -s "$backup"
mv "$backup" "$backup.sql.gz"
sha256sum "$backup.sql.gz"
echo CATALOG_BACKUP=PASS
php "$stage/run.php" --apply "$release"
mariadb brebo_office_test -e "SELECT migration_id,checksum FROM office_development_migrations WHERE migration_id='canonical-material-catalog-20261212-v1';"
echo CATALOG_ACTIVATION=NOT_PERFORMED
