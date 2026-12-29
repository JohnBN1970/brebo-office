#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."

# Existing HTTP fixture enforces loopback, calc_workbench_ci and an empty schema.
# No database is dropped, no remote workflow is started, no deployment is made.
: "${OFFICE_CALC_CI_DSN:?Set the disposable loopback calc_workbench_ci DSN}"
php_bin="${PHP_BIN:-php}"
"$php_bin" -l scripts/ci/lib/calc_http_diagnostics.php
"$php_bin" -l scripts/ci/test_calc_workbench_http.php
"$php_bin" scripts/ci/test_calc_http_diagnostics.php
"$php_bin" scripts/ci/test_calc_workbench_http.php
