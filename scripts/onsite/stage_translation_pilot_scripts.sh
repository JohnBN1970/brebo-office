#!/usr/bin/env bash
# Stage exactly the Python files used by the isolated offline pilot.
set -euo pipefail
umask 077
[[ $# == 1 && ! -e "$1" ]] || { echo "Usage: $0 NEW_SCRIPTS_DIR" >&2; exit 2; }
source_dir="$(cd -- "$(dirname -- "$0")" && pwd -P)"
shared="$source_dir/../../office-independent/local-services/onsite_translation_preservation.py"
[[ -s "$shared" ]] || { echo "Shared translation preservation module missing" >&2; exit 2; }
install -d -m 0700 "$1"
for script in prepare_translation_benchmark.py run_madlad_local.py score_translation_benchmark.py score_fleurs_benchmark.py; do
  install -m 0400 "$source_dir/$script" "$1/$script"
done
install -m 0400 "$shared" "$1/onsite_translation_preservation.py"
chmod 0500 "$1"
