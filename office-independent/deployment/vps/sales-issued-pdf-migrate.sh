#!/usr/bin/env bash
# Install only the registered Office-test sales PDF archive. Never changes FPM flags.
set -euo pipefail
umask 077

deny() { printf 'SALES_PDF_VPS=BLOCKED %s\n' "$1" >&2; exit 2; }
[[ $EUID -eq 0 ]] || deny ROOT_REQUIRED
mode="${1:-}"
release_sha="${2:-}"
case "$mode" in
  --plan|--verify) [[ $# -eq 2 ]] || deny INVALID_ARGUMENTS ;;
  --apply) [[ $# -eq 3 && $3 == CONFIRM-OFFICE-TEST-SALES-PDF ]] || deny APPLY_CONFIRMATION_REQUIRED ;;
  *) deny INVALID_MODE ;;
esac
[[ "$release_sha" =~ ^[a-f0-9]{40}$ ]] || deny INVALID_RELEASE_SHA

trusted_dir=/usr/local/sbin
installer="$trusted_dir/office-test-sales-issued-pdf-migrate.sh"
preflight="$trusted_dir/office-test-sales-finance-preflight.sql"
archive_sql="$trusted_dir/office-test-sales-issued-pdf.sql"
trusted_file() {
  [[ -f "$1" && ! -L "$1" && $(stat -c '%u:%a' "$1") == "$2" ]] || deny UNSAFE_REVIEWED_FILE
}
[[ $(realpath -- "$0") == "$installer" ]] || deny ROOT_OWNED_INSTALLER_REQUIRED
trusted_file "$installer" 0:700
trusted_file "$preflight" 0:600
trusted_file "$archive_sql" 0:600
preflight_sha=cf416ef2acbb9215b42926e3d1d1ed4c5890b0fe94b027f1bf9c43264b3da80d
archive_sha=f74af73355a2fd6781b02e4dacb26fb7fcc28e33b204d88ed53cadac681f6ee0
printf '%s  %s\n%s  %s\n' "$preflight_sha" "$preflight" "$archive_sha" "$archive_sql" |
  sha256sum --status -c - || deny REVIEWED_SQL_CHANGED
active_release="/srv/brebo/office-test/releases/$release_sha"
check_active_release() {
  [[ $(readlink -f -- /srv/brebo/office-test/current) == "$active_release" ]] ||
    deny ACTIVE_RELEASE_CHANGED
  [[ $(cat -- "$active_release/.office-source-sha") == "$release_sha" ]] ||
    deny RELEASE_MARKER_MISMATCH
}
check_active_release

db=(/usr/bin/mariadb --no-defaults --protocol=socket --user=root --database=brebo_office_test
  --batch --skip-column-names --skip-reconnect)
# Hash exactly the canonical DDL used by the registered shared-hosting migration.
ddl=$(sed '$s/;$//' "$archive_sql")
checksum=$(printf '%s' "$ddl" | sha256sum | cut -d ' ' -f 1)
archive_state() {
  local required schema previous
  required=$("${db[@]}" -e "
    SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA=DATABASE() AND DATABASE()='brebo_office_test' AND TABLE_TYPE='BASE TABLE'
      AND TABLE_NAME IN ('office_development_migrations','office_finance_sales_invoice',
        'office_finance_sales_delivery','office_finance_sales_audit','office_finance_sales_context',
        'office_finance_sales_receipt')") || return 1
  [[ "$required" == 6 ]] || return 1
  schema=$("${db[@]}" < "$preflight" | tail -n 1) || return 1
  previous=$("${db[@]}" -e "SELECT checksum FROM office_development_migrations
    WHERE migration_id='sales-issued-pdf-v1'") || return 1
  case "$schema:$previous" in
    MISSING:) printf 'PENDING\n' ;;
    "PASS:$checksum") printf 'VERIFIED\n' ;;
    *) return 1 ;;
  esac
}
state=$(archive_state) || deny SCHEMA_OR_LEDGER_REVIEW_REQUIRED
printf 'SALES_PDF_RELEASE=%s\nSALES_PDF_SCHEMA=%s\n' "$release_sha" "$state"
case "$mode:$state" in
  --plan:*) exit 0 ;;
  --verify:VERIFIED|--apply:VERIFIED) exit 0 ;;
  --verify:*) deny SCHEMA_NOT_INSTALLED ;;
esac

backup_dir=/var/backups/brebo-office-test
[[ ! -L "$backup_dir" ]] || deny UNSAFE_BACKUP_DIRECTORY
if [[ ! -d "$backup_dir" ]]; then install -d -m 0700 -- "$backup_dir"; fi
[[ $(stat -c '%u:%a' "$backup_dir") == 0:700 ]] || deny UNSAFE_BACKUP_DIRECTORY
lock="$backup_dir/.sales-issued-pdf-migrate.lock"
[[ ! -L "$lock" ]] || deny UNSAFE_MIGRATION_LOCK
exec 8>"$lock"
flock -n 8 || deny MIGRATION_LOCK_UNAVAILABLE
check_active_release
state=$(archive_state) || deny SCHEMA_CHANGED
[[ "$state" == PENDING ]] || deny SCHEMA_CHANGED
backup=$(mktemp "$backup_dir/.sales-issued-pdf-XXXXXXXX.sql.gz")
trap '[[ -z "$backup" ]] || rm -f -- "$backup"' EXIT
/usr/bin/mariadb-dump --no-defaults --protocol=socket --user=root \
  --single-transaction --quick --skip-lock-tables --no-tablespaces brebo_office_test |
  /usr/bin/gzip -9 > "$backup" || deny BACKUP_FAILED
[[ $(stat -c %s "$backup") -ge 128 ]] && /usr/bin/gzip -t -- "$backup" || deny BACKUP_INVALID
final_backup="$backup_dir/sales-issued-pdf-$(date -u +%Y%m%dT%H%M%SZ)-$release_sha.sql.gz"
[[ ! -e "$final_backup" ]] || deny BACKUP_ALREADY_EXISTS
ln -- "$backup" "$final_backup" || deny BACKUP_FINALIZE_FAILED
printf 'SALES_PDF_BACKUP_SHA256=%s\n' "$(sha256sum -- "$final_backup" | cut -d ' ' -f 1)"
check_active_release
state=$(archive_state) || deny SCHEMA_CHANGED
[[ "$state" == PENDING ]] || deny SCHEMA_CHANGED
# Use a strict CREATE here so a concurrent, unregistered table cannot be adopted.
sed '1s/^CREATE TABLE IF NOT EXISTS /CREATE TABLE /' "$archive_sql" |
  "${db[@]}" || deny CREATE_FAILED
schema=$("${db[@]}" < "$preflight" | tail -n 1) || deny VERIFY_FAILED
[[ "$schema" == PASS ]] || deny SCHEMA_UNVERIFIED
"${db[@]}" -e "INSERT INTO office_development_migrations (migration_id, checksum)
  VALUES ('sales-issued-pdf-v1', '$checksum')" || deny LEDGER_WRITE_FAILED
[[ $(archive_state) == VERIFIED ]] || deny POST_INSTALL_UNVERIFIED
printf 'SALES_PDF_SCHEMA=VERIFIED\n'
