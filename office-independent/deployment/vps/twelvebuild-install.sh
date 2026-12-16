#!/usr/bin/env bash
# Execute only the reviewed, separately installed root-owned copy.
set -euo pipefail
umask 077
deny(){ printf 'TWELVEBUILD_VPS=BLOCKED %s\n' "$1" >&2; exit 2; }
[[ "$(id -u)" = 0 ]] || deny ROOT_REQUIRED
[[ "$(readlink -f -- "$0")" = /usr/local/sbin/office-test-twelvebuild-install ]] || deny REVIEWED_ROOT_COPY_REQUIRED
[[ ! -L /usr/local/sbin/office-test-twelvebuild-install && "$(stat -c '%U:%a' /usr/local/sbin/office-test-twelvebuild-install)" = root:700 ]] || deny PRIVATE_ROOT_COPY_REQUIRED
[[ $# -ge 2 && $# -le 3 ]] || deny USAGE
mode="$1"; sha="$2"; confirm="${3:-}"
[[ "$sha" =~ ^[a-f0-9]{40}$ ]] || deny RELEASE_SHA_REQUIRED
case "$mode" in
  --plan|--verify) [[ -z "$confirm" ]] || deny UNEXPECTED_CONFIRMATION ;;
  --apply) [[ "$confirm" = CONFIRM-OFFICE-TEST-TWELVEBUILD-SCHEMA ]] || deny CONFIRM_SCHEMA_REQUIRED ;;
  --install-units) [[ "$confirm" = CONFIRM-OFFICE-TEST-TWELVEBUILD-UNITS ]] || deny CONFIRM_UNITS_REQUIRED ;;
  *) deny USAGE ;;
esac
release="/srv/brebo/office-test/releases/$sha"
check_release(){
    [[ "$(readlink -f /srv/brebo/office-test/current)" = "$release" && "$(cat "$release/.office-source-sha")" = "$sha" ]] || deny ACTIVE_RELEASE_MISMATCH
}
check_release
exec 9>/run/brebo-office-test-twelvebuild-migration.lock
flock -n 9 || deny MIGRATION_BUSY
stage="$(mktemp -d /run/brebo-twelvebuild-XXXXXXXX)"
backup=''
trap 'rm -rf -- "$stage"; if [[ -n "$backup" ]]; then rm -f -- "$backup"; fi' EXIT
mkdir -m 700 "$stage/schema"
copy_reviewed(){
    local source="$1" destination="$2" expected="$3"
    [[ -f "$source" && ! -L "$source" ]] || deny REVIEWED_SOURCE_MISSING
    cp -- "$source" "$destination"
    chmod 600 "$destination"
    [[ "$(git hash-object "$destination")" = "$expected" ]] || deny REVIEWED_BLOB_MISMATCH
}
copy_reviewed "$release/deployment/vps/OfficeTwelveBuildSyncSchema.php" "$stage/OfficeTwelveBuildSyncSchema.php" ece00540f96777b2da3de7c2c4bc26752cb4e356
copy_reviewed "$release/schema/20261216_twelvebuild_sync.sql" "$stage/schema/20261216_twelvebuild_sync.sql" b45033b718c889674fd5fc76f3c5df98f19a40db
cat > "$stage/run.php" <<'PHP'
<?php
declare(strict_types=1);
require __DIR__.'/OfficeTwelveBuildSyncSchema.php';
if(PHP_SAPI!=='cli'||posix_geteuid()!==0
    ||realpath('/srv/brebo/office-test/current')!==$argv[2]
    ||trim((string)file_get_contents($argv[2].'/.office-source-sha'))!==basename($argv[2]))exit(2);
