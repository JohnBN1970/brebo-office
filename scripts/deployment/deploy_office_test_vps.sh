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
