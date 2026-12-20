#!/usr/bin/env bash
# Install the pinned local MADLAD runtime in Office-test only.
# Model download is an explicit administrator step; inference has no network.
set -euo pipefail
umask 077

if [[ $# != 1 ]]; then
  echo "Usage: $0 EXISTING_MADLAD_MODEL_DIRECTORY" >&2
  exit 2
fi
[[ "$(id -u)" -eq 0 ]] || { echo "Run as root"; exit 2; }
for bin in realpath find stat install cp python3 systemctl getent useradd openssl chgrp chmod runuser; do
  command -v "$bin" >/dev/null || { echo "Missing command: $bin"; exit 2; }
done

GROUP=brebo-office-test-language
USER=brebo-office-test-translation
APP=/opt/brebo-office-test-onsite-translation
DATA=/var/lib/brebo/office-test-onsite-translation
CACHE="$DATA/cache"
MODEL="$DATA/model"
KEY=/var/lib/brebo/office-test-onsite-translation/secret.key
UNIT=/etc/systemd/system/brebo-office-test-onsite-translation.service
SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
SOURCE_ROOT="$(realpath -e -- "$SCRIPT_DIR/../..")"
SOURCE="$(realpath -e -- "$1")"

ancestor="$(dirname -- "$SOURCE")"
while :; do
  [[ -d "$ancestor" && "$(stat -c '%u' "$ancestor")" == "0" ]] || {
    echo "Model source ancestors must be root-owned directories"; exit 2;
  }
  mode="$(stat -c '%a' "$ancestor")"
  mode_value=$((8#$mode))
  if (( mode_value & 0022 )) && ! (( mode_value & 01000 )); then
    echo "Model source has a group/world-writable non-sticky ancestor"; exit 2
  fi
  [[ "$ancestor" == "/" ]] && break
  ancestor="$(dirname -- "$ancestor")"
done

getent group "$GROUP" >/dev/null || { echo "Missing shared OnSite language group"; exit 2; }
[[ -d "$SOURCE" && ! -L "$SOURCE" ]] || { echo "Model source must be a real directory"; exit 2; }
for file in config.json model.bin spiece.model model-source.json; do
  [[ -s "$SOURCE/$file" && ! -L "$SOURCE/$file" ]] || { echo "Missing/unsafe model file: $file"; exit 2; }
done
[[ -z "$(find "$SOURCE" -xdev -type l -print -quit)" ]] || { echo "Model directory must not contain symlinks"; exit 2; }
[[ "$(stat -c '%u' "$SOURCE")" == "0" ]] || { echo "Model directory must be root-owned"; exit 2; }
[[ -z "$(find "$SOURCE" -xdev ! -uid 0 -print -quit)" ]] || { echo "Every model entry must be root-owned"; exit 2; }
[[ -z "$(find "$SOURCE" -xdev -perm /022 -print -quit)" ]] || { echo "Model files must not be group/world writable"; exit 2; }

python3 - "$SOURCE/model-source.json" <<'PY'
import json, re, sys
from pathlib import Path
source = json.loads(Path(sys.argv[1]).read_text())
if source.get("repo") != "Nextcloud-AI/madlad400-3b-mt-ct2-int8_float32":
    raise SystemExit("Unexpected MADLAD repository")
if not re.fullmatch(r"[a-f0-9]{40}", str(source.get("revision", ""))):
    raise SystemExit("Model revision must be immutable")
if source.get("quantization") != "int8_float32":
    raise SystemExit("Unexpected model quantization")
PY

if ! id "$USER" >/dev/null 2>&1; then
  useradd --system --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin --gid "$GROUP" "$USER"
fi
PASSWD_ENTRY="$(getent passwd "$USER")"
IFS=: read -r account _ uid _ _ home shell <<< "$PASSWD_ENTRY"
[[ "$account" == "$USER" && "$uid" -gt 0 && "$home" == "/nonexistent" && "$shell" == "/usr/sbin/nologin" ]] || {
  echo "Translation service account must be non-root, no-home and no-login"; exit 2;
}

install -d -o root -g root -m 0755 "$APP" "$DATA"
if [[ -e "$MODEL" ]]; then
  [[ -d "$MODEL" && ! -L "$MODEL" ]] || { echo "Existing model destination is not a real directory"; exit 2; }
  [[ -z "$(find "$MODEL" -xdev -type l -print -quit)" ]] || { echo "Existing model destination contains symlinks"; exit 2; }
  [[ -z "$(find "$MODEL" -xdev ! -uid 0 -print -quit)" ]] || { echo "Existing model destination contains non-root-owned entries"; exit 2; }
  [[ -z "$(find "$MODEL" -xdev -perm /022 -print -quit)" ]] || { echo "Existing model destination has unsafe writable entries"; exit 2; }
  diff -qr --no-dereference "$SOURCE" "$MODEL" >/dev/null || {
    echo "Existing model destination differs from verified source; refusing reuse"; exit 2;
  }
  echo "MODEL_DESTINATION=VERIFIED_REUSE"
else
  install -d -o root -g root -m 0755 "$MODEL"
  cp -a --no-preserve=ownership "$SOURCE/." "$MODEL/"
fi
chown -R root:root "$MODEL"
chgrp -hR "$GROUP" "$MODEL"
chmod -R g+rX,go-w,o-rwx "$MODEL"
install -o root -g root -m 0444 "$SOURCE_ROOT/local-services/onsite_translation_engine.py" "$APP/onsite_translation_engine.py"
install -o root -g root -m 0444 "$SOURCE_ROOT/local-services/onsite_translation_preservation.py" "$APP/onsite_translation_preservation.py"

python3 -m venv "$APP/venv"
"$APP/venv/bin/python" -m pip install --no-input --disable-pip-version-check \
  ctranslate2==4.6.0 transformers==4.47.1 sentencepiece==0.2.0 protobuf==5.29.5
"$APP/venv/bin/python" -m pip freeze > "$APP/packages.lock"
chown root:root "$APP/packages.lock"
chmod 0444 "$APP/packages.lock"
# Keep dependencies root-owned and read/execute-only for the service group.
chgrp -hR "$GROUP" "$APP/venv"
chmod -R g+rX,go-w,o-rwx "$APP/venv"
runuser -u "$USER" -g "$GROUP" -- test -x "$APP/venv/bin/python"
for file in config.json model.bin spiece.model model-source.json; do
  runuser -u "$USER" -g "$GROUP" -- test -r "$MODEL/$file"
done

install -d -o root -g root -m 0755 "$DATA"
install -d -o "$USER" -g "$GROUP" -m 0750 "$CACHE" "$CACHE/hub"
if [[ ! -e "$KEY" ]]; then
  tmp="$(mktemp /run/onsite-madlad-key.XXXXXX)"
  openssl rand -hex 32 > "$tmp"
  install -o root -g "$GROUP" -m 0440 "$tmp" "$KEY"
  rm -f "$tmp"
else
  [[ "$(stat -c '%u:%g:%a' "$KEY")" == "0:$(getent group "$GROUP" | cut -d: -f3):440" ]] || {
    echo "Existing HMAC key ownership/mode is unsafe"; exit 2;
  }
fi
install -o root -g root -m 0644 "$SOURCE_ROOT/deployment/vps/brebo-office-test-onsite-translation.service" "$UNIT"
systemctl daemon-reload
systemctl enable --now brebo-office-test-onsite-translation.service
for attempt in {1..60}; do
  if [[ -S /run/brebo-office-test-onsite-translation/engine.sock ]]; then
    echo "LOCAL_MADLAD_SOCKET=READY"
    exit 0
  fi
  if ! systemctl is-active --quiet brebo-office-test-onsite-translation.service; then
    journalctl -u brebo-office-test-onsite-translation.service -n 60 --no-pager
    exit 1
  fi
  sleep 2
done
journalctl -u brebo-office-test-onsite-translation.service -n 60 --no-pager
echo "Timed out waiting for MADLAD socket" >&2
exit 1
