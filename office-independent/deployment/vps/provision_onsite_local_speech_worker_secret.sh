#!/usr/bin/env bash
# Copy the local engine HMAC key into the existing Office-test worker env.
# The local speech feature remains explicitly disabled; no restart or flag activation.
set -euo pipefail
umask 077
[[ "$(id -u)" -eq 0 ]] || { echo "Run as root"; exit 2; }

ENGINE_ENV=/etc/brebo/office-test-onsite-local-speech.env
WORKER_ENV=/etc/brebo/office-test-onsite-language.env
[[ -s "$ENGINE_ENV" && -s "$WORKER_ENV" ]] || {
  echo "Both existing Office-test environment files are required"; exit 2;
}

secret_count="$(grep -c '^ONSITE_LOCAL_SPEECH_HMAC_SECRET=' "$ENGINE_ENV" || true)"
[[ "$secret_count" -eq 1 ]] || { echo "Engine HMAC key must occur exactly once"; exit 2; }
SECRET="$(sed -n 's/^ONSITE_LOCAL_SPEECH_HMAC_SECRET=//p' "$ENGINE_ENV")"
[[ "$SECRET" =~ ^[a-f0-9]{64}$ ]] || { echo "Engine HMAC key is invalid"; exit 2; }

secret_count="$(grep -c '^OFFICE_TEST_ONSITE_LOCAL_SPEECH_HMAC_SECRET=' "$WORKER_ENV" || true)"
flag_count="$(grep -c '^OFFICE_TEST_ONSITE_LOCAL_SPEECH_ENABLED=' "$WORKER_ENV" || true)"
[[ "$secret_count" -le 1 && "$flag_count" -le 1 ]] || {
  echo "Duplicate worker local-speech settings; refusing mutation"; exit 2;
}
if [[ "$secret_count" -eq 1 ]]; then
  existing="$(sed -n 's/^OFFICE_TEST_ONSITE_LOCAL_SPEECH_HMAC_SECRET=//p' "$WORKER_ENV")"
  [[ "$existing" == "$SECRET" ]] || { echo "Worker already has a different local speech key"; exit 2; }
fi
if [[ "$flag_count" -eq 1 ]]; then
  existing="$(sed -n 's/^OFFICE_TEST_ONSITE_LOCAL_SPEECH_ENABLED=//p' "$WORKER_ENV")"
  [[ "$existing" == "disabled" ]] || { echo "Local speech flag is not disabled; refusing mutation"; exit 2; }
fi

TMP="$(mktemp /etc/brebo/office-test-onsite-language.env.XXXXXX)"
trap 'rm -f "$TMP"' EXIT
cat "$WORKER_ENV" > "$TMP"
if [[ "$secret_count" -eq 0 ]]; then
  printf '\nOFFICE_TEST_ONSITE_LOCAL_SPEECH_HMAC_SECRET=%s\n' "$SECRET" >> "$TMP"
fi
if [[ "$flag_count" -eq 0 ]]; then
  printf 'OFFICE_TEST_ONSITE_LOCAL_SPEECH_ENABLED=disabled\n' >> "$TMP"
fi
chown root:root "$TMP"
chmod 0600 "$TMP"
mv -f "$TMP" "$WORKER_ENV"
trap - EXIT

echo "WORKER_HMAC_PROVISIONED=YES"
echo "LOCAL_SPEECH_FLAG=DISABLED"
echo "WORKER_RESTART=NOT_PERFORMED"
echo "PRIVACY_FLAGS=UNCHANGED"
