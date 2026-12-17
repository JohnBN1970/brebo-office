#!/usr/bin/env python3
"""Prepare public FLEURS test fixtures locally; never commit audio.
Requires datasets<4, soundfile, numpy and a pinned dataset revision.
Source: https://huggingface.co/datasets/google/fleurs (CC BY 4.0).
"""
import argparse
import json
import re
from pathlib import Path

LANGUAGES = {"nl": "nl_nl", "pl": "pl_pl", "uk": "uk_ua",
             "cs": "cs_cz", "ro": "ro_ro", "tr": "tr_tr", "en": "en_us"}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--output", type=Path, required=True)
    parser.add_argument("--revision", required=True, help="Dataset commit SHA")
    parser.add_argument("--count", type=int, default=100)
    args = parser.parse_args()
    if not re.fullmatch(r"[0-9a-f]{40}", args.revision) or not 1 <= args.count <= 100:
        parser.error("Use a full dataset commit SHA and count 1..100")
    from datasets import Audio, load_dataset
    import soundfile as sf
    import numpy as np
    args.output.mkdir(parents=True, exist_ok=True)
    records = []
    for language, config in LANGUAGES.items():
        dataset = load_dataset("google/fleurs", config, split="test",
                               streaming=True, revision=args.revision,
                               trust_remote_code=True)
        dataset = dataset.cast_column("audio", Audio(sampling_rate=16000))
        count = 0
        for row in dataset.take(args.count):
            audio = row["audio"]
            samples = np.asarray(audio["array"])
            if samples.ndim != 1 or audio["sampling_rate"] != 16000:
                raise ValueError("Unexpected audio format")
            name = f"{language}-{count:03d}.wav"
            sf.write(args.output / name, samples, 16000, subtype="PCM_16")
            records.append({"file": name, "language": language,
                            "reference": row["transcription"],
                            "source_id": str(row["id"]), "config": config,
                            "revision": args.revision,
                            "source": "https://huggingface.co/datasets/google/fleurs",
                            "license": "CC BY 4.0"})
            count += 1
        if count != args.count:
            raise RuntimeError(f"Insufficient fixtures: {language}: {count}")
    (args.output / "manifest.json").write_text(
        json.dumps(records, ensure_ascii=False, indent=2), encoding="utf-8")
    print(f"Prepared {len(records)} fixtures; no speech API calls made.")


if __name__ == "__main__":
    main()
