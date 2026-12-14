#!/usr/bin/env bash
# Read-only Office-test governance probe. Historical evidence is not current failure.
set -euo pipefail
export LC_ALL=C

classify_incident() {
  local incident="$1" started="$2" finished="$3"
  local before after mtime size record utc status
  local pattern='^OFFICE_GOVERNANCE_FAILURE incident=[a-f0-9]{16} module=quality class=[A-Za-z0-9_]+ code=[A-Za-z0-9]* file=[A-Za-z0-9_.-]+ line=[0-9]+$'
  if [[ -L "$incident" ]]; then
    echo GOVERNANCE_INCIDENT_STATUS=INVALID
    return
  fi
  if [[ ! -f "$incident" || ! -r "$incident" ]]; then
    echo GOVERNANCE_INCIDENT_STATUS=NOT_AVAILABLE
    return
  fi
  if ! before=$(stat -c '%d:%i:%s:%y:%z' -- "$incident") ||
     ! size=$(stat -c '%s' -- "$incident") ||
     ! mtime=$(stat -c '%Y' -- "$incident"); then
    echo GOVERNANCE_INCIDENT_STATUS=SNAPSHOT_UNAVAILABLE
    return
  fi
  if [[ ! "$size" =~ ^[0-9]+$ || ! "$mtime" =~ ^[0-9]+$ ]] ||
     (( size < 1 || size > 512 )); then
    echo GOVERNANCE_INCIDENT_STATUS=INVALID
    return
  fi
  if ! record=$(head -c 513 -- "$incident") ||
     ! after=$(stat -c '%d:%i:%s:%y:%z' -- "$incident"); then
    echo GOVERNANCE_INCIDENT_STATUS=SNAPSHOT_UNAVAILABLE
    return
  fi
  if [[ -L "$incident" || "$before" != "$after" ]]; then
    echo GOVERNANCE_INCIDENT_STATUS=SNAPSHOT_CHANGED
    return
  fi
  if [[ ! "$record" =~ $pattern ]]; then
    echo GOVERNANCE_INCIDENT_STATUS=INVALID
    return
  fi
  if ! utc=$(date -u -d "@$mtime" '+%Y-%m-%dT%H:%M:%SZ'); then
    echo GOVERNANCE_INCIDENT_STATUS=INVALID
    return
  fi
  if (( finished < started || mtime > finished )); then
    status=TIMESTAMP_OUTSIDE_WINDOW
  elif (( mtime < started )); then
    status=HISTORICAL
  else
    # Second-level boundary is deliberately conservative; this does not
    # establish that the anonymous probe caused the incident.
    status=OBSERVED_IN_PROBE_WINDOW
  fi
  printf 'GOVERNANCE_INCIDENT_STATUS=%s\nGOVERNANCE_INCIDENT_UTC=%s\nGOVERNANCE_INCIDENT_DETAIL=%s\n' "$status" "$utc" "$record"
}

