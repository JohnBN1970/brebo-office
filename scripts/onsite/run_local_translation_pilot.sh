#!/usr/bin/env bash
# Offline local translation pilot. Public model/dataset download only;
# inference is local and no paid API or Office runtime is contacted.
set -euo pipefail
umask 077

if [[ $# != 2 ]]; then
  echo "Usage: $0 FLEURS_DATA_DIR NEW_OUTPUT_DIR" >&2
  exit 2
fi
SCRIPTS="$(cd -- "$(dirname -- "$0")" && pwd -P)"
[[ -s "$SCRIPTS/../../office-independent/local-services/onsite_translation_preservation.py" ]] || { echo "Shared translation preservation module missing" >&2; exit 2; }
FLEURS="$(realpath -e -- "$1")"
OUT="$(realpath -m -- "$2")"
[[ -s "$FLEURS/manifest.json" && ! -L "$FLEURS/manifest.json" && ! -e "$OUT" && -d "$(dirname -- "$OUT")" ]]
for bin in python3 systemd-run; do command -v "$bin" >/dev/null; done
[[ "$(nproc)" -ge 3 ]] || { echo "BLOCKED: at least three logical CPUs required"; exit 3; }
RAM="$(awk '/^MemAvailable:/ {print $2}' /proc/meminfo)"
DISK="$(df -Pk -- "$(dirname -- "$OUT")" | awk 'END {print $4}')"
echo "PREFLIGHT CPU=$(nproc) AVAILABLE_RAM_KIB=$RAM FREE_DISK_KIB=$DISK"
[[ "$RAM" -ge 7340032 && "$DISK" -ge 10485760 ]] || {
  echo "BLOCKED: require 7 GiB available RAM and 10 GiB free disk"
  exit 3
}
mkdir -- "$OUT"
# PrivateTmp isolates the host /var/tmp tree. The benchmark only needs the
# text manifest, not the WAV files, so stage that small immutable input into
# the dedicated output directory and expose only this copy to the sandbox.
cp -- "$FLEURS/manifest.json" "$OUT/fleurs-source-manifest.json"
chmod 0600 "$OUT/fleurs-source-manifest.json"
install -d -m 0500 "$OUT/scripts"
for script in prepare_translation_benchmark.py run_madlad_local.py score_translation_benchmark.py score_fleurs_benchmark.py; do
  install -m 0400 "$SCRIPTS/$script" "$OUT/scripts/$script"
done
echo "TRANSLATION_PILOT_DIR=$OUT"

systemd-run --wait --pipe --collect \
  -p CPUQuota=200% -p MemoryHigh=5G -p MemoryMax=6G -p MemorySwapMax=0 \
  -p Nice=10 -p IOWeight=20 -p TasksMax=128 \
  -p NoNewPrivileges=yes -p CapabilityBoundingSet= -p ProtectSystem=strict \
  -p ProtectHome=yes -p PrivateDevices=yes -p PrivateTmp=yes -p RestrictSUIDSGID=yes \
  -p 'InaccessiblePaths=-/etc/brebo -/srv/brebo' -p "ReadWritePaths=$OUT" \
  -p RuntimeMaxSec=5400 \
  /bin/bash -s -- "$SCRIPTS" "$OUT" <<'RUN'
set -euo pipefail
umask 077
OUT="$2"; SCRIPTS="$OUT/scripts"; FLEURS_MANIFEST="$OUT/fleurs-source-manifest.json"
mkdir -p "$OUT/tmp" "$OUT/cache" "$OUT/pip-cache"
export TMPDIR="$OUT/tmp" XDG_CACHE_HOME="$OUT/cache" PIP_CACHE_DIR="$OUT/pip-cache"
export HF_HOME="$OUT/hf-cache" HF_HUB_DISABLE_IMPLICIT_TOKEN=1 HF_HUB_DISABLE_TELEMETRY=1
export PYTHONNOUSERSITE=1 OMP_NUM_THREADS=2 OPENBLAS_NUM_THREADS=2 MKL_NUM_THREADS=2

python3 -m venv "$OUT/venv"
PY="$OUT/venv/bin/python"
"$PY" -m pip install --no-input --disable-pip-version-check \
  ctranslate2==4.6.0 transformers==4.47.1 sentencepiece==0.2.0 huggingface_hub==0.34.4
"$PY" -m pip freeze > "$OUT/packages.txt"

MODEL="$OUT/model"
"$PY" - "$MODEL" <<'PY'
import json
import re
import sys
from pathlib import Path
from huggingface_hub import HfApi, snapshot_download

repo = "Nextcloud-AI/madlad400-3b-mt-ct2-int8_float32"
info = HfApi().model_info(repo, token=False)
revision = info.sha
if not revision or not re.fullmatch(r"[a-f0-9]{40}", revision):
    raise SystemExit("No immutable model revision")
dest = Path(sys.argv[1])
snapshot_download(repo_id=repo, revision=revision, local_dir=str(dest),
                  token=False, max_workers=2)
required = ("model.bin", "config.json", "spiece.model")
missing = [name for name in required if not (dest / name).is_file()]
if missing:
    raise SystemExit("CTranslate2 model files missing: " + ", ".join(missing))
(dest / "model-source.json").write_text(json.dumps({
    "repo": repo, "revision": revision,
    "license": "Apache-2.0 (declared by model repository)",
    "base_model": "google/madlad400-3b-mt",
    "quantization": "int8_float32",
}, indent=2))
print(f"MODEL_READY={repo}@{revision}", flush=True)
PY

"$PY" "$SCRIPTS/prepare_translation_benchmark.py" \
  "$FLEURS_MANIFEST" "$OUT/translation-manifest.json" --source-ids 10

HF_HUB_OFFLINE=1 "$PY" "$SCRIPTS/run_madlad_local.py" \
  "$OUT/translation-manifest.json" "$MODEL" "$OUT/predictions.jsonl" \
  --threads 2 --beam-size 2

"$PY" "$SCRIPTS/score_translation_benchmark.py" \
  "$OUT/translation-manifest.json" "$OUT/predictions.jsonl" \
  > "$OUT/translation-score.json"
cat "$OUT/translation-score.json"
echo "TRANSLATION_PILOT_COMPLETED=$OUT"
RUN
