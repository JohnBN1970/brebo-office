"""Offline baseline for prepare_fleurs_benchmark.py, separate from OnSite.

Install faster-whisper==1.2.1 and numpy. Supply a local CTranslate2 model
directory, e.g. Systran/faster-whisper-tiny. Score output with
python score_fleurs_benchmark.py DATA/manifest.json PREDICTIONS.jsonl
"""
import argparse
import hashlib
import json
import time
import wave
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("data", type=Path)
    parser.add_argument("model", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--workers", type=int, default=2, choices=range(1, 9))
    args = parser.parse_args()
    import numpy as np
    from faster_whisper import WhisperModel

    rows = json.loads((args.data / "manifest.json").read_text(encoding="utf-8"))
    model_hash = hashlib.sha256()
    with (args.model / "model.bin").open("rb") as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b""):
            model_hash.update(chunk)
    model = WhisperModel(str(args.model), device="cpu", compute_type="int8",
                         cpu_threads=1, num_workers=args.workers, local_files_only=True)

    def transcribe(row):
        path = (args.data / row["file"]).resolve()
        if path.parent != args.data.resolve() or path.suffix != ".wav":
            raise ValueError("Invalid fixture path")
        if hashlib.sha256(path.read_bytes()).hexdigest() != row["sha256"]:
            raise ValueError(f"Checksum mismatch for {path.name}")
        with wave.open(str(path)) as audio:
            if audio.getparams()[:4] != (1, 2, 16000, row["samples"]) or not 3200 <= audio.getnframes() <= 480000:
                raise ValueError(f"Invalid audio for {path.name}")
            samples = np.frombuffer(audio.readframes(audio.getnframes()), dtype="<i2")
        start = time.monotonic()
        segments, info = model.transcribe(samples.astype("float32") / 32768,
                                          beam_size=1, temperature=0,
                                          condition_on_previous_text=False)
        transcript = "".join(s.text for s in segments).strip()
        return dict(file=path.name, language=info.language, transcript=transcript,
                    seconds=time.monotonic() - start, model_sha256=model_hash.hexdigest())

    with args.output.open("x", encoding="utf-8") as out, ThreadPoolExecutor(args.workers) as pool:
        for prediction in pool.map(transcribe, rows):
            print(json.dumps(prediction, ensure_ascii=False), file=out, flush=True)


if __name__ == "__main__":
    main()
