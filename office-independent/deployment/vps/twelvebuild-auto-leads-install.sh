#!/usr/bin/env bash
# Execute only the reviewed, separately installed root-owned copy.
set -euo pipefail
umask 077
deny(){ printf 'TWELVEBUILD_AUTO_VPS=BLOCKED %s\n' "$1" >&2; exit 2; }
self=/usr/local/sbin/office-test-twelvebuild-auto-leads-install
original=/usr/local/sbin/office-test-twelvebuild-install
[[ "$(id -u)" = 0 && "$(readlink -f -- "$0")" = "$self" && ! -L "$self" && "$(stat -c '%U:%a' "$self")" = root:700 ]] || deny REVIEWED_ROOT_COPY_REQUIRED
[[ $# -ge 2 && $# -le 3 && "$2" =~ ^[a-f0-9]{40}$ ]] || deny USAGE
mode="$1"; sha="$2"; confirm="${3:-}"
case "$mode" in
    --plan|--verify) [[ -z "$confirm" ]] || deny UNEXPECTED_CONFIRMATION ;;
    --apply) [[ "$confirm" = CONFIRM-OFFICE-TEST-TWELVEBUILD-AUTO-SCHEMA ]] || deny CONFIRM_SCHEMA_REQUIRED ;;
    --install-unit) [[ "$confirm" = CONFIRM-OFFICE-TEST-TWELVEBUILD-AUTO-UNIT ]] || deny CONFIRM_UNIT_REQUIRED ;;
    --accept-service) [[ "$confirm" = CONFIRM-OFFICE-TEST-TWELVEBUILD-AUTO-ACCEPTANCE ]] || deny CONFIRM_ACCEPTANCE_REQUIRED ;;
    --install-hook) [[ "$confirm" = CONFIRM-OFFICE-TEST-TWELVEBUILD-AUTO-HOOK ]] || deny CONFIRM_HOOK_REQUIRED ;;
    *) deny USAGE ;;
esac
release="/srv/brebo/office-test/releases/$sha"
check_release(){
    [[ "$(readlink -f /srv/brebo/office-test/current)" = "$release" && "$(cat "$release/.office-source-sha")" = "$sha" ]] || deny ACTIVE_RELEASE_MISMATCH
}
check_release
[[ -f "$original" && ! -L "$original" && "$(stat -c '%U:%a' "$original")" = root:700
    && "$(git hash-object "$original")" = 1689e2168854146efe40c2b2a7032cf01652f53d ]] || deny ORIGINAL_INSTALLER_REVIEW_REQUIRED
"$original" --verify "$sha"
exec 9>/run/brebo-office-test-twelvebuild-migration.lock
flock -n 9 || deny MIGRATION_BUSY
stage="$(mktemp -d /run/brebo-twelvebuild-auto-XXXXXXXX)"
backup=''
trap 'rm -rf -- "$stage"; if [[ -n "$backup" ]]; then rm -f -- "$backup"; fi' EXIT
copy_reviewed(){
    local source="$1" destination="$2" expected="$3"
    [[ -f "$source" && ! -L "$source" ]] || deny REVIEWED_SOURCE_MISSING
    cp -- "$source" "$destination"
    chmod 600 "$destination"
    [[ "$(git hash-object "$destination")" = "$expected" ]] || deny REVIEWED_BLOB_MISMATCH
}
copy_reviewed "$release/deployment/vps/OfficeTwelveBuildAutoLeadSchema.php" "$stage/OfficeTwelveBuildAutoLeadSchema.php" 18d4cf552fd92fb903f9ed767051fa0e5a605ab6
cat > "$stage/run.php" <<'PHP'
<?php
declare(strict_types=1);
require __DIR__.'/OfficeTwelveBuildAutoLeadSchema.php';
if(PHP_SAPI!=='cli'||posix_geteuid()!==0
    ||realpath('/srv/brebo/office-test/current')!==$argv[2]
    ||trim((string)file_get_contents($argv[2].'/.office-source-sha'))!==basename($argv[2]))exit(2);
