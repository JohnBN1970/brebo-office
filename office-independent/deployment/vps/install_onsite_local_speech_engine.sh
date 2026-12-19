#!/usr/bin/env bash
# Install and smoke-test the local Whisper engine in Office-test only.
# Does not enable the unit at boot, alter the employee worker env, or enable routing.
set -euo pipefail
umask 077

MODE=install
if [[ "${1:-}" == "--smoke-only" ]]; then MODE=smoke; fi
if [[ "$MODE" == install && $# != 4 ]]; then
  echo "Usage: $0 TURBO_MODEL_DIR LARGE_V3_MODEL_DIR EXISTING_WHISPER_VENV SYNTHETIC_FIXTURE_DIR" >&2
  echo "       $0 --smoke-only SYNTHETIC_FIXTURE_DIR" >&2
  exit 2
fi
if [[ "$MODE" == smoke && $# != 2 ]]; then
  echo "Usage: $0 --smoke-only SYNTHETIC_FIXTURE_DIR" >&2
  exit 2
fi
[[ "$(id -u)" -eq 0 ]] || { echo "Run as root"; exit 2; }
for bin in realpath sha256sum find cp install python3 systemctl systemd-run openssl journalctl useradd getent id stat mktemp; do
  command -v "$bin" >/dev/null || { echo "Missing required command: $bin"; exit 2; }
done

GROUP=brebo-office-test-language
SERVICE_USER=brebo-office-test-speech
APP=/opt/brebo-office-test-onsite-speech
DATA=/var/lib/brebo/office-test-onsite-speech
MODELS="$DATA/models"
ENV_FILE=/etc/brebo/office-test-onsite-local-speech.env
UNIT=/etc/systemd/system/brebo-office-test-onsite-local-speech.service
SCRIPT_DIR="$(cd -- "$(dirname -- "$0")" && pwd -P)"
SOCKET=/run/brebo-office-test-onsite-speech/engine.sock

wait_for_socket() {
  for attempt in {1..90}; do
    if [[ -S "$SOCKET" ]]; then return 0; fi
    if ! systemctl is-active --quiet brebo-office-test-onsite-local-speech.service; then
      journalctl -u brebo-office-test-onsite-local-speech.service -n 60 --no-pager
      return 1
    fi
    sleep 2
  done
  echo "Timed out waiting for the local speech Unix socket" >&2
  journalctl -u brebo-office-test-onsite-local-speech.service -n 60 --no-pager
  return 1
}

run_smoke() {
  local fixture_dir="$1"
  if ! systemd-run --wait --pipe --collect \
    -p EnvironmentFile="$ENV_FILE" \
    -p NoNewPrivileges=yes \
    "$APP/venv/bin/python" "$APP/onsite_speech_socket_smoke.py" "$fixture_dir" uk-clean.wav; then
    journalctl -u brebo-office-test-onsite-local-speech.service -n 60 --no-pager
    return 1
  fi
}

getent group "$GROUP" >/dev/null || { echo "Missing service group $GROUP"; exit 2; }
if [[ "$MODE" == smoke ]]; then
  FIXTURES="$(realpath -e -- "$2")"
  [[ -s "$FIXTURES/manifest.json" && -s "$ENV_FILE" && -s "$UNIT" ]] || {
    echo "Existing local speech installation or synthetic manifest is missing"; exit 2;
  }
  systemctl start brebo-office-test-onsite-local-speech.service
  wait_for_socket
  run_smoke "$FIXTURES"
  echo "LOCAL_SYNTHETIC_SOCKET_SMOKE=PASS"
  exit 0
fi
TURBO="$(realpath -e -- "$1")"
LARGE="$(realpath -e -- "$2")"
SOURCE_VENV="$(realpath -e -- "$3")"
FIXTURES="$(realpath -e -- "$4")"
# Prevent path replacement races: every ancestor must be root-owned. A
# root-owned sticky directory such as /tmp is allowed; its sticky bit prevents
# an unprivileged user from replacing the root-owned venv directory entry.
assert_safe_ancestors() {
  local path="$1" ancestor mode mode_value
  ancestor="$(dirname -- "$path")"
  while :; do
    [[ -d "$ancestor" && "$(stat -c '%u' "$ancestor")" == "0" ]] || {
      echo "Executable path ancestors must be root-owned directories: $ancestor"; return 1;
    }
    mode="$(stat -c '%a' "$ancestor")"
    mode_value=$((8#$mode))
    if (( mode_value & 0022 )) && ! (( mode_value & 01000 )); then
      echo "Executable path has a group/world-writable non-sticky ancestor: $ancestor"; return 1
    fi
    [[ "$ancestor" == "/" ]] && break
    ancestor="$(dirname -- "$ancestor")"
  done
}
assert_safe_ancestors "$SOURCE_VENV" || exit 2
if ! id "$SERVICE_USER" >/dev/null 2>&1; then
  useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin --gid "$GROUP" "$SERVICE_USER"
fi
PASSWD_ENTRY="$(getent passwd "$SERVICE_USER")"
IFS=: read -r account _ uid _ _ home shell <<< "$PASSWD_ENTRY"
[[ "$account" == "$SERVICE_USER" && "$uid" -gt 0 && "$home" == "/nonexistent" && "$shell" == "/usr/sbin/nologin" ]] || {
  echo "Speech account must be a non-root, no-home, no-login system identity"; exit 2;
}
id -Gn "$SERVICE_USER" | tr ' ' '\n' | grep -Fxq "$GROUP" || {
  echo "Dedicated speech account must belong to $GROUP"; exit 2;
}
[[ -x "$SOURCE_VENV/bin/python" && -x "$SOURCE_VENV/bin/pip" ]] || {
  echo "Existing benchmark venv is incomplete"; exit 2;
}
[[ "$(stat -c '%u' "$SOURCE_VENV")" == "0" ]] || {
  echo "Benchmark venv must be owned by root"; exit 2;
}
# Root ownership of the venv directory alone is insufficient: a nested
# executable owned by another user could otherwise be invoked with EUID 0.
[[ -z "$(find "$SOURCE_VENV" -xdev ! -uid 0 -print -quit)" ]] || {
  echo "Every benchmark venv entry must be owned by root"; exit 2;
}
# Symlink inode mode bits are commonly 0777 on Linux and do not grant
# write access to the link target. Validate non-symlink entries here; each
# symlink and its resolved target are checked independently below.
[[ -z "$(find "$SOURCE_VENV" -xdev ! -type l -perm /022 -print -quit)" ]] || {
  echo "Benchmark venv must not be group/world writable"; exit 2;
}
# Validate both symlink objects and their fully resolved targets. Venv Python
# may legitimately resolve outside the venv (for example /usr/bin/python3),
# but neither the link nor its final target may be controlled by another user.
while IFS= read -r -d '' link; do
  target="$(realpath -e -- "$link")" || {
    echo "Benchmark venv contains a broken or looping symlink"; exit 2;
  }
  [[ "$(stat -c '%u' "$target")" == "0" ]] || {
    echo "Benchmark venv symlink target must be owned by root: $link"; exit 2;
  }
  [[ -z "$(find "$target" -maxdepth 0 -perm /022 -print -quit)" ]] || {
    echo "Benchmark venv symlink target must not be group/world writable: $link"; exit 2;
  }
  assert_safe_ancestors "$target" || exit 2
done < <(find "$SOURCE_VENV" -xdev -type l -print0)
for executable in "$SOURCE_VENV/bin/python" "$SOURCE_VENV/bin/pip"; do
  resolved="$(realpath -e -- "$executable")" || {
    echo "Cannot resolve benchmark executable: $executable"; exit 2;
  }
  [[ -f "$resolved" && -x "$resolved" && "$(stat -c '%u' "$resolved")" == "0" ]] || {
    echo "Benchmark executable and resolved target must be root-owned executable files: $executable"; exit 2;
  }
  [[ -z "$(find "$resolved" -maxdepth 0 -perm /022 -print -quit)" ]] || {
    echo "Benchmark executable target must not be group/world writable: $executable"; exit 2;
  }
  assert_safe_ancestors "$resolved" || exit 2
done
[[ -s "$TURBO/model.bin" && -s "$LARGE/model.bin" && -s "$FIXTURES/manifest.json" ]] || {
  echo "Model files or synthetic manifest are missing"; exit 2;
}
[[ "$(sha256sum "$TURBO/model.bin" | awk '{print $1}')" == \
   "e76620f83d5f5b69efd3d87e3dc180c1bd21df9fbebacfd4335e5e1efcc018da" ]] || {
  echo "Turbo model hash does not match the tested artifact"; exit 2;
}
[[ "$(sha256sum "$LARGE/model.bin" | awk '{print $1}')" == \
   "69f74147e3334731bc3a76048724833325d2ec74642fb52620eda87352e3d4f1" ]] || {
  echo "Large V3 model hash does not match the tested artifact"; exit 2;
}
python3 - "$TURBO/model-source.json" "$LARGE/model-source.json" <<'PY'
import json
import re
import sys
expected = ("dropbox-dash/faster-whisper-large-v3-turbo", "Systran/faster-whisper-large-v3")
for path, repo in zip(sys.argv[1:], expected, strict=True):
    with open(path, encoding="utf-8") as stream:
        metadata = json.load(stream)
    if metadata.get("repo") != repo or not re.fullmatch(r"[a-f0-9]{40}", str(metadata.get("revision", ""))):
        raise SystemExit("Model source or immutable revision mismatch")
PY
for source in "$TURBO" "$LARGE"; do
  [[ "$(stat -c '%u' "$source")" == "0" ]] || {
    echo "Model directories must be owned by root"; exit 2;
  }
  [[ -z "$(find "$source" -xdev -perm /022 -print -quit)" ]] || {
    echo "Model directories must not be group/world writable"; exit 2;
  }
  [[ -z "$(find "$source" -type l -print -quit)" ]] || {
    echo "Model directory contains a symlink; refusing copy"; exit 2;
  }
  for required in model.bin config.json tokenizer.json; do
    [[ -s "$source/$required" ]] || { echo "Missing $required in $source"; exit 2; }
  done
done
[[ ! -e "$APP" && ! -e "$DATA" && ! -e "$ENV_FILE" && ! -e "$UNIT" ]] || {
  echo "Refusing to overwrite an existing local speech installation"; exit 2;
}

python3 - "$FIXTURES/manifest.json" <<'PY'
import json
import sys
from pathlib import Path
rows = json.loads(Path(sys.argv[1]).read_text(encoding="utf-8"))
if not rows or not all(row.get("synthetic") is True for row in rows):
    raise SystemExit("Only synthetic audio fixtures are accepted")
if not any(row.get("file") == "uk-clean.wav" for row in rows):
    raise SystemExit("Expected uk-clean.wav synthetic smoke fixture is missing")
PY

PYTHON_BIN="$("$SOURCE_VENV/bin/python" -c 'import sys; print(sys._base_executable)')"
PYTHON_BIN="$(realpath -e -- "$PYTHON_BIN")"
[[ -f "$PYTHON_BIN" && -x "$PYTHON_BIN" && "$(stat -c '%u' "$PYTHON_BIN")" == "0" ]] || {
  echo "Resolved benchmark Python interpreter must be a root-owned executable"; exit 2;
}
[[ -z "$(find "$PYTHON_BIN" -maxdepth 0 -perm /022 -print -quit)" ]] || {
  echo "Resolved benchmark Python interpreter must not be group/world writable"; exit 2;
}
assert_safe_ancestors "$PYTHON_BIN" || exit 2
LOCK_FILE="$(mktemp /run/onsite-local-speech-requirements.XXXXXX)"
trap 'rm -f -- "$LOCK_FILE"' EXIT
chown root:root "$LOCK_FILE"
chmod 0600 "$LOCK_FILE"
"$SOURCE_VENV/bin/python" -m pip freeze --all > "$LOCK_FILE"
if grep -Eq '(^-e | @ file:| @ https?:)' "$LOCK_FILE"; then
  echo "Benchmark venv contains non-reproducible editable or direct-URL packages"; exit 2;
fi
grep -Fxq 'faster-whisper==1.2.1' "$LOCK_FILE" || {
  echo "Benchmark environment is not faster-whisper 1.2.1"; exit 2;
}
grep -Eq '^ctranslate2==' "$LOCK_FILE" || {
  echo "CTranslate2 version is missing from benchmark lock"; exit 2;
}

install -d -o root -g root -m 0755 "$APP"
install -d -o root -g "$GROUP" -m 0750 "$MODELS/turbo" "$MODELS/large-v3"
cp -a "$TURBO/." "$MODELS/turbo/"
cp -a "$LARGE/." "$MODELS/large-v3/"
# Re-verify the copied immutable artifacts, closing the source-to-copy race.
[[ "$(sha256sum "$MODELS/turbo/model.bin" | awk '{print $1}')" == \
   "e76620f83d5f5b69efd3d87e3dc180c1bd21df9fbebacfd4335e5e1efcc018da" ]] || {
  echo "Copied Turbo model hash mismatch"; exit 2;
}
[[ "$(sha256sum "$MODELS/large-v3/model.bin" | awk '{print $1}')" == \
   "69f74147e3334731bc3a76048724833325d2ec74642fb52620eda87352e3d4f1" ]] || {
  echo "Copied Large V3 model hash mismatch"; exit 2;
}
python3 - "$MODELS/turbo/model-source.json" "$MODELS/large-v3/model-source.json" <<'PY'
import json
import re
import sys
expected = ("dropbox-dash/faster-whisper-large-v3-turbo", "Systran/faster-whisper-large-v3")
for path, repo in zip(sys.argv[1:], expected, strict=True):
    with open(path, encoding="utf-8") as stream:
        metadata = json.load(stream)
    if metadata.get("repo") != repo or not re.fullmatch(r"[a-f0-9]{40}", str(metadata.get("revision", ""))):
        raise SystemExit("Copied model source or immutable revision mismatch")
PY
chown -R root:"$GROUP" "$DATA"
find "$DATA" -type d -exec chmod 0750 {} +
find "$DATA" -type f -exec chmod 0640 {} +

install -m 0644 "$SCRIPT_DIR/../../local-services/onsite_speech_engine.py" "$APP/onsite_speech_engine.py"
install -m 0644 "$SCRIPT_DIR/../../local-services/onsite_speech_socket_smoke.py" "$APP/onsite_speech_socket_smoke.py"
install -m 0644 "$LOCK_FILE" "$APP/requirements.lock"
"$PYTHON_BIN" -m venv "$APP/venv"
"$APP/venv/bin/pip" install --no-input --disable-pip-version-check -r "$APP/requirements.lock"
# The installer runs with umask 077. Explicitly grant only the dedicated
# speech group traversal/read access to the venv; keep the secret env root-only.
chown -R root:"$GROUP" "$APP/venv"
find "$APP/venv" -type d -exec chmod 0750 {} +
find "$APP/venv" -type f -exec chmod u=rwX,g=rX,o= {} +
"$APP/venv/bin/python" -c 'from importlib.metadata import version; import ctranslate2, numpy; assert version("faster-whisper") == "1.2.1"'

SECRET="$(openssl rand -hex 32)"
if [[ ! -d /etc/brebo ]]; then install -d -o root -g root -m 0700 /etc/brebo; fi
{
  printf 'ONSITE_LOCAL_SPEECH_HMAC_SECRET=%s\n' "$SECRET"
  printf 'ONSITE_LOCAL_SPEECH_CPU_THREADS=3\n'
  printf 'ONSITE_LOCAL_SPEECH_LANGUAGE_THRESHOLD=0.95\n'
  printf 'ONSITE_LOCAL_SPEECH_QUEUE_SIZE=4\n'
  printf 'ONSITE_LOCAL_SPEECH_TURBO_MODEL=%s\n' "$MODELS/turbo"
  printf 'ONSITE_LOCAL_SPEECH_LARGE_MODEL=%s\n' "$MODELS/large-v3"
  printf 'HF_HUB_OFFLINE=1\n'
  printf 'HF_HUB_DISABLE_IMPLICIT_TOKEN=1\n'
  printf 'HF_HUB_DISABLE_TELEMETRY=1\n'
  printf 'PYTHONNOUSERSITE=1\n'
  printf 'OMP_NUM_THREADS=3\n'
  printf 'OPENBLAS_NUM_THREADS=3\n'
  printf 'MKL_NUM_THREADS=3\n'
} > "$ENV_FILE"
chown root:root "$ENV_FILE"
chmod 0600 "$ENV_FILE"
unset SECRET

install -m 0644 "$SCRIPT_DIR/brebo-office-test-onsite-local-speech.service" "$UNIT"
systemctl daemon-reload
systemctl start brebo-office-test-onsite-local-speech.service
wait_for_socket

echo "LOCAL_ENGINE=ACTIVE"
echo "BOOT_ENABLE=NO"
echo "EMPLOYEE_ROUTING=UNCHANGED_AND_DISABLED"
echo "MODEL_TURBO_SHA256=e76620f83d5f5b69efd3d87e3dc180c1bd21df9fbebacfd4335e5e1efcc018da"
echo "MODEL_LARGE_V3_SHA256=69f74147e3334731bc3a76048724833325d2ec74642fb52620eda87352e3d4f1"

run_smoke "$FIXTURES"
echo "LOCAL_SYNTHETIC_SOCKET_SMOKE=PASS"
echo "No employee audio was submitted. No paid API was called."
