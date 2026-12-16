#!/usr/bin/env bash
# Execute only the reviewed, separately installed root-owned copy.
set -euo pipefail
umask 077
deny(){ printf 'TWELVEBUILD_DETAILS_VPS=BLOCKED %s\n' "$1" >&2; exit 2; }
self=/usr/local/sbin/office-test-twelvebuild-details-install
original=/usr/local/sbin/office-test-twelvebuild-install
[[ "$(id -u)" = 0 && "$(readlink -f -- "$0")" = "$self" && ! -L "$self" && "$(stat -c '%U:%a' "$self")" = root:700 ]] || deny REVIEWED_ROOT_COPY_REQUIRED
[[ $# -ge 2 && $# -le 3 && "$2" =~ ^[a-f0-9]{40}$ ]] || deny USAGE
mode="$1"; sha="$2"; confirm="${3:-}"
case "$mode" in
    --plan|--verify) [[ -z "$confirm" ]] || deny UNEXPECTED_CONFIRMATION ;;
    --apply) [[ "$confirm" = CONFIRM-OFFICE-TEST-TWELVEBUILD-DETAILS-SCHEMA ]] || deny CONFIRM_SCHEMA_REQUIRED ;;
    --install-unit) [[ "$confirm" = CONFIRM-OFFICE-TEST-TWELVEBUILD-DETAILS-UNIT ]] || deny CONFIRM_UNIT_REQUIRED ;;
    --accept-service) [[ "$confirm" = CONFIRM-OFFICE-TEST-TWELVEBUILD-DETAILS-ACCEPTANCE ]] || deny CONFIRM_ACCEPTANCE_REQUIRED ;;
    --install-hook) [[ "$confirm" = CONFIRM-OFFICE-TEST-TWELVEBUILD-DETAILS-HOOK ]] || deny CONFIRM_HOOK_REQUIRED ;;
    --install-file-units) [[ "$confirm" = CONFIRM-OFFICE-TEST-TWELVEBUILD-FILE-UNITS ]] || deny CONFIRM_FILE_UNITS_REQUIRED ;;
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
stage="$(mktemp -d /run/brebo-twelvebuild-details-XXXXXXXX)"
backup=''
trap 'rm -rf -- "$stage"; if [[ -n "$backup" ]]; then rm -f -- "$backup"; fi' EXIT
copy_reviewed(){
    local source="$1" destination="$2" expected="$3"
    [[ -f "$source" && ! -L "$source" ]] || deny REVIEWED_SOURCE_MISSING
    cp -- "$source" "$destination"
    chmod 600 "$destination"
    [[ "$(git hash-object "$destination")" = "$expected" ]] || deny REVIEWED_BLOB_MISMATCH
}
copy_reviewed "$release/deployment/vps/OfficeTwelveBuildDetailSchema.php" "$stage/OfficeTwelveBuildDetailSchema.php" bd61abcbbff9308d93f2faf69042d6c4dfb0d9e2
cat > "$stage/run.php" <<'PHP'
<?php
declare(strict_types=1);
require __DIR__.'/OfficeTwelveBuildDetailSchema.php';
if(PHP_SAPI!=='cli'||posix_geteuid()!==0
    ||realpath('/srv/brebo/office-test/current')!==$argv[2]
    ||trim((string)file_get_contents($argv[2].'/.office-source-sha'))!==basename($argv[2]))exit(2);
