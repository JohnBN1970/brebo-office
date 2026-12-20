#!/usr/bin/env bash
# Offline-only model comparison. Downloads public weights and public FLEURS
# fixtures; never loads the Office environment or calls a paid inference API.
set -euo pipefail
umask 077

if [[ $# != 3 ]]; then
  echo "Usage: $0 SYNTHETIC_DATA NEW_OUTPUT_DIR FLEURS_DATA_OR_DASH" >&2
  exit 2
fi
SCRIPTS="$(cd -- "$(dirname -- "$0")" && pwd -P)"
SYNTH="$(realpath -e -- "$1")"
OUT="$(realpath -m -- "$2")"
HUMAN="$3"
if [[ "$HUMAN" != "-" ]]; then HUMAN="$(realpath -e -- "$HUMAN")"; fi
[[ -s "$SYNTH/manifest.json" && ! -e "$OUT" && -d "$(dirname -- "$OUT")" ]]
for bin in python3 curl ffmpeg systemd-run; do command -v "$bin" >/dev/null; done
[[ "$(nproc)" -ge 2 ]] || { echo "BLOCKED: at least two CPU threads required"; exit 3; }
RAM="$(awk '/^MemAvailable:/ {print $2}' /proc/meminfo)"
DISK="$(df -Pk -- "$(dirname -- "$OUT")" | awk 'END {print $4}')"
echo "PREFLIGHT CPU=$(nproc) AVAILABLE_RAM_KIB=$RAM FREE_DISK_KIB=$DISK"
# Deliberately conservative initial safeguards for the shared Office-test VPS.
# Do not weaken them without a measured capacity review.
[[ "$RAM" -ge 7340032 && "$DISK" -ge 15728640 ]] || {
  echo "BLOCKED: require 7 GiB currently available RAM and 15 GiB free disk"
  exit 3
}

python3 - "$SYNTH" "$HUMAN" <<'PY'
import json
import sys
from collections import Counter
from pathlib import Path
languages = {"nl", "pl", "uk", "cs", "ro", "tr", "en"}
synthetic = json.loads((Path(sys.argv[1]) / "manifest.json").read_text())
if not synthetic or not all(r.get("synthetic") is True for r in synthetic):
    raise SystemExit("Synthetic fixture provenance missing")
if set(r["language"] for r in synthetic) != languages:
    raise SystemExit("Synthetic benchmark must cover all seven languages")
if sys.argv[2] != "-":
    human = json.loads((Path(sys.argv[2]) / "manifest.json").read_text())
    if not human or not all(r.get("source") == "https://huggingface.co/datasets/google/fleurs"
                           and r.get("license") == "CC BY 4.0" for r in human):
        raise SystemExit("Public FLEURS fixture provenance missing")
    counts = Counter(r["language"] for r in human)
    if set(counts) != languages or any(count < 10 for count in counts.values()):
        raise SystemExit("FLEURS pilot needs at least ten recordings per language")
PY

mkdir -- "$OUT"
echo "BENCHMARK_DIR=$OUT"
# All CPU-heavy work is contained in a transient systemd unit. No system
# packages, persistent services, firewall changes or live Office writes.
systemd-run --wait --pipe --collect \
  -p CPUQuota=100% -p MemoryHigh=4G -p MemoryMax=5G -p MemorySwapMax=0 \
  -p Nice=15 -p IOWeight=20 -p TasksMax=128 \
  -p NoNewPrivileges=yes -p CapabilityBoundingSet= -p ProtectSystem=strict \
  -p ProtectHome=yes -p PrivateDevices=yes -p RestrictSUIDSGID=yes \
  -p 'InaccessiblePaths=-/etc/brebo -/srv/brebo' -p "ReadWritePaths=$OUT" \
  -p RuntimeMaxSec=5400 \
  /bin/bash -s -- "$SCRIPTS" "$SYNTH" "$OUT" "$HUMAN" <<'RUN'
set -euo pipefail
umask 077
SCRIPTS="$1"; SYNTH="$2"; OUT="$3"; HUMAN="$4"
mkdir -p "$OUT/tmp" "$OUT/cache"
export TMPDIR="$OUT/tmp" XDG_CACHE_HOME="$OUT/cache" PIP_CACHE_DIR="$OUT/pip-cache"
export HF_HOME="$OUT/hf-cache" HF_HUB_DISABLE_IMPLICIT_TOKEN=1 HF_HUB_DISABLE_TELEMETRY=1
export PYTHONNOUSERSITE=1 OMP_NUM_THREADS=2 OPENBLAS_NUM_THREADS=2 MKL_NUM_THREADS=2
python3 -m venv "$OUT/venv"
PY="$OUT/venv/bin/python"
"$PY" -m pip install --no-input --disable-pip-version-check faster-whisper==1.2.1
"$PY" -m pip freeze > "$OUT/packages.txt"

if [[ "$HUMAN" == "-" ]]; then
  HUMAN="$OUT/fleurs-70"
  "$PY" "$SCRIPTS/prepare_fleurs_benchmark.py" \
    --output "$HUMAN" --cache "$OUT/fleurs-cache" --count 10
fi

for LABEL in turbo large-v3; do
  case "$LABEL" in
    turbo) REPO=dropbox-dash/faster-whisper-large-v3-turbo ;;
    large-v3) REPO=Systran/faster-whisper-large-v3 ;;
  esac
  MODEL="$OUT/models/$LABEL"
  "$PY" - "$REPO" "$MODEL" <<'PY'
import json
import re
import sys
from pathlib import Path
from huggingface_hub import HfApi, snapshot_download

repo, dest = sys.argv[1], Path(sys.argv[2])
revision = HfApi().model_info(repo, token=False).sha
if not revision or not re.fullmatch(r"[a-f0-9]{40}", revision):
    raise SystemExit("No immutable model revision")
snapshot_download(repo_id=repo, revision=revision, local_dir=str(dest), token=False,
                  allow_patterns=["config.json", "model.bin", "tokenizer.json",
                                  "preprocessor_config.json", "vocabulary.*", "README.md", "LICENSE*"],
                  max_workers=2)
(dest / "model-source.json").write_text(json.dumps(
    {"repo": repo, "revision": revision}, indent=2))
print(f"MODEL_READY={repo}@{revision}", flush=True)
PY

  # No model or audio network access during inference.
  HF_HUB_OFFLINE=1 "$PY" "$SCRIPTS/run_fleurs_local.py" "$SYNTH" "$MODEL" \
    "$OUT/$LABEL-synthetic.jsonl" --workers 1 --cpu-threads 2 --beam-size 5 \
    --summary "$OUT/$LABEL-synthetic-summary.json"
  HF_HUB_OFFLINE=1 "$PY" "$SCRIPTS/run_fleurs_local.py" "$HUMAN" "$MODEL" \
    "$OUT/$LABEL-fleurs.jsonl" --workers 1 --cpu-threads 2 --beam-size 5 \
    --per-language 10 --selected-manifest "$OUT/$LABEL-fleurs-manifest.json" \
    --summary "$OUT/$LABEL-fleurs-summary.json"
done
cmp "$OUT/turbo-fleurs-manifest.json" "$OUT/large-v3-fleurs-manifest.json"
echo "PILOT_COMPLETED=$OUT"
RUN
