#!/usr/bin/env bash
# Execute only the reviewed, separately installed root-owned copy.
set -euo pipefail
umask 077
deny(){ printf 'MARKET_VPS=BLOCKED %s\n' "$1" >&2; exit 2; }
[[ "$(id -u)" = 0 ]] || deny ROOT_REQUIRED
[[ "$(readlink -f -- "$0")" = /usr/local/sbin/office-test-market-monitor-install ]] || deny REVIEWED_ROOT_COPY_REQUIRED
[[ ! -L /usr/local/sbin/office-test-market-monitor-install && "$(stat -c '%U:%a' /usr/local/sbin/office-test-market-monitor-install)" = root:700 ]] || deny PRIVATE_ROOT_COPY_REQUIRED
[[ $# -ge 2 && $# -le 3 ]] || deny USAGE
mode="$1"; sha="$2"; confirm="${3:-}"
[[ "$sha" =~ ^[a-f0-9]{40}$ ]] || deny RELEASE_SHA_REQUIRED
case "$mode" in
  --plan|--verify) [[ -z "$confirm" ]] || deny UNEXPECTED_CONFIRMATION ;;
  --apply) [[ "$confirm" = CONFIRM-OFFICE-TEST-MARKET-SCHEMA ]] || deny CONFIRM_SCHEMA_REQUIRED ;;
  --install-units) [[ "$confirm" = CONFIRM-OFFICE-TEST-MARKET-UNITS ]] || deny CONFIRM_UNITS_REQUIRED ;;
  *) deny USAGE ;;
esac
release="/srv/brebo/office-test/releases/$sha"
check_release(){
    [[ "$(readlink -f /srv/brebo/office-test/current)" = "$release" && "$(cat "$release/.office-source-sha")" = "$sha" ]] || deny ACTIVE_RELEASE_MISMATCH
}
check_release
exec 9>/run/brebo-office-test-market-migration.lock
flock -n 9 || deny MIGRATION_BUSY
stage="$(mktemp -d /run/brebo-market-XXXXXXXX)"
backup=''
trap 'rm -rf -- "$stage"; if [[ -n "$backup" ]]; then rm -f -- "$backup"; fi' EXIT
mkdir -m 700 "$stage/Documents"
copy_reviewed(){
    local source="$1" destination="$2" expected="$3"
    [[ -f "$source" && ! -L "$source" ]] || deny REVIEWED_SOURCE_MISSING
    cp -- "$source" "$destination"
    chmod 600 "$destination"
    [[ "$(git hash-object "$destination")" = "$expected" ]] || deny REVIEWED_BLOB_MISMATCH
}
copy_reviewed "$release/src/Documents/OfficeMarketImpact.php" "$stage/Documents/OfficeMarketImpact.php" 16b96925c888a5647caddb3505039ad0a9242de8
copy_reviewed "$release/src/Documents/OfficeMarketImpactContext.php" "$stage/Documents/OfficeMarketImpactContext.php" 9fca94a9a1cf5a2cbc2586c8fdc1440edccfa647
copy_reviewed "$release/src/Documents/OfficeMarketMonitor.php" "$stage/Documents/OfficeMarketMonitor.php" 9d3bab6528232cbc0ee2faf1d7e69e92c2313423
copy_reviewed "$release/src/Documents/OfficeMarketMonitorSchema.php" "$stage/Documents/OfficeMarketMonitorSchema.php" 74885d11aacc120e75069b4e45dce01a01850a63
copy_reviewed "$release/src/Documents/OfficeMarketReview.php" "$stage/Documents/OfficeMarketReview.php" d02591593256ca0f1ebbb1d9a0c45dc3f8d440d9
copy_reviewed "$release/src/Documents/OfficeMarketSchemaChain.php" "$stage/Documents/OfficeMarketSchemaChain.php" db5e7c149b05313264916a0684824b3ac0656c31
cat > "$stage/run.php" <<'PHP'
<?php
declare(strict_types=1);
require __DIR__.'/Documents/OfficeMarketSchemaChain.php';
if (PHP_SAPI!=='cli'||posix_geteuid()!==0
    ||realpath('/srv/brebo/office-test/current')!==$argv[2]
    ||trim((string)file_get_contents($argv[2].'/.office-source-sha'))!==basename($argv[2]))exit(2);
