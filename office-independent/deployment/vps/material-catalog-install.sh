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
case "$mode" in
  --plan|--apply)
    test "$confirmation" = CONFIRM-EMPTY-OFFICE-TEST-CATALOG
    target=catalog
    ;;
  --plan-supplier-events|--apply-supplier-events)
    test "$confirmation" = CONFIRM-OFFICE-TEST-MATERIAL-SUPPLIERS
    target=supplier-events
    mode="${mode%-supplier-events}"
    ;;
  --plan-supplier-profiles|--apply-supplier-profiles)
    test "$confirmation" = CONFIRM-OFFICE-TEST-MATERIAL-SUPPLIER-PROFILES
    target=supplier-profiles
    mode="${mode%-supplier-profiles}"
    ;;
  --plan-lot-metadata|--apply-lot-metadata)
    test "$confirmation" = CONFIRM-OFFICE-TEST-STOCK-LOT-METADATA
    target=lot-metadata
    mode="${mode%-lot-metadata}"
    ;;
  --plan-stock-quarantine|--apply-stock-quarantine)
    test "$confirmation" = CONFIRM-OFFICE-TEST-STOCK-QUARANTINE
    target=stock-quarantine
    mode="${mode%-stock-quarantine}"
    ;;
  *) exit 2 ;;
esac
release="/srv/brebo/office-test/releases/$sha"
test "$(readlink -f /srv/brebo/office-test/current)" = "$release"
test "$(cat "$release/.office-source-sha")" = "$sha"
backup_dir=/var/backups/brebo-office-test
test ! -L "$backup_dir"
test "$(stat -c '%U:%a' "$backup_dir")" = root:700
stage="$(mktemp -d /run/office-catalog-XXXXXXXX)"
trap 'rm -rf -- "$stage"' EXIT
mkdir -p "$stage/schema" "$stage/deployment/hostinger/sql"
case "$target" in
  catalog)
    cp "$release/deployment/vps/material-catalog-migrate.php" "$stage/migrate.php"
    test "$(git hash-object "$stage/migrate.php")" = 1f85000d6d268a5939869dfebb8118de13701ed4
    cp "$release/schema/office-canonical-material-catalog.sql" "$stage/schema/"
    cp "$release/deployment/hostinger/sql/material-import-review-ledger.sql" "$stage/deployment/hostinger/sql/"
    migration_id=canonical-material-catalog-20261212-v1
    ;;
  supplier-events)
    cp "$release/deployment/vps/material-supplier-events-migrate.php" "$stage/migrate.php"
    test "$(git hash-object "$stage/migrate.php")" = b8a7908a05c084679d98dec3f23d40d8a54fab51
    cp "$release/schema/office-material-supplier-events.sql" "$stage/schema/"
    test "$(git hash-object "$stage/schema/office-material-supplier-events.sql")" = 7e6ee96727978b5c5c4b9276ba438123cf2855f1
    migration_id=material-supplier-events-20261213-v1
    ;;
  supplier-profiles)
    cp "$release/deployment/vps/material-supplier-profiles-migrate.php" "$stage/migrate.php"
    test "$(git hash-object "$stage/migrate.php")" = 4c6304dcaf9bd3771dc6c9f055e98ce9b37a2848
    cp "$release/schema/office-material-supplier-profiles.sql" "$stage/schema/"
    cp "$release/schema/office-material-supplier-events.sql" "$stage/schema/"
    test "$(git hash-object "$stage/schema/office-material-supplier-profiles.sql")" = f9de5adb364ecb0f82066dd92313c8a2b43f44d0
    test "$(git hash-object "$stage/schema/office-material-supplier-events.sql")" = 7e6ee96727978b5c5c4b9276ba438123cf2855f1
    migration_id=material-supplier-profiles-20261213-v1
    ;;
  lot-metadata)
    cp "$release/deployment/vps/stock-lot-metadata-migrate.php" "$stage/migrate.php"
    test "$(git hash-object "$stage/migrate.php")" = 98b3cc9d42946b9d54360372b9c866b5ed30e8af
    cp "$release/schema/office-stock-lot-metadata.sql" "$stage/schema/"
    cp "$release/schema/office-stock-ledger.sql" "$stage/schema/"
    test "$(git hash-object "$stage/schema/office-stock-lot-metadata.sql")" = e64dc38aecd5ee587b039b616b46e23013a3b4f2
    test "$(git hash-object "$stage/schema/office-stock-ledger.sql")" = f7a7550308f027f0227cc3c430f000c44e8aa946
    migration_id=stock-lot-metadata-20261213-v1
    ;;
  stock-quarantine)
    cp "$release/deployment/vps/stock-quarantine-migrate.php" "$stage/migrate.php"
    test "$(git hash-object "$stage/migrate.php")" = 22b863764b2e373c4cf84b15308b5264d35e6188
    cp "$release/schema/office-stock-quarantine.sql" "$stage/schema/"
    cp "$release/schema/office-stock-ledger.sql" "$stage/schema/"
    test "$(git hash-object "$stage/schema/office-stock-quarantine.sql")" = 0a7f2b8ba7cdb78da2f2f5a5d4dbb3ecd9412888
    test "$(git hash-object "$stage/schema/office-stock-ledger.sql")" = f7a7550308f027f0227cc3c430f000c44e8aa946
    migration_id=stock-quarantine-20261223-v1
    ;;
esac
php -l "$stage/migrate.php"
cat > "$stage/run.php" <<'PHP'
<?php
declare(strict_types=1);
require __DIR__.'/migrate.php';
if(posix_geteuid()!==0)throw new RuntimeException('ROOT_REQUIRED');
if(realpath('/srv/brebo/office-test/current')!==$argv[2])throw new RuntimeException('RELEASE_CHANGED');
$db=new PDO('mysql:host=localhost;dbname=brebo_office_test;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
echo match($argv[3]){
    'catalog'=>materialCatalogMigrate($db,__DIR__,$argv[1]==='--apply'),
    'supplier-events'=>materialSupplierEventsMigrate($db,__DIR__,$argv[1]==='--apply'),
    'supplier-profiles'=>materialSupplierProfilesMigrate($db,__DIR__,$argv[1]==='--apply'),
    'lot-metadata'=>stockLotMetadataMigrate($db,__DIR__,$argv[1]==='--apply'),
    'stock-quarantine'=>stockQuarantineMigrate($db,__DIR__,$argv[1]==='--apply'),
    default=>throw new RuntimeException('UNKNOWN_MIGRATION_TARGET'),
},PHP_EOL;
PHP
php "$stage/run.php" --plan "$release" "$target"
if [[ "$mode" = --plan ]]; then exit 0; fi
# Operator must separately establish that no authoritative data is being displaced.
backup="$(mktemp "$backup_dir/pre-material-$target-XXXXXXXX")"
mariadb-dump --single-transaction --quick --skip-lock-tables brebo_office_test | gzip -9 > "$backup"
gzip -t "$backup"
test -s "$backup"
mv "$backup" "$backup.sql.gz"
sha256sum "$backup.sql.gz"
echo CATALOG_BACKUP=PASS
php "$stage/run.php" --apply "$release" "$target"
mariadb brebo_office_test -e "SELECT migration_id,checksum FROM office_development_migrations WHERE migration_id='$migration_id';"
echo CATALOG_ACTIVATION=NOT_PERFORMED
