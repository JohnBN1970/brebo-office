#!/usr/bin/env bash
# Deploy an immutable Office-test VPS release as brebo-deploy; no root required.
set -euo pipefail
SHA="${1:?Expected 40-character commit SHA}"
[[ "$SHA" =~ ^[a-f0-9]{40}$ ]] || exit 2
BASE=/srv/brebo/office-test
REPO="$BASE/shared/source-cache/repo"
RELEASE="$BASE/releases/$SHA"
gateway_files=(Contract/SmtpTransportInterface.php Contract/StdinCommandRunnerInterface.php
  Infrastructure/NativeStdinCommandRunner.php Infrastructure/PostfixSendmailTransport.php
  Infrastructure/QuotationPdfMimeMessage.php)
# BEGIN VPS_ARCHIVE_WORKER_PACKAGE
# Exact allowlist, outside public/, never a copy of the complete source cache.
archive_worker_files=(
  import_access_archive.py import_access_preview.py
  import_project_archive_inventory.py import_project_document_evidence.py
  prepare_archive_project_documents.py process_uploaded_archive.py
  process_uploaded_archive.php
  import_access_financial_review.py import_access_revision_review.py
  import_access_native_candidate.py import_access_commercial_review.py
  import_access_structure_review.py review_native_calc_candidate.php
  review_uploaded_calc.py
)
verify_archive_worker_package() (
  local target="$1/runtime/archive-worker" file expected actual
  test -d "$1/runtime" && test ! -L "$1/runtime" || return 1
  test -d "$target" && test ! -L "$target" || return 1
  shopt -s dotglob nullglob
  local entries=("$target"/*)
  [[ "${#entries[@]}" -eq "${#archive_worker_files[@]}" ]] || return 1
  for file in "${archive_worker_files[@]}"; do
    test -s "$target/$file" && test -f "$target/$file" && test ! -L "$target/$file" || return 1
    expected="$(git -C "$REPO" rev-parse --verify "$SHA:scripts/calc/$file")" || return 1
    actual="$(git -C "$REPO" hash-object --no-filters "$target/$file")" || return 1
    [[ "$expected" = "$actual" ]] || return 1
  done
  php -l "$target/process_uploaded_archive.php" >/dev/null || return 1
  php -l "$target/review_native_calc_candidate.php" >/dev/null || return 1
)
install_archive_worker_package() {
  local target="$1/runtime/archive-worker"
  test ! -L "$1/runtime" || return 1
  mkdir -p "$1/runtime" || return 1
  mkdir "$target" || return 1
  git -C "$REPO" archive "$SHA:scripts/calc" "${archive_worker_files[@]}" | tar -x -C "$target" || return 1
  verify_archive_worker_package "$1"
}
# END VPS_ARCHIVE_WORKER_PACKAGE
cd /tmp
test "$(id -un)" = brebo-deploy
test -d "$REPO/.git"
git -C "$REPO" fetch --no-tags origin develop
git -C "$REPO" cat-file -e "$SHA^{commit}"
# BEGIN VPS_REF_GUARD
# Preserve the immutable release SHA, but do not fail an older queued run when
# develop advanced. The newer develop push owns the next VPS deployment.
CURRENT_DEVELOP="$(git -C "$REPO" rev-parse origin/develop)"
if [[ "$CURRENT_DEVELOP" != "$SHA" ]]; then
  if git -C "$REPO" merge-base --is-ancestor "$SHA" "$CURRENT_DEVELOP"; then
    echo "VPS_RELEASE_SUPERSEDED=$SHA CURRENT_DEVELOP=$CURRENT_DEVELOP"
    exit 0
  fi
  echo "VPS_RELEASE_REF_DIVERGED" >&2
  exit 1
fi
# END VPS_REF_GUARD
if [ ! -d "$RELEASE" ]; then
  STAGING="$(mktemp -d "$BASE/releases/.staging-XXXXXXXX")"
  trap 'rm -rf -- "$STAGING"' EXIT
  git -C "$REPO" archive "$SHA:office-independent" | tar -x -C "$STAGING"
  mkdir -p "$STAGING/packages/brebo-finance-core"
  git -C "$REPO" archive "$SHA:packages/brebo-finance-core" | tar -x -C "$STAGING/packages/brebo-finance-core"
  test -f "$STAGING/packages/brebo-finance-core/bootstrap.php"
  mkdir -p "$STAGING/packages/brebo-mail-core"
  git -C "$REPO" archive "$SHA:packages/brebo-mail-core" | tar -x -C "$STAGING/packages/brebo-mail-core"
  for file in Contract/GatewayHttpClientInterface.php Contract/MailGatewayInterface.php Domain/GatewayRequestSignature.php Infrastructure/HttpMailGateway.php; do
    php -l "$STAGING/packages/brebo-mail-core/src/$file"
  done
  gateway="$STAGING/packages/brebo-mail-gateway/src"
  mkdir -p "$gateway"
  git -C "$REPO" archive "$SHA:packages/brebo-mail-gateway/src" "${gateway_files[@]}" | tar -x -C "$gateway"
  for file in "${gateway_files[@]}"; do
    php -l "$gateway/$file"
  done
  install_archive_worker_package "$STAGING"
  test -f "$STAGING/public/index.php"
  test -f "$STAGING/public/office-login.php"
  php -l "$STAGING/public/index.php"
  php -l "$STAGING/public/office-login.php"
  printf '%s\n' "$SHA" > "$STAGING/.office-source-sha"
  chmod 755 "$STAGING" "$STAGING/public"
  find "$STAGING" -type d -exec chmod 755 {} +
  mv "$STAGING" "$RELEASE"
  STAGING=''
fi
test "$(cat "$RELEASE/.office-source-sha")" = "$SHA"
test -r "$RELEASE/public/index.php"
for file in Contract/GatewayHttpClientInterface.php Contract/MailGatewayInterface.php Domain/GatewayRequestSignature.php Infrastructure/HttpMailGateway.php; do
  test -r "$RELEASE/packages/brebo-mail-core/src/$file"
done
for file in "${gateway_files[@]}"; do
  test -r "$RELEASE/packages/brebo-mail-gateway/src/$file"
done
# This unprivileged source deploy does not install database schemas. Keep the
# maintenance storage on the existing, separately authorized migration path.
for file in public/office-maintenance.php src/Maintenance/OfficeMaintenanceSchema.php; do
  test -r "$RELEASE/$file"
  php -l "$RELEASE/$file" > /dev/null
done
# Validate again on retry of the same immutable release. Never repair it
# in place or execute unverified worker code.
if ! verify_archive_worker_package "$RELEASE"; then
  echo 'VPS_ARCHIVE_WORKER_RELEASE_FILES=INVALID' >&2
  exit 1
fi
echo 'VPS_ARCHIVE_WORKER_RELEASE_FILES=PASS'
echo 'VPS_MAINTENANCE_RELEASE_FILES=PASS'
echo 'VPS_MAINTENANCE_SCHEMA_AND_AUTHENTICATED_ACCEPTANCE=NOT_VERIFIED_BY_DEPLOY'
PREVIOUS="$(readlink -f "$BASE/current")"
case "$PREVIOUS" in "$BASE"/releases/*) ;; *) echo 'Unsafe active release'; exit 1;; esac
test -d "$PREVIOUS"
test ! -e "$BASE/current.next"
ln -s "$RELEASE" "$BASE/current.next"
mv -Tf "$BASE/current.next" "$BASE/current"
rollback() {
  echo 'Release health check failed; rolling back' >&2
  ln -s "$PREVIOUS" "$BASE/current.rollback"
  mv -Tf "$BASE/current.rollback" "$BASE/current"
}
trap rollback ERR
# 503 is permitted while the fail-closed router is intentionally disabled.
status="$(curl -ksS --max-time 12 --resolve office-test.brebobv.nl:443:127.0.0.1 -o /dev/null -w '%{http_code}' https://office-test.brebobv.nl/)"
case "$status" in 200|302|303|503) ;; *) echo "Unexpected HTTP $status"; false;; esac
# Verify actual stylesheet responses before accepting an enabled release.
if [[ "$status" != 503 ]]; then
  for asset in office-navigation.css office-theme.css office-dashboard.css office-finance-dashboard.css office-finance.css office-finance-center.css office-buildings.css office-home.css office-forms.css office-project.css office-documents.css office-marketing.css office-sales.css office-crm-shared-board.css office-calculation.css report-studio.css office-maintenance.css; do
    body="$(mktemp)"
    response="$(curl -ksS --max-time 12 --resolve office-test.brebobv.nl:443:127.0.0.1 -o "$body" -w '%{http_code} %{content_type}' "https://office-test.brebobv.nl/office-test/assets/$asset")"
    if [[ "$response" != "200 text/css"* ]] || [[ ! -s "$body" ]]; then
      rm -f "$body"
      echo "CSS_ASSET_FAILED=$asset HTTP=$response" >&2
      false
    fi
    rm -f "$body"
    echo "CSS_ASSET_PASS=$asset"
  done
  for asset in office-calc-workbench.js office-calc-grid.js office-marketing-editor.js office-building-header-map.js; do
    body="$(mktemp)"
    response="$(curl -ksS --max-time 12 --resolve office-test.brebobv.nl:443:127.0.0.1 -o "$body" -w '%{http_code} %{content_type}' "https://office-test.brebobv.nl/office-test/assets/$asset")"
    if [[ "$response" != "200 application/javascript"* ]] || [[ ! -s "$body" ]]; then
      rm -f "$body"
      echo "CALC_SCRIPT_ASSET_FAILED=$asset HTTP=$response" >&2
      false
    fi
    rm -f "$body"
    echo "CALC_SCRIPT_ASSET_PASS=$asset"
  done
fi
test "$(readlink -f "$BASE/current")" = "$RELEASE"
trap - ERR
printf 'VPS_RELEASE_DEPLOYED=%s HTTP=%s\n' "$SHA" "$status"