try{
    $db=new PDO('mysql:host=localhost;dbname=brebo_office_test;charset=utf8mb4','root','',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')throw new RuntimeException('MARKET_DB_IDENTITY');
    $result=\Brebo\Office\Documents\OfficeMarketSchemaChain::run($db,$argv[1]==='--apply');
    foreach($result as $component=>$status)echo 'OFFICE_TEST_MARKET_'.$component.'_SCHEMA='.$status.PHP_EOL;
    $ready=!in_array('PENDING',$result,true);
    echo 'MARKET_CHAIN='.($ready?'VERIFIED':'PENDING').PHP_EOL;
    if(in_array($argv[1],['--apply','--verify'],true)&&!$ready)exit(2);
}catch(Throwable $e){
    $message=$e->getMessage();
    fwrite(STDERR,"MARKET_VPS=BLOCKED ".(preg_match('/^MARKET_[A-Z_]+$/D',$message)?$message:'SCHEMA_OR_LOCAL_DB_UNAVAILABLE').PHP_EOL);
    exit(2);
}
PHP
check_release
plan="$(php "$stage/run.php" --plan "$release")"
printf '%s\n' "$plan"
if [[ "$mode" = --plan ]]; then
    echo PLAN_ONLY_NO_WRITES=YES
    exit 0
fi
if [[ "$mode" = --verify ]]; then
    php "$stage/run.php" --verify "$release"
    exit 0
fi
if [[ "$mode" = --apply ]]; then
    if ! grep -Fxq 'MARKET_CHAIN=VERIFIED' <<< "$plan"; then
        backup_dir=/var/backups/brebo-office-test
        [[ -d "$backup_dir" && ! -L "$backup_dir" && "$(stat -c '%U:%a' "$backup_dir")" = root:700 ]] || deny PRIVATE_BACKUP_DIR_REQUIRED
        backup="$(mktemp "$backup_dir/pre-market-monitor-XXXXXXXX")"
        mariadb-dump --user=root --protocol=socket --single-transaction --quick --skip-lock-tables --no-tablespaces brebo_office_test | gzip -9 > "$backup"
        gzip -t "$backup"
        [[ -s "$backup" ]] || deny BACKUP_EMPTY
        mv -- "$backup" "$backup.sql.gz"
        saved="$backup.sql.gz"; backup=''
        sha256sum "$saved"
        echo MARKET_BACKUP=PASS
        check_release
        php "$stage/run.php" --apply "$release"
    fi
    php "$stage/run.php" --verify "$release"
    echo MARKET_FLAGS_CHANGED=NO
    exit 0
fi
# Explicit unit installation only; no new DB/user grants and no automatic start.
php "$stage/run.php" --verify "$release"
env=/etc/brebo/office-test-market-monitor.env
[[ -f "$env" && ! -L "$env" && "$(stat -c '%U:%a' "$env")" = root:600 ]] || deny PRIVATE_JOB_ENV_REQUIRED
id brebo-deploy >/dev/null || deny DEPLOY_USER_REQUIRED
[[ "$(id -u brebo-deploy)" =~ ^[1-9][0-9]*$ && "$(id -g brebo-deploy)" =~ ^[1-9][0-9]*$ ]] || deny NONROOT_DEPLOY_ID_REQUIRED
getent group "$(id -g brebo-deploy)" >/dev/null || deny DEPLOY_PRIMARY_GROUP_REQUIRED
copy_reviewed "$release/deployment/vps/brebo-office-test-market-monitor.service" "$stage/brebo-office-test-market-monitor.service" f4c2fffe33dbe4004b69755cd668ef49455a009f
copy_reviewed "$release/deployment/vps/brebo-office-test-market-monitor.timer" "$stage/brebo-office-test-market-monitor.timer" f274bf5b5f969cebf1b35fbf9c4f30f2de84ad8b
# Only the exact previously installed #2550 service may be replaced by this repair.
upgrade_service=no
for unit in brebo-office-test-market-monitor.service brebo-office-test-market-monitor.timer; do
    dest="/etc/systemd/system/$unit"
    if [[ -e "$dest" || -L "$dest" ]]; then
        [[ -f "$dest" && ! -L "$dest" && "$(stat -c '%U:%a' "$dest")" = root:644 ]] || deny EXISTING_UNIT_UNSAFE
        if ! cmp -s "$stage/$unit" "$dest"; then
            [[ "$unit" = brebo-office-test-market-monitor.service && "$(git hash-object "$dest")" = 03a6c5edb92838dffd94161b89d71a76fe5b1e4b ]] || deny EXISTING_UNIT_DIFFERS_REVIEW_REQUIRED
            upgrade_service=yes
        fi
    fi
    [[ ! -e "/etc/systemd/system/$unit.d" && ! -e "/run/systemd/system/$unit.d" ]] || deny EXISTING_DROPIN_REVIEW_REQUIRED
done
check_release
if [[ "$upgrade_service" = yes ]]; then
    # No active timer/service is stopped or silently changed. An active/unknown
    # state requires separate operator review before replacing the old unit.
    [[ "$(systemctl is-active brebo-office-test-market-monitor.service || true)" = inactive ]] || deny SERVICE_NOT_INACTIVE
    [[ "$(systemctl is-active brebo-office-test-market-monitor.timer || true)" = inactive ]] || deny TIMER_NOT_INACTIVE
    [[ "$(systemctl is-enabled brebo-office-test-market-monitor.timer || true)" = disabled ]] || deny TIMER_NOT_DISABLED
fi
systemd-analyze verify "$stage/brebo-office-test-market-monitor.service" "$stage/brebo-office-test-market-monitor.timer"
systemd-analyze calendar 'Mon *-*-* 08:00:00 Europe/Amsterdam'
for unit in brebo-office-test-market-monitor.service brebo-office-test-market-monitor.timer; do
    dest="/etc/systemd/system/$unit"
    if [[ ! -e "$dest" ]]; then
        install -o root -g root -m 644 "$stage/$unit" "$dest"
    fi
done
if [[ "$upgrade_service" = yes ]]; then
    dest=/etc/systemd/system/brebo-office-test-market-monitor.service
    [[ "$(git hash-object "$dest")" = 03a6c5edb92838dffd94161b89d71a76fe5b1e4b ]] || deny EXISTING_UNIT_DIFFERS_REVIEW_REQUIRED
    install -o root -g root -m 600 "$dest" "$stage/previous.service"
    install -o root -g root -m 644 "$stage/brebo-office-test-market-monitor.service" "$dest"
    if ! systemctl daemon-reload; then
        install -o root -g root -m 644 "$stage/previous.service" "$dest"
        systemctl daemon-reload || true
        deny UNIT_RELOAD_FAILED
    fi
    echo MARKET_SERVICE_GROUP=PRIMARY_GROUP
else
    systemctl daemon-reload
fi
echo MARKET_UNITS=INSTALLED_NOT_STARTED
echo MARKET_FLAGS_CHANGED=NO