try{
    $db=new PDO('mysql:host=localhost;dbname=brebo_office_test;charset=utf8mb4','root','',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if((int)$db->query("SELECT GET_LOCK('office_test_twelvebuild_schema',0)")->fetchColumn()!==1)throw new RuntimeException('TWELVEBUILD_SCHEMA_LOCK_BUSY');
    try{
        if($argv[1]==='--apply')OfficeTwelveBuildSyncSchema::install($db,__DIR__);
        $plan=OfficeTwelveBuildSyncSchema::plan($db,__DIR__);
        echo 'TWELVEBUILD_SCHEMA='.$plan['status'].PHP_EOL;
        echo 'TWELVEBUILD_SCHEMA_SHA256='.$plan['checksum'].PHP_EOL;
        if(in_array($argv[1],['--apply','--verify'],true)&&$plan['status']!=='VERIFIED')exit(2);
    }finally{$db->query("SELECT RELEASE_LOCK('office_test_twelvebuild_schema')");}
}catch(Throwable $e){
    $message=$e->getMessage();
    fwrite(STDERR,"TWELVEBUILD_VPS=BLOCKED ".(preg_match('/^TWELVEBUILD_[A-Z_]+$/D',$message)?$message:'SCHEMA_OR_LOCAL_DB_UNAVAILABLE').PHP_EOL);
    exit(2);
}
PHP
check_release
plan="$(php -d display_errors=0 -d log_errors=0 -d zend.exception_ignore_args=1 "$stage/run.php" --plan "$release")"
printf '%s\n' "$plan"
if [[ "$mode" = --plan ]]; then
    echo PLAN_ONLY_NO_WRITES=YES
    exit 0
fi
if [[ "$mode" = --verify ]]; then
    php -d display_errors=0 -d log_errors=0 "$stage/run.php" --verify "$release"
    exit 0
fi
if [[ "$mode" = --apply ]]; then
    if ! grep -Fxq 'TWELVEBUILD_SCHEMA=VERIFIED' <<< "$plan"; then
        backup_dir=/var/backups/brebo-office-test
        [[ -d "$backup_dir" && ! -L "$backup_dir" && "$(stat -c '%U:%a' "$backup_dir")" = root:700 ]] || deny PRIVATE_BACKUP_DIR_REQUIRED
        backup="$(mktemp "$backup_dir/pre-twelvebuild-XXXXXXXX")"
        mariadb-dump --user=root --protocol=socket --single-transaction --quick --skip-lock-tables --no-tablespaces brebo_office_test 2>/dev/null | gzip -9 > "$backup"
        gzip -t "$backup"
        [[ -s "$backup" ]] || deny BACKUP_EMPTY
        mv -- "$backup" "$backup.sql.gz"
        saved="$backup.sql.gz"; backup=''
        sha256sum "$saved"
        echo TWELVEBUILD_BACKUP=PASS
        check_release
        php -d display_errors=0 -d log_errors=0 "$stage/run.php" --apply "$release"
    fi
    php -d display_errors=0 -d log_errors=0 "$stage/run.php" --verify "$release"
    echo TWELVEBUILD_FLAGS_CHANGED=NO
    exit 0
fi
# Explicit unit installation, never a service start, grant or timer enable.
php -d display_errors=0 -d log_errors=0 "$stage/run.php" --verify "$release"
for env in /etc/brebo/office-test-12build.env /etc/brebo/office-test-12build-sync.env; do
    [[ -f "$env" && ! -L "$env" && "$(stat -c '%U:%a' "$env")" = root:600 ]] || deny PRIVATE_JOB_ENV_REQUIRED
done
id brebo-12build >/dev/null 2>&1 || deny DEDICATED_USER_REQUIRED
[[ "$(id -u brebo-12build)" =~ ^[1-9][0-9]*$ && "$(id -g brebo-12build)" =~ ^[1-9][0-9]*$ ]] || deny NONROOT_USER_REQUIRED
copy_reviewed "$release/deployment/vps/brebo-office-test-twelvebuild.service" "$stage/brebo-office-test-twelvebuild.service" 9c175cb92a1cffc869c872906182daf86a62a357
copy_reviewed "$release/deployment/vps/brebo-office-test-twelvebuild.timer" "$stage/brebo-office-test-twelvebuild.timer" 494af47b594293198cd40639706639b1d942a367
for unit in brebo-office-test-twelvebuild.service brebo-office-test-twelvebuild.timer; do
    dest="/etc/systemd/system/$unit"
    if [[ -e "$dest" || -L "$dest" ]]; then
        [[ -f "$dest" && ! -L "$dest" && "$(stat -c '%U:%a' "$dest")" = root:644 && "$(git hash-object "$dest")" = "$(git hash-object "$stage/$unit")" ]] || deny EXISTING_UNIT_REVIEW_REQUIRED
    fi
    [[ ! -e "/etc/systemd/system/$unit.d" && ! -e "/run/systemd/system/$unit.d" ]] || deny EXISTING_DROPIN_REVIEW_REQUIRED
done
check_release
for unit in brebo-office-test-twelvebuild.service brebo-office-test-twelvebuild.timer; do
    dest="/etc/systemd/system/$unit"
    if [[ ! -e "$dest" ]]; then install -o root -g root -m 0644 "$stage/$unit" "$dest"; fi
done
systemctl daemon-reload
echo TWELVEBUILD_UNITS=INSTALLED
echo TWELVEBUILD_TIMER_ACTIVATION=SEPARATE_ACCEPTANCE_REQUIRED
