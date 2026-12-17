"""Prepare Google FLEURS test data locally. Python 3.10+, ffmpeg, curl.
Keep the cache and output outside Git. Audio converted to mono PCM16.
"""
import argparse
import hashlib
import io
import json
import re
import subprocess
import tarfile
import wave
from pathlib import Path

LANGUAGES = {"nl": "nl_nl", "pl": "pl_pl", "uk": "uk_ua",
             "cs": "cs_cz", "ro": "ro_ro", "tr": "tr_tr", "en": "en_us"}
REVISION = "70bb2e84b976b7e960aa89f1c648e09c59f894dd"
SOURCE = "https://huggingface.co/datasets/google/fleurs"


def fetch(url, path):
    if not path.exists():
        tmp = path.with_suffix(path.suffix + ".part")
        subprocess.run(["curl", "-fsSL", "--retry", "3", "--max-time", "900",
                        "--proto", "=https", "-o", str(tmp), url], check=True)
        tmp.replace(path)
    return path


def prepare(config, lang, args):
    base = f"{SOURCE}/resolve/{args.revision}/data/{config}"
    cache = args.cache / args.revision
    cache.mkdir(parents=True, exist_ok=True)
    table = fetch(base + "/test.tsv", cache / (config + ".tsv"))
    archive = fetch(base + "/audio/test.tar.gz", cache / (config + ".tgz"))
    rows = {}
    for line in table.read_text(encoding="utf-8").splitlines():
        fields = line.split("\t")
        if len(fields) == 7 and fields[3].strip() and 3200 <= int(fields[5]) <= 480000:
            rows[fields[1]] = fields
    records = []
    with tarfile.open(archive, "r|gz") as tar:
        for member in tar:
            key = member.name.removeprefix("test/")
            if not member.isfile() or member.size > 2100000 or key not in rows:
                continue
            row = rows.pop(key)
            pcm = subprocess.run(["ffmpeg", "-v", "error", "-f", "wav", "-i", "pipe:0",
                                  "-ac", "1", "-ar", "16000", "-f", "s16le", "pipe:1"],
                                 input=tar.extractfile(member).read(), stdout=subprocess.PIPE,
                                 check=True, timeout=15).stdout
            if len(pcm) != 2 * int(row[5]):
                raise ValueError(f"Unexpected sample count for {key}")
            buf = io.BytesIO()
            with wave.open(buf, "wb") as wav:
                wav.setparams((1, 2, 16000, 0, "NONE", "NONE"))
                wav.writeframes(pcm)
            data = buf.getvalue()
            name = f"{lang}-{len(records):03d}.wav"
            (args.output / name).write_bytes(data)
            records.append(dict(file=name, language=lang, reference=row[3],
                                source_id=row[0], source_file=key, config=config,
                                revision=args.revision, source=SOURCE, license="CC BY 4.0",
                                samples=int(row[5]), sha256=hashlib.sha256(data).hexdigest()))
            if len(records) == args.count:
                return records
    raise RuntimeError(f"Insufficient fixtures for {config}")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", type=Path, required=True)
    parser.add_argument("--cache", type=Path, default=Path.home()/".cache"/"onsite-fleurs")
    parser.add_argument("--revision", default=REVISION)
    parser.add_argument("--count", type=int, default=100)
    args = parser.parse_args()
    if not re.fullmatch(r"[0-9a-f]{40}", args.revision) or not 1 <= args.count <= 100:
        parser.error("Use a full dataset commit SHA and count 1..100")
    args.output.mkdir(parents=True, exist_ok=True)
    if any(args.output.iterdir()):
        parser.error("Use an empty output directory")
    records = []
    for lang, config in LANGUAGES.items():
        records.extend(prepare(config, lang, args))
        print(config, len(records), flush=True)
    (args.output / "CREDITS.txt").write_text(
        f"Google FLEURS, Conneau et al. {SOURCE}/tree/{args.revision}\n"
        "CC BY 4.0 https://creativecommons.org/licenses/by/4.0/\n"
        "Test subset converted to 16 kHz mono PCM16. Source filenames in manifest.json.\n",
        encoding="utf-8")
    (args.output / "manifest.json").write_text(
        json.dumps(records, ensure_ascii=False, indent=2), encoding="utf-8")


if __name__ == "__main__":
    main()
