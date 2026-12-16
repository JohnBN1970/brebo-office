#!/usr/bin/env bash
# Install fail-closed Engineering Office-test helpers. Run manually as root on the test VPS.
# This installs NO database changes and does NOT enable migration execution.
set -euo pipefail
[[ "${EUID}" -eq 0 ]] || { echo 'PROVISION=ROOT_REQUIRED'; exit 1; }
[[ "$(hostname -f)" != "" ]] || exit 1
test -d /srv/brebo/office-test
command -v visudo >/dev/null
command -v php >/dev/null
release="$(readlink -f /srv/brebo/office-test/current)"
[[ "$release" =~ ^/srv/brebo/office-test/releases/[a-f0-9]{40}$ ]] || exit 1
test "$(cat "$release/.office-source-sha")" = "${release##*/}" || exit 1
test -f "$release/deployment/vps/engineering-migrate.php" || exit 1
# Never run PHP or SQL from the deploy-writable release as root.
# The reviewed root-owned migration must be installed separately and pinned.
trusted=/opt/brebo-engineering
for directory in /opt "$trusted" "$trusted/bin" "$trusted/sql"; do
  test -d "$directory" && test ! -L "$directory"
  test "$(stat -c '%u' "$directory")" = 0
  mode="$(stat -c '%a' "$directory")"
  (( (8#$mode & 8#022) == 0 ))
done
migration="$trusted/bin/engineering-migrate.php"
test -f "$migration" && test ! -L "$migration"
test "$(stat -c '%u' "$migration")" = 0
mode="$(stat -c '%a' "$migration")"
(( (8#$mode & 8#022) == 0 ))
# Explicitly reviewed SHA-256 of the current root-owned PHP is required.
# No automatic copying of deploy-writable source into privileged execution.
expected_php_sha="${ENGINEERING_TRUSTED_PHP_SHA256:-}"
[[ "$expected_php_sha" =~ ^[a-f0-9]{64}$ ]] || { echo 'PROVISION=TRUSTED_PHP_SHA_REQUIRED'; exit 1; }
echo "$expected_php_sha  $migration" | sha256sum -c - >/dev/null
php -l "$migration" >/dev/null
id brebo-deploy >/dev/null
for directory in /usr /usr/local /usr/local/sbin /etc /etc/sudoers.d; do
  test ! -L "$directory"
  test "$(stat -c '%u' "$directory")" = 0
  mode="$(stat -c '%a' "$directory")"
  (( (8#$mode & 8#022) == 0 ))
done
# Validate sudoers before modifying any privileged helper.
sudoers_tmp="$(mktemp /etc/sudoers.d/.brebo-engineering.XXXXXXXX)"
trap 'rm -f "$sudoers_tmp"' EXIT
chmod 0440 "$sudoers_tmp"
cat > "$sudoers_tmp" <<'SUDOERS'
brebo-deploy ALL=(root) NOPASSWD: /usr/local/sbin/brebo-engineering-test-backup-verify "", /usr/local/sbin/brebo-engineering-test-plan "", /usr/local/sbin/brebo-engineering-test-apply ""
SUDOERS
visudo -cf "$sudoers_tmp" >/dev/null
visudo -cf /etc/sudoers >/dev/null
install -o root -g root -m 0755 /dev/null /usr/local/sbin/brebo-engineering-test-backup-verify
cat > /usr/local/sbin/brebo-engineering-test-backup-verify <<'HELPER'
#!/usr/bin/env bash
set -euo pipefail
[[ "$#" -eq 0 && "${EUID}" -eq 0 ]] || exit 2
# Deliberately fail closed until a verified, restorable backup implementation exists.
echo 'ENGINEERING_BACKUP=BLOCKED_RESTORE_VERIFICATION_NOT_IMPLEMENTED'
exit 1
HELPER
install -o root -g root -m 0755 /dev/null /usr/local/sbin/brebo-engineering-test-plan
cat > /usr/local/sbin/brebo-engineering-test-plan <<'HELPER'
#!/usr/bin/env bash
set -euo pipefail
[[ "$#" -eq 0 && "${EUID}" -eq 0 ]] || exit 2
# Only the separately reviewed, root-owned code may run as root.
trusted=/opt/brebo-engineering
for path in /opt "$trusted" "$trusted/bin" "$trusted/sql" "$trusted/bin/engineering-migrate.php"; do
  test ! -L "$path" && test "$(stat -c '%u' "$path")" = 0
  mode="$(stat -c '%a' "$path")"
  (( (8#$mode & 8#022) == 0 ))
done
exec /usr/bin/php "$trusted/bin/engineering-migrate.php" --plan
HELPER
install -o root -g root -m 0755 /dev/null /usr/local/sbin/brebo-engineering-test-apply
cat > /usr/local/sbin/brebo-engineering-test-apply <<'HELPER'
#!/usr/bin/env bash
set -euo pipefail
[[ "$#" -eq 0 && "${EUID}" -eq 0 ]] || exit 2
# No migration authorization until restore-tested backup and separate approval.
echo 'ENGINEERING_APPLY=BLOCKED_NOT_AUTHORIZED'
exit 1
HELPER
chown root:root /usr/local/sbin/brebo-engineering-test-{backup-verify,plan,apply}
chmod 0755 /usr/local/sbin/brebo-engineering-test-{backup-verify,plan,apply}
for helper in backup-verify plan apply; do
  bash -n "/usr/local/sbin/brebo-engineering-test-$helper"
done
install -o root -g root -m 0440 "$sudoers_tmp" /etc/sudoers.d/brebo-engineering-test
visudo -cf /etc/sudoers >/dev/null
echo 'ENGINEERING_HELPERS=INSTALLED_AUDIT_READY'
echo 'ENGINEERING_MIGRATION=BLOCKED_UNTIL_RESTORE_TEST_AND_APPROVAL'