try{
    $db=new PDO('mysql:host=localhost;dbname=brebo_office_test;charset=utf8mb4','root','',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if((int)$db->query("SELECT GET_LOCK('office_test_twelvebuild_schema',0)")->fetchColumn()!==1)throw new RuntimeException('TWELVEBUILD_DETAILS_SCHEMA_LOCK_BUSY');
    try{
        if($argv[1]==='--apply')OfficeTwelveBuildDetailSchema::install($db);
        $plan=OfficeTwelveBuildDetailSchema::plan($db);
        echo 'TWELVEBUILD_DETAILS_SCHEMA='.$plan['status'].PHP_EOL;
        echo 'TWELVEBUILD_DETAILS_SCHEMA_SHA256='.$plan['checksum'].PHP_EOL;
        if(in_array($argv[1],['--apply','--verify'],true)&&$plan['status']!=='VERIFIED')exit(2);
    }finally{$db->query("SELECT RELEASE_LOCK('office_test_twelvebuild_schema')");}
}catch(Throwable $e){
    $message=$e->getMessage();
    fwrite(STDERR,"TWELVEBUILD_DETAILS_VPS=BLOCKED ".(preg_match('/^TWELVEBUILD_DETAILS_[A-Z_]+$/D',$message)?$message:'SCHEMA_OR_LOCAL_DB_UNAVAILABLE').PHP_EOL);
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
    if ! grep -Fxq 'TWELVEBUILD_DETAILS_SCHEMA=VERIFIED' <<< "$plan"; then
        backup_dir=/var/backups/brebo-office-test
        [[ -d "$backup_dir" && ! -L "$backup_dir" && "$(stat -c '%U:%a' "$backup_dir")" = root:700 ]] || deny PRIVATE_BACKUP_DIR_REQUIRED
        backup="$(mktemp "$backup_dir/pre-twelvebuild-details-XXXXXXXX")"
        mariadb-dump --user=root --protocol=socket --single-transaction --quick --skip-lock-tables --no-tablespaces brebo_office_test 2>/dev/null | gzip -9 > "$backup"
        gzip -t "$backup"
        [[ -s "$backup" ]] || deny BACKUP_EMPTY
        mv -- "$backup" "$backup.sql.gz"
        saved="$backup.sql.gz"; backup=''
        sha256sum "$saved"
        echo TWELVEBUILD_DETAILS_BACKUP=PASS
        check_release
        run_schema --apply
    fi
    run_schema --verify
    echo TWELVEBUILD_DETAILS_FLAGS_CHANGED=NO
    exit 0
fi
run_schema --verify
envfile=/etc/brebo/office-test-12build-details.env
for env in /etc/brebo/office-test-12build.env /etc/brebo/office-test-12build-sync.env "$envfile"; do
    [[ -f "$env" && ! -L "$env" && "$(stat -c '%U:%a' "$env")" = root:600 ]] || deny PRIVATE_DETAILS_ENV_REQUIRED
done
id brebo-12build >/dev/null 2>&1 || deny DEDICATED_USER_REQUIRED
[[ "$(id -u brebo-12build)" =~ ^[1-9][0-9]*$ && "$(id -Gn brebo-12build)" = brebo-12build ]] || deny NONROOT_USER_REQUIRED
runuser -u brebo-12build -- test -r "$release/bin/office-twelvebuild-details.php" || deny WORKER_PATH_ACCESS_REQUIRED
for env in /etc/brebo/office-test-12build.env /etc/brebo/office-test-12build-sync.env "$envfile"; do
    runuser -u brebo-12build -- test ! -r "$env" || deny WORKER_SECRET_ISOLATION_REQUIRED
done
unit=brebo-office-test-twelvebuild-details.service
copy_reviewed "$release/deployment/vps/$unit" "$stage/$unit" 26545f1375631e8c67ae0521a0d899fad4589586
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
    echo TWELVEBUILD_DETAILS_UNIT=INSTALLED
    echo TWELVEBUILD_DETAILS_HOOK_ACTIVATION=SEPARATE_ACCEPTANCE_REQUIRED
    exit 0
fi
[[ -f "$dest" && ! -L "$dest" ]] || deny DETAILS_UNIT_NOT_INSTALLED
# Copy only the pinned helper into the root-private staging directory.
copy_reviewed "$release/deployment/vps/twelvebuild-service-acceptance.py" "$stage/acceptance.py" ab03910e307532baaa6b937f49bae66b25d04739
if [[ "$mode" = --accept-service ]]; then
    check_release
    /usr/bin/python3 -I "$stage/acceptance.py" record details "$sha" || deny MANUAL_DETAILS_ACCEPTANCE_FAILED
    echo TWELVEBUILD_DETAILS_ACCEPTANCE=PASS
    exit 0
fi
/usr/bin/python3 -I "$stage/acceptance.py" verify details "$sha" || deny MANUAL_DETAILS_ACCEPTANCE_REQUIRED
if [[ "$mode" = --install-file-units ]]; then
    # The binary contract and authenticated access are separately accepted by the operator.
    # This operation installs reviewed unit files, never enables the socket or FPM gate.
    runuser -u brebo-12build -- test -r "$release/bin/office-twelvebuild-file.php" || deny WORKER_PATH_ACCESS_REQUIRED
    # The current dedicated FPM identity is not the deploy account.
    # Inspect only the pool identity; never print FPM configuration or secrets.
    pool=/etc/php/8.3/fpm/pool.d/brebo-office-test.conf
    [[ -f "$pool" && ! -L "$pool" && "$(stat -c '%u' "$pool")" = 0 ]] || deny TEST_FPM_POOL_UNTRUSTED
    pool_mode="$(stat -c '%a' "$pool")"
    (( (8#$pool_mode & 0022) == 0 )) || deny TEST_FPM_POOL_UNTRUSTED
    awk '
        /^[[:space:]]*\[[^]]+\][[:space:]]*$/ {
            section=$0; gsub(/[[:space:]]/,"",section)
            if(section=="[brebo-office-test]") pools++
            next
        }
        section=="[brebo-office-test]" && /^[[:space:]]*user[[:space:]]*=/ {
            users++
            if($0 !~ /^[[:space:]]*user[[:space:]]*=[[:space:]]*brebo-office-test[[:space:]]*$/) bad=1
        }
        section=="[brebo-office-test]" && /^[[:space:]]*group[[:space:]]*=/ {
            groups++
            if($0 !~ /^[[:space:]]*group[[:space:]]*=[[:space:]]*brebo[[:space:]]*$/) bad=1
        }
        END { exit !(pools==1 && users==1 && groups==1 && !bad) }
    ' "$pool" || deny TEST_FPM_IDENTITY_MISMATCH
    id brebo-office-test >/dev/null 2>&1 || deny TEST_WEB_IDENTITY_REQUIRED
    [[ "$(id -u brebo-office-test)" =~ ^[1-9][0-9]*$ &&
        "$(id -u brebo-office-test)" != "$(id -u brebo-deploy)" &&
        "$(id -u brebo-office-test)" != "$(id -u brebo-12build)" ]] || deny TEST_FPM_IDENTITY_MISMATCH
    socket_unit=brebo-office-test-twelvebuild-files.socket
    file_unit=brebo-office-test-twelvebuild-files@.service
    copy_reviewed "$release/deployment/vps/$socket_unit" "$stage/$socket_unit" e945fc25a00cb15c3239af13786601e192559e26
    copy_reviewed "$release/deployment/vps/$file_unit" "$stage/$file_unit" a2b2a9fbd125afaca2584b1c919a546cb11c6879
    [[ ! -e /run/brebo-office-test-twelvebuild-files.sock && ! -L /run/brebo-office-test-twelvebuild-files.sock ]] || deny FILE_SOCKET_ALREADY_PRESENT
    [[ "$(systemctl show "$socket_unit" -p ActiveState --value)" = inactive ]] || deny FILE_SOCKET_NOT_INACTIVE
    [[ -z "$(systemctl list-units --type=service --state=active,activating,deactivating,reloading --no-legend --no-pager 'brebo-office-test-twelvebuild-files@*.service')" ]] || deny FILE_REQUESTS_STILL_RUNNING
    # Allow only the exact previously reviewed socket blob to be replaced.
    # The worker service, permissions and all other units remain unchanged.
    previous_socket_blob=bb8f52b2321a2c9c7d4eb432f7ad69af2d93dc99
    replace_socket=no
    for candidate in "$socket_unit" "$file_unit"; do
        target="/etc/systemd/system/$candidate"
        if [[ -e "$target" || -L "$target" ]]; then
            [[ -f "$target" && ! -L "$target" && "$(stat -c '%U:%G:%a' "$target")" = root:root:644 ]] || deny EXISTING_UNIT_REVIEW_REQUIRED
            installed_blob="$(git hash-object "$target")"
            if [[ "$installed_blob" != "$(git hash-object "$stage/$candidate")" ]]; then
                [[ "$candidate" = "$socket_unit" && "$installed_blob" = "$previous_socket_blob" ]] || deny EXISTING_UNIT_REVIEW_REQUIRED
                replace_socket=yes
            fi
        fi
        for dropin in "/etc/systemd/system/$candidate.d" "/run/systemd/system/$candidate.d"; do
            [[ ! -e "$dropin" && ! -L "$dropin" ]] || deny EXISTING_DROPIN_REVIEW_REQUIRED
        done
    done
    check_release
    if [[ "$replace_socket" = yes ]]; then
        backup_dir=/var/backups/brebo-office-test
        [[ -d "$backup_dir" && ! -L "$backup_dir" && "$(stat -c '%U:%a' "$backup_dir")" = root:700 ]] || deny PRIVATE_BACKUP_DIR_REQUIRED
        unit_backup="$(mktemp -d "$backup_dir/pre-twelvebuild-file-socket-XXXXXXXX")"
        cp -a -- "/etc/systemd/system/$socket_unit" "$unit_backup/"
        [[ "$(git hash-object "$unit_backup/$socket_unit")" = "$previous_socket_blob" ]] || deny FILE_SOCKET_BACKUP_FAILED
        install -o root -g root -m 0644 "$stage/$socket_unit" "/etc/systemd/system/$socket_unit"
        echo TWELVEBUILD_FILE_SOCKET_OWNER_UPDATED=YES
    fi
    for candidate in "$socket_unit" "$file_unit"; do
        target="/etc/systemd/system/$candidate"
        if [[ ! -e "$target" ]]; then install -o root -g root -m 0644 "$stage/$candidate" "$target"; fi
        [[ "$(git hash-object "$target")" = "$(git hash-object "$stage/$candidate")" ]] || deny REVIEWED_BLOB_MISMATCH
    done
    systemctl daemon-reload
    echo TWELVEBUILD_FILE_UNITS=INSTALLED
    echo TWELVEBUILD_FILE_SOCKET_ACTIVATION=SEPARATE_ACCEPTANCE_REQUIRED
    exit 0
fi
for service in "$unit" brebo-office-test-twelvebuild.service brebo-office-test-twelvebuild.timer; do
    [[ "$(systemctl show "$service" -p ActiveState --value)" = inactive ]] || deny SERVICE_OR_TIMER_NOT_INACTIVE
done
provider=/etc/systemd/system/brebo-office-test-twelvebuild.service
[[ -f "$provider" && ! -L "$provider" && "$(git hash-object "$provider")" = 9c175cb92a1cffc869c872906182daf86a62a357 ]] || deny ORIGINAL_PROVIDER_UNIT_REVIEW_REQUIRED
hook_dir="$provider.d"
hook="$hook_dir/40-twelvebuild-details.conf"
copy_reviewed "$release/deployment/vps/twelvebuild-details-on-success.conf" "$stage/hook.conf" acb3661996d12f9ba464ebe4d2a27d1d132b35d2
[[ ! -e /run/systemd/system/brebo-office-test-twelvebuild.service.d ]] || deny EXISTING_DROPIN_REVIEW_REQUIRED
if [[ -e "$hook_dir" || -L "$hook_dir" ]]; then
    [[ -d "$hook_dir" && ! -L "$hook_dir" && "$(stat -c '%U:%a' "$hook_dir")" = root:755 ]] || deny EXISTING_DROPIN_REVIEW_REQUIRED
    shopt -s nullglob dotglob
    for entry in "$hook_dir"/*; do
        [[ -f "$entry" && ! -L "$entry" && "$(stat -c '%U:%a' "$entry")" = root:644 ]] || deny EXISTING_DROPIN_REVIEW_REQUIRED
        if [[ "$entry" = "$hook" ]]; then
            [[ "$(git hash-object "$entry")" = "$(git hash-object "$stage/hook.conf")" ]] || deny EXISTING_DROPIN_REVIEW_REQUIRED
        elif [[ "$entry" = "$hook_dir/50-twelvebuild-auto-leads.conf" ]]; then
            [[ "$(git hash-object "$entry")" = 824e318fc30ad774eec6716f364319d754a769b9 ]] || deny EXISTING_DROPIN_REVIEW_REQUIRED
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
echo TWELVEBUILD_DETAILS_HOOK=INSTALLED
echo TWELVEBUILD_TIMER_ACTIVATION=SEPARATE_ACCEPTANCE_REQUIRED
