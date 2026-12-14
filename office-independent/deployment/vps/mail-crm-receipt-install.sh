#!/usr/bin/env bash
# Execute only a separately hash-verified root-owned copy after reviewed merge.
set -euo pipefail
umask 077
test "$(id -u)" = 0
test "$#" = 3
mode="$1"
sha="$2"
test "$3" = CONFIRM-OFFICE-TEST-MAIL-CRM-RECEIPT
[[ "$sha" =~ ^[a-f0-9]{40}$ ]]
case "$mode" in --plan|--apply) ;; *) exit 2 ;; esac
release="/srv/brebo/office-test/releases/$sha"
test "$(readlink -f /srv/brebo/office-test/current)" = "$release"
test "$(cat "$release/.office-source-sha")" = "$sha"
backup_dir=/var/backups/brebo-office-test
test ! -L "$backup_dir"
test "$(stat -c '%U:%a' "$backup_dir")" = root:700
stage="$(mktemp -d /run/office-mail-crm-receipt-XXXXXXXX)"
trap 'rm -rf -- "$stage"' EXIT
cp "$release/deployment/vps/mail-crm-receipt-migrate.php" "$stage/migrate.php"
test "$(git hash-object "$stage/migrate.php")" = 4008963d453c2fcb5801766353e16e324296cfa6
php -l "$stage/migrate.php"
cat > "$stage/run.php" <<'PHP'
<?php
declare(strict_types=1);
require __DIR__.'/migrate.php';
if(posix_geteuid()!==0)throw new RuntimeException('ROOT_REQUIRED');
if(realpath('/srv/brebo/office-test/current')!==$argv[2]
    ||trim((string)file_get_contents($argv[2].'/.office-source-sha'))!==basename($argv[2]))
    throw new RuntimeException('RELEASE_CHANGED');
$db=new PDO('mysql:host=localhost;dbname=brebo_office_test;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
echo mailCrmReceiptMigrate($db,$argv[1]==='--apply'),PHP_EOL;
PHP
plan="$(php "$stage/run.php" --plan "$release")"
echo "$plan"
if [[ "$mode" = --plan || "$plan" = ALREADY_REGISTERED ]]; then exit 0; fi
test "$plan" = PENDING_MAIL_CRM_RECEIPT
backup="$(mktemp "$backup_dir/pre-mail-crm-receipt-XXXXXXXX")"
mariadb-dump --single-transaction --quick --skip-lock-tables brebo_office_test | gzip -9 > "$backup"
gzip -t "$backup"
test -s "$backup"
mv "$backup" "$backup.sql.gz"
sha256sum "$backup.sql.gz"
echo MAIL_CRM_RECEIPT_BACKUP=PASS
php "$stage/run.php" --apply "$release"
php "$stage/run.php" --plan "$release"
echo MAIL_CRM_RECEIPT_ACTIVATION=NOT_PERFORMED
