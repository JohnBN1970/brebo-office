#!/usr/bin/env bash
# Bounded, root-owned Office-test installer for the reviewed broker and AI proposal update.
# No production paths, generic commands, new credentials, or execution from the release tree.
set -Eeuo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
umask 077
fail(){ printf 'BLOCKED=%s\n' "$1" >&2; exit 1; }
mode="${1-}"
expected="${2-}"
case "$mode" in
  --plan|--verify) [[ $# == 2 ]] || fail INVALID_ARGUMENTS ;;
  --apply) [[ $# == 3 && "$3" == CONFIRM-OFFICE-TEST-DEVELOPMENT ]] || fail CONFIRMATION_REQUIRED ;;
  *) fail INVALID_MODE ;;
esac
[[ "$expected" =~ ^[0-9a-f]{40}$ ]] || fail INVALID_RELEASE_SHA
[[ "$EUID" == 0 ]] || fail ROOT_REQUIRED
root=/srv/brebo/office-test
lib=/usr/local/libexec/brebo-office-test-development
config=/etc/brebo-office-test-development
broker=brebo-office-test-development.service
dispatch=brebo-office-test-development-dispatch.service
timer=brebo-office-test-development-dispatch.timer
account=brebo-office-test-development
state=/var/lib/brebo-office-test-development
socket=/run/brebo-office-test-development/requests.sock
dropdir=/etc/systemd/system/brebo-office-test-development-dispatch.service.d
drop="$dropdir/90-companycontrol-sdk-release.conf"
key="$config/codex-api-key"
github_key="$config/github-issues-token"
broker_file="$lib/companycontrol-development-broker.py"
build_file="$lib/codex/build.py"
broker_blob=087d1b8ea91fbe3323f9a756e00d5328557b07a0
build_blob=7eab22478f898d0124616cf98ffe937d630adadb

root_dir(){
  [[ -d "$1" && ! -L "$1" && $(realpath -e "$1") == "$1" && $(stat -c '%u' "$1") == 0 ]] || fail ROOT_MANAGED_DIRECTORY_REQUIRED
  local m; m=$(stat -c '%a' "$1")
  (( (8#$m & 0022) == 0 )) || fail UNSAFE_DIRECTORY_PERMISSIONS
}
root_file(){
  [[ -f "$1" && ! -L "$1" && $(stat -c '%u' "$1") == 0 ]] || fail ROOT_MANAGED_FILE_REQUIRED
  local m; m=$(stat -c '%a' "$1")
  (( (8#$m & 0022) == 0 )) || fail UNSAFE_FILE_PERMISSIONS
}
blob(){
  [[ -f "$1" && ! -L "$1" && $(git hash-object --no-filters "$1") == "$2" ]] || fail REVIEWED_BLOB_MISMATCH
}
release(){
  [[ $(realpath -e "$root/current") == "$root/releases/$expected" ]] || fail ACTIVE_SANDBOX_RELEASE_MISMATCH
  [[ $(cat "$root/releases/$expected/.office-source-sha") == "$expected" ]] || fail RELEASE_MARKER_MISMATCH
}
# BEGIN CREDENTIAL_MAP_PARSER
# systemctl show need not render structured D-Bus properties. Read the actual
# manager property a(ss); it contains IDs and source paths, never key contents.
parse_credential_map(){
  python3 -c '
import json, sys
try:
    obj = json.load(sys.stdin)
    if not isinstance(obj, dict) or obj.get("type") != "a(ss)" or not isinstance(obj.get("data"), list):
        raise ValueError()
    pairs = obj["data"]
    if any(not isinstance(p, list) or len(p) != 2 or not all(isinstance(v, str) for v in p) for p in pairs):
        raise ValueError()
    entries = dict(pairs)
    if len(entries) != len(pairs):
        raise ValueError()
except (ValueError, TypeError):
    raise SystemExit("BLOCKED=CREDENTIAL_METADATA_INVALID")
if entries.get("github-issues-token") != sys.argv[1]:
    raise SystemExit("BLOCKED=EXISTING_GITHUB_CREDENTIAL_UNAVAILABLE_OR_DIFFERENT")
if "codex-api-key" not in entries:
    print("absent")
elif entries["codex-api-key"] == sys.argv[2]:
    print("present")
else:
    raise SystemExit("BLOCKED=DIFFERENT_EXISTING_SDK_CREDENTIAL")
' "$1" "$2"
}
# END CREDENTIAL_MAP_PARSER
credential_state(){
  busctl --system --json=short get-property org.freedesktop.systemd1 \
    /org/freedesktop/systemd1/unit/brebo_2doffice_2dtest_2ddevelopment_2ddispatch_2eservice \
    org.freedesktop.systemd1.Service LoadCredential | parse_credential_map "$github_key" "$key"
}
preflight(){
  release
  for x in /usr/local/libexec "$lib" "$lib/codex" "$config" /etc/systemd/system; do root_dir "$x"; done
  if [[ -e "$dropdir" || -L "$dropdir" ]]; then root_dir "$dropdir"; fi
  if [[ -e "$drop" || -L "$drop" ]]; then root_file "$drop"; fi
  for f in "$broker_file" "$build_file" "$config/serve.env" "$config/dispatch.env" "$key" "$lib/codex/run.mjs" "$lib/codex/package-lock.json" "$lib/codex/package.json"; do root_file "$f"; done
  [[ -s "$key" ]] || fail SDK_CREDENTIAL_UNAVAILABLE
  local m; m=$(stat -c '%a' "$key")
  (( (8#$m & 0077) == 0 )) || fail SDK_CREDENTIAL_PERMISSIONS
  [[ -d "$lib/codex/node_modules/@openai/codex-sdk" ]] || fail EXISTING_SDK_INSTALLATION_REQUIRED
  for unit in "$broker" "$dispatch"; do
    [[ $(systemctl show -p User --value "$unit") == "$account" ]] || fail SERVICE_IDENTITY_MISMATCH
    [[ $(systemctl show -p NoNewPrivileges --value "$unit") == yes ]] || fail SERVICE_PRIVILEGE_BOUNDARY_MISMATCH
    [[ $(systemctl show -p ProtectSystem --value "$unit") == strict ]] || fail SERVICE_FILESYSTEM_BOUNDARY_MISMATCH
  done
  [[ $(systemctl show -p RestrictAddressFamilies --value "$broker") == AF_UNIX ]] || fail BROKER_NETWORK_BOUNDARY_MISMATCH
  [[ $(systemctl show -p ExecStart --value "$broker") == *"argv[]=/usr/bin/python3 $broker_file serve ;"* ]] || fail BROKER_COMMAND_MISMATCH
  [[ $(systemctl show -p ExecStart --value "$dispatch") == *"argv[]=/usr/bin/python3 $broker_file dispatch-one ;"* ]] || fail DISPATCH_COMMAND_MISMATCH
  systemctl is-active --quiet "$broker" || fail EXISTING_BROKER_INACTIVE
  systemctl is-active --quiet "$timer" || fail EXISTING_TIMER_INACTIVE
  [[ -S "$socket" ]] || fail EXISTING_SOCKET_UNAVAILABLE
  blob "$lib/codex/run.mjs" 4ffd44804866a894aceb5d66a009906238c5d2f7
  blob "$lib/codex/package-lock.json" f06be61680af9091ec65897816766b79fe13873d
  blob "$lib/codex/package.json" 50f63d35c4c999be83d20703de1331559709b8c4
  sdk_credential=$(credential_state) || fail CREDENTIAL_METADATA_NOT_VERIFIED
  root_file "$github_key"
  [[ -s "$github_key" ]] || fail GITHUB_CREDENTIAL_FILE_EMPTY
  local gm; gm=$(stat -c '%a' "$github_key")
  (( (8#$gm & 0077) == 0 )) || fail GITHUB_CREDENTIAL_FILE_PERMISSIONS
  blob "$root/releases/$expected/deployment/vps/companycontrol-development-broker.py" "$broker_blob"
  blob "$root/releases/$expected/deployment/vps/codex/build.py" "$build_blob"
}
verify_installed(){
  local verify_timer="${1:-yes}"
  release
  blob "$broker_file" "$broker_blob"
  blob "$build_file" "$build_blob"
  root_file "$drop"
  grep -Fxq 'TimeoutStartSec=600' "$drop" || fail DISPATCH_TIMEOUT_NOT_VERIFIED
  local c; c=$(credential_state) || fail CREDENTIAL_METADATA_NOT_VERIFIED
  [[ "$c" == present ]] || fail DISPATCH_CREDENTIAL_CONFIGURATION_NOT_CONFIRMED
  python3 - "$config" "$state/requests.sqlite3" <<'PY' || fail AUTHORIZATION_CONFIGURATION_NOT_VERIFIED
import pathlib, re, sqlite3, sys
config = pathlib.Path(sys.argv[1])
for name in ('serve.env', 'dispatch.env'):
    lines = (config / name).read_text().splitlines()
    flags = [x for x in lines if re.match(r'^\s*(?:export\s+)?CC_DEV_SDK_RELEASE_ENABLED\s*=', x)]
    if flags != ['CC_DEV_SDK_RELEASE_ENABLED=true']:
        raise SystemExit('BLOCKED=SDK_FLAG_NOT_VERIFIED')
p = pathlib.Path(sys.argv[2])
if not p.is_file() or p.is_symlink():
    raise SystemExit('BLOCKED=RECEIPT_DATABASE_NOT_VERIFIED')
with sqlite3.connect(p.resolve().as_uri()+'?mode=ro', uri=True) as db:
    for name in ('build_authorizations','development_plans'):
        if not db.execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?", (name,)).fetchone():
            raise SystemExit('BLOCKED=AUTHORIZATION_OR_PLAN_SCHEMA_NOT_VERIFIED')
PY
  systemctl is-active --quiet "$broker" || fail BROKER_START_FAILED
  [[ -S "$socket" ]] || fail SOCKET_START_FAILED
  if [[ "$verify_timer" == yes ]]; then
    systemctl is-active --quiet "$timer" || fail TIMER_START_FAILED
    printf 'ACTIVE_SANDBOX_SHA=%s\nBROKER_SERVICE=PASS\nAUTHORIZATION_SCHEMA=PASS\nDISPATCH_TIMER=PASS\nSDK_CREDENTIAL_CONFIGURATION=PASS\nFUNCTIONAL_ACCEPTANCE=OPEN\nPRODUCTION=UNTOUCHED\n' "$expected"
  fi
}
if [[ "$mode" == --apply ]]; then
  exec 9>/run/lock/companycontrol-sandbox-phase27.lock
  flock -n 9 || fail UPDATE_ALREADY_RUNNING
fi
preflight
if [[ "$mode" == --plan ]]; then
  printf 'ACTIVE_SANDBOX_SHA=%s\nPREFLIGHT=PASS\nSOURCE_BLOBS=PASS\nCHANGES=NONE\n' "$expected"
  exit 0
fi
if [[ "$mode" == --verify ]]; then verify_installed; exit 0; fi
if (verify_installed) >/dev/null 2>&1; then
  verify_installed
  echo 'INSTALLATION=ALREADY_VERIFIED'
  exit 0
fi

backup=$(mktemp -d /root/cc-development-release-28.XXXXXXXX)
stage="$backup/stage"; mkdir "$stage"
install -m 0600 "$root/releases/$expected/deployment/vps/companycontrol-development-broker.py" "$stage/broker.py"
install -m 0600 "$root/releases/$expected/deployment/vps/codex/build.py" "$stage/build.py"
blob "$stage/broker.py" "$broker_blob"
blob "$stage/build.py" "$build_blob"
python3 - "$stage" <<'PY'
import pathlib, sys
for p in pathlib.Path(sys.argv[1]).glob('*.py'):
    compile(p.read_bytes(), str(p), 'exec')
PY
printf 'SOURCE_BLOBS=PASS\nSYNTAX=PASS\n'
cp -a "$broker_file" "$backup/broker.py"
cp -a "$build_file" "$backup/build.py"
cp -a "$config/serve.env" "$backup/serve.env"
cp -a "$config/dispatch.env" "$backup/dispatch.env"
if [[ -f "$drop" ]]; then cp -a "$drop" "$backup/drop-in.conf"; fi
socket_identity=$(stat -c '%u:%g:%a' "$socket")
changed=0; timer_stopped=0; broker_stopped=0; committed=0
rollback(){
  local rc=$? ok=1
  trap - EXIT
  if (( rc != 0 && ! committed )); then
    set +e
    if (( changed )); then
      systemctl stop "$broker" || ok=0
      cp -a "$backup/broker.py" "$broker_file" || ok=0
      cp -a "$backup/build.py" "$build_file" || ok=0
      cp -a "$backup/serve.env" "$config/serve.env" || ok=0
      cp -a "$backup/dispatch.env" "$config/dispatch.env" || ok=0
      if [[ -f "$backup/drop-in.conf" ]]; then cp -a "$backup/drop-in.conf" "$drop" || ok=0; else rm -f "$drop" || ok=0; fi
      systemctl daemon-reload || ok=0
    fi
    if (( broker_stopped )); then systemctl start "$broker" || ok=0; fi
    if (( timer_stopped )); then systemctl start "$timer" || ok=0; fi
    if (( ok )); then echo 'ACTIVATION=BLOCKED; ROLLBACK=CONFIG_RESTORED'; else echo 'ACTIVATION=BLOCKED; ROLLBACK=REQUIRES_ADMIN'; fi
  fi
  echo "BACKUP=$backup"
  exit "$rc"
}
trap rollback EXIT
timer_stopped=1; systemctl stop "$timer"
case $(systemctl show -p ActiveState --value "$dispatch") in inactive|failed) ;; *) fail DISPATCH_BUSY_NO_INTERRUPTION ;; esac
broker_stopped=1; systemctl stop "$broker"
case $(systemctl show -p ActiveState --value "$dispatch") in inactive|failed) ;; *) fail DISPATCH_BECAME_BUSY ;; esac
# Use SQLite's backup API. Never restore the receipt database automatically.
python3 - "$state/requests.sqlite3" "$backup/requests.sqlite3" <<'PY'
import pathlib, sqlite3, sys
src = pathlib.Path(sys.argv[1]); dst = pathlib.Path(sys.argv[2])
if not src.is_file() or src.is_symlink():
    raise SystemExit('BLOCKED=PRIVATE_RECEIPT_DATABASE_REQUIRED')
with sqlite3.connect(src.resolve().as_uri()+'?mode=ro', uri=True) as db, sqlite3.connect(dst) as target:
    db.backup(target)
    if target.execute('PRAGMA integrity_check').fetchone()[0] != 'ok':
        raise SystemExit('BLOCKED=BACKUP_INTEGRITY_CHECK')
    if target.execute("SELECT 1 FROM builds WHERE phase IN ('release-queued','release-claimed','running') LIMIT 1").fetchone():
        raise SystemExit('BLOCKED=EXISTING_BUILD_REQUIRES_RECONCILIATION')
    if target.execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name='development_plans'").fetchone() and target.execute("SELECT 1 FROM development_plans WHERE state IN ('queued','claimed') LIMIT 1").fetchone():
        raise SystemExit('BLOCKED=EXISTING_PLAN_REQUIRES_RECONCILIATION')
PY
python3 - "$backup" <<'PY'
import pathlib, re, sys
p=pathlib.Path(sys.argv[1]); stage=p/'stage'
for name in ('serve.env','dispatch.env'):
    lines=(p/name).read_text().splitlines()
    lines=[line for line in lines if not re.match(r'^\s*(?:export\s+)?CC_DEV_SDK_RELEASE_ENABLED\s*=',line)]
    (stage/name).write_text('\n'.join(lines+['CC_DEV_SDK_RELEASE_ENABLED=true'])+'\n')
PY
printf '[Service]\nTimeoutStartSec=600\n' > "$stage/drop-in.conf"
if [[ "$sdk_credential" == absent ]] || { [[ -f "$drop" ]] && grep -Fxq "LoadCredential=codex-api-key:$key" "$drop"; }; then
  printf 'LoadCredential=codex-api-key:%s\n' "$key" >> "$stage/drop-in.conf"
fi
release
changed=1
install -o root -g root -m 0644 "$stage/broker.py" "$broker_file"
install -o root -g root -m 0644 "$stage/build.py" "$build_file"
install -o root -g root -m 0600 "$stage/serve.env" "$config/serve.env"
install -o root -g root -m 0600 "$stage/dispatch.env" "$config/dispatch.env"
install -d -o root -g root -m 0755 "$dropdir"
install -o root -g root -m 0644 "$stage/drop-in.conf" "$drop"
systemctl daemon-reload
systemctl start "$broker"
for _ in $(seq 1 50); do
  if systemctl is-active --quiet "$broker" && [[ -S "$socket" ]]; then break; fi
  sleep 0.2
done
[[ -S "$socket" && $(stat -c '%u:%g:%a' "$socket") == "$socket_identity" ]] || fail SOCKET_IDENTITY_CHANGED
# Verify flags, schema, credential and socket before scheduling any authorized work.
verify_installed no
systemctl start "$timer"
verify_installed
committed=1
echo 'INSTALLATION=VERIFIED'