self_test() {
  local dir incident fixture out
  dir=$(mktemp -d)
  trap 'rm -rf -- "$dir"' EXIT
  incident="$dir/incident"
  fixture='OFFICE_GOVERNANCE_FAILURE incident=6e7cb66c6974ada9 module=quality class=PDOException code=42S02 file=PdoOfficeGovernanceStore.php line=19'
  [[ "$(classify_incident "$incident" 200 300)" == GOVERNANCE_INCIDENT_STATUS=NOT_AVAILABLE ]]
  printf '%s\n' "$fixture" > "$incident"
  touch -d @100 "$incident"
  out=$(classify_incident "$incident" 200 300)
  grep -Fxq GOVERNANCE_INCIDENT_STATUS=HISTORICAL <<< "$out"
  grep -Fxq GOVERNANCE_INCIDENT_UTC=1970-01-01T00:01:40Z <<< "$out"
  grep -Fxq "GOVERNANCE_INCIDENT_DETAIL=$fixture" <<< "$out"
  [[ "$(cat "$incident")" == "$fixture" && "$(stat -c %Y "$incident")" == 100 ]]
  for when in 200 250 300; do
    touch -d "@$when" "$incident"
    grep -Fxq GOVERNANCE_INCIDENT_STATUS=OBSERVED_IN_PROBE_WINDOW <<< "$(classify_incident "$incident" 200 300)"
  done
  touch -d @301 "$incident"
  grep -Fxq GOVERNANCE_INCIDENT_STATUS=TIMESTAMP_OUTSIDE_WINDOW <<< "$(classify_incident "$incident" 200 300)"
  printf '%s\n' 'private arbitrary text must never be emitted' > "$incident"
  [[ "$(classify_incident "$incident" 200 300)" == GOVERNANCE_INCIDENT_STATUS=INVALID ]]
  printf '%0513d' 0 > "$incident"
  [[ "$(classify_incident "$incident" 200 300)" == GOVERNANCE_INCIDENT_STATUS=INVALID ]]
  ln -s "$incident" "$dir/link"
  [[ "$(classify_incident "$dir/link" 200 300)" == GOVERNANCE_INCIDENT_STATUS=INVALID ]]
  rm -rf -- "$dir"
  trap - EXIT
  echo GOVERNANCE_INCIDENT_FRESHNESS_SELF_TEST=PASS
}

if [[ "$#" == 1 && "$1" == --self-test ]]; then
  self_test
  exit
fi
[[ "$#" == 0 ]]
[[ "$(id -un)" == brebo-deploy ]]
root=/srv/brebo/office-test
release=$(readlink -f "$root/current")
[[ "$release" =~ ^/srv/brebo/office-test/releases/[a-f0-9]{40}$ ]]
echo "ACTIVE_RELEASE=${release##*/}"
php -l "$release/public/office-governance.php"
grep -Fq OFFICE_GOVERNANCE_FAILURE "$release/public/office-governance.php" && echo GOVERNANCE_DIAGNOSTICS=READY || echo GOVERNANCE_DIAGNOSTICS=MISSING
if test -w /srv/brebo/private/office-test-documents; then echo DOCUMENT_STORAGE=WRITABLE; else echo DOCUMENT_STORAGE=NOT_WRITABLE; fi
started=$(date +%s)
echo "GOVERNANCE_PROBE_STARTED_UTC=$(date -u -d "@$started" '+%Y-%m-%dT%H:%M:%SZ')"
if http=$(curl --max-time 15 -sS -o /dev/null -w '%{http_code}' https://office-test.brebobv.nl/office-test/kwaliteit); then
  [[ "$http" =~ ^[0-9]{3}$ ]] || http=UNKNOWN
  echo "QUALITY_HTTP=$http"
else
  echo QUALITY_HTTP=TRANSPORT_FAILED
fi
if test -x /usr/bin/pdftoppm && test -x /usr/bin/timeout && test -x /usr/bin/prlimit; then
  echo RESTPOINT_PDF_RENDER_TOOLS=AVAILABLE
else
  echo RESTPOINT_PDF_RENDER_TOOLS=MISSING
fi
echo QUALITY_AUTHENTICATED_ACCEPTANCE=NOT_VERIFIED_BY_PROBE
finished=$(date +%s)
classify_incident /srv/brebo/private/office-test-documents/.governance-latest-incident "$started" "$finished"
# The bounded safe log fragments do not carry a trusted incident timestamp.
# Keep them explicitly unclassified instead of presenting them as fresh errors.
found=0
for log in /var/log/nginx/*error*.log; do
  if test -r "$log"; then
    found=1
    grep -Eo 'OFFICE_GOVERNANCE_FAILURE incident=[a-f0-9]{16} module=quality class=[A-Za-z0-9_\\]+ code=[A-Za-z0-9]+ file=[A-Za-z0-9_.-]+ line=[0-9]+' "$log" | tail -10 | sed 's/^/GOVERNANCE_LOG_HISTORY_UNDATED=/' || true
  fi
done
echo "READABLE_ERROR_LOGS=$found"