try{
    $db=new PDO('mysql:host=localhost;dbname=brebo_office_test;charset=utf8mb4','root','',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if((int)$db->query("SELECT GET_LOCK('office_test_twelvebuild_schema',0)")->fetchColumn()!==1)throw new RuntimeException('TWELVEBUILD_AUTO_SCHEMA_LOCK_BUSY');
    try{
        if($argv[1]==='--apply')OfficeTwelveBuildAutoLeadSchema::install($db);
        $plan=OfficeTwelveBuildAutoLeadSchema::plan($db);
        echo 'TWELVEBUILD_AUTO_SCHEMA='.$plan['status'].PHP_EOL;
        echo 'TWELVEBUILD_AUTO_SCHEMA_SHA256='.$plan['checksum'].PHP_EOL;
        if(in_array($argv[1],['--apply','--verify'],true)&&$plan['status']!=='VERIFIED')exit(2);
    }finally{$db->query("SELECT RELEASE_LOCK('office_test_twelvebuild_schema')");}
}catch(Throwable $e){
    $message=$e->getMessage();
    fwrite(STDERR,"TWELVEBUILD_AUTO_VPS=BLOCKED ".(preg_match('/^TWELVEBUILD_AUTO_[A-Z_]+$/D',$message)?$message:'SCHEMA_OR_LOCAL_DB_UNAVAILABLE').PHP_EOL);
    exit(2);
}
PHP
check_release
run_schema(){ php -d display_errors=0 -d log_errors=0 -d zend.exception_ignore_args=1 "$stage/run.php" "$1" "$release"; }
plan="$(run_schema --plan)"
printf '%s\n' "$plan"
if [[ "$mode" = --plan ]]; then
    echo PLAN_ONLY_NO_WRITES=YES
    exit 0
fi
if [[ "$mode" = --verify ]]; then
    run_schema --verify
    exit 0
fi
if [[ "$mode" = --apply ]]; then
    if ! grep -Fxq 'TWELVEBUILD_AUTO_SCHEMA=VERIFIED' <<< "$plan"; then
        backup_dir=/var/backups/brebo-office-test
        [[ -d "$backup_dir" && ! -L "$backup_dir" && "$(stat -c '%U:%a' "$backup_dir")" = root:700 ]] || deny PRIVATE_BACKUP_DIR_REQUIRED
        backup="$(mktemp "$backup_dir/pre-twelvebuild-auto-XXXXXXXX")"
        mariadb-dump --user=root --protocol=socket --single-transaction --quick --skip-lock-tables --no-tablespaces brebo_office_test 2>/dev/null | gzip -9 > "$backup"
        gzip -t "$backup"
        [[ -s "$backup" ]] || deny BACKUP_EMPTY
        mv -- "$backup" "$backup.sql.gz"
        saved="$backup.sql.gz"; backup=''
        sha256sum "$saved"
        echo TWELVEBUILD_AUTO_BACKUP=PASS
        check_release
        run_schema --apply
    fi
    run_schema --verify
    echo TWELVEBUILD_AUTO_FLAGS_CHANGED=NO
    exit 0
fi
run_schema --verify
envfile=/etc/brebo/office-test-12build-auto-leads.env
[[ -f "$envfile" && ! -L "$envfile" && "$(stat -c '%U:%a' "$envfile")" = root:600 ]] || deny PRIVATE_AUTO_ENV_REQUIRED
id brebo-12build-leads >/dev/null 2>&1 || deny DEDICATED_USER_REQUIRED
[[ "$(id -u brebo-12build-leads)" =~ ^[1-9][0-9]*$ && "$(id -Gn brebo-12build-leads)" = brebo-12build-leads ]] || deny NONROOT_USER_REQUIRED
runuser -u brebo-12build-leads -- test -r "$release/bin/office-twelvebuild-auto-leads.php" || deny WORKER_PATH_ACCESS_REQUIRED
for env in /etc/brebo/office-test-12build.env /etc/brebo/office-test-12build-sync.env "$envfile"; do
    runuser -u brebo-12build-leads -- test ! -r "$env" || deny WORKER_SECRET_ISOLATION_REQUIRED
done
unit=brebo-office-test-twelvebuild-auto-leads.service
copy_reviewed "$release/deployment/vps/$unit" "$stage/$unit" 3b8d3836160b11925c6a621ea673671d4802061b
dest="/etc/systemd/system/$unit"
if [[ -e "$dest" || -L "$dest" ]]; then
    [[ -f "$dest" && ! -L "$dest" && "$(stat -c '%U:%a' "$dest")" = root:644
        && "$(git hash-object "$dest")" = "$(git hash-object "$stage/$unit")" ]] || deny EXISTING_UNIT_REVIEW_REQUIRED
fi
[[ ! -e "/etc/systemd/system/$unit.d" && ! -e "/run/systemd/system/$unit.d" ]] || deny EXISTING_DROPIN_REVIEW_REQUIRED
check_release
if [[ "$mode" = --install-unit ]]; then
    if [[ ! -e "$dest" ]]; then install -o root -g root -m 0644 "$stage/$unit" "$dest"; fi
    systemctl daemon-reload
    echo TWELVEBUILD_AUTO_UNIT=INSTALLED
    echo TWELVEBUILD_AUTO_HOOK_ACTIVATION=SEPARATE_ACCEPTANCE_REQUIRED
    exit 0
fi
[[ -f "$dest" && ! -L "$dest" ]] || deny AUTO_UNIT_NOT_INSTALLED
# Copy only the pinned helper into the root-private staging directory.
copy_reviewed "$release/deployment/vps/twelvebuild-service-acceptance.py" "$stage/acceptance.py" ab03910e307532baaa6b937f49bae66b25d04739
if [[ "$mode" = --accept-service ]]; then
    check_release
    /usr/bin/python3 -I "$stage/acceptance.py" record auto "$sha" || deny MANUAL_AUTO_ACCEPTANCE_FAILED
    echo TWELVEBUILD_AUTO_ACCEPTANCE=PASS
    exit 0
fi
/usr/bin/python3 -I "$stage/acceptance.py" verify auto "$sha" || deny MANUAL_AUTO_ACCEPTANCE_REQUIRED
for service in "$unit" brebo-office-test-twelvebuild.service brebo-office-test-twelvebuild.timer; do
    [[ "$(systemctl show "$service" -p ActiveState --value)" = inactive ]] || deny SERVICE_OR_TIMER_NOT_INACTIVE
done
provider=/etc/systemd/system/brebo-office-test-twelvebuild.service
[[ -f "$provider" && ! -L "$provider" && "$(git hash-object "$provider")" = 9c175cb92a1cffc869c872906182daf86a62a357 ]] || deny ORIGINAL_PROVIDER_UNIT_REVIEW_REQUIRED
hook_dir="$provider.d"
hook="$hook_dir/50-twelvebuild-auto-leads.conf"
copy_reviewed "$release/deployment/vps/twelvebuild-auto-leads-on-success.conf" "$stage/hook.conf" 824e318fc30ad774eec6716f364319d754a769b9
[[ ! -e /run/systemd/system/brebo-office-test-twelvebuild.service.d ]] || deny EXISTING_DROPIN_REVIEW_REQUIRED
if [[ -e "$hook_dir" || -L "$hook_dir" ]]; then
    [[ -d "$hook_dir" && ! -L "$hook_dir" && "$(stat -c '%U:%a' "$hook_dir")" = root:755 ]] || deny EXISTING_DROPIN_REVIEW_REQUIRED
    shopt -s nullglob dotglob
    for entry in "$hook_dir"/*; do
        [[ -f "$entry" && ! -L "$entry" && "$(stat -c '%U:%a' "$entry")" = root:644 ]] || deny EXISTING_DROPIN_REVIEW_REQUIRED
        if [[ "$entry" = "$hook" ]]; then
            [[ "$(git hash-object "$entry")" = "$(git hash-object "$stage/hook.conf")" ]] || deny EXISTING_DROPIN_REVIEW_REQUIRED
        elif [[ "$entry" = "$hook_dir/40-twelvebuild-details.conf" ]]; then
            [[ "$(git hash-object "$entry")" = acb3661996d12f9ba464ebe4d2a27d1d132b35d2 ]] || deny EXISTING_DROPIN_REVIEW_REQUIRED
        else
            deny EXISTING_DROPIN_REVIEW_REQUIRED
        fi
    done
else
    install -d -o root -g root -m 0755 "$hook_dir"
fi
check_release
if [[ ! -e "$hook" ]]; then install -o root -g root -m 0644 "$stage/hook.conf" "$hook"; fi
systemctl daemon-reload
echo TWELVEBUILD_AUTO_HOOK=INSTALLED
echo TWELVEBUILD_TIMER_ACTIVATION=SEPARATE_ACCEPTANCE_REQUIRED
