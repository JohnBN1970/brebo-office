"""Offline baseline for prepare_fleurs_benchmark.py, separate from OnSite.

Install faster-whisper==1.2.1 and numpy. Supply a local CTranslate2 model
directory, e.g. Systran/faster-whisper-tiny. Score output with
python score_fleurs_benchmark.py DATA/manifest.json PREDICTIONS.jsonl
"""
import argparse
import hashlib
import json
import statistics
import resource
from collections import Counter
from importlib.metadata import version
import time
import wave
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

from score_fleurs_benchmark import score


def select_rows(rows, per_language):
    seen = set()
    counts = Counter()
    selected = []
    for row in rows:
        name, language = row['file'], row['language']
        if name in seen:
            raise ValueError(f'Duplicate fixture: {name}')
        seen.add(name)
        if per_language is None or counts[language] < per_language:
            selected.append(row)
            counts[language] += 1
    if not selected:
        raise ValueError('Empty benchmark')
    return selected


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("data", type=Path)
    parser.add_argument("model", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--workers", type=int, default=2, choices=range(1, 9))
    parser.add_argument('--cpu-threads', type=int, default=1, choices=range(1, 9))
    parser.add_argument('--beam-size', type=int, default=1, choices=range(1, 6))
    parser.add_argument('--per-language', type=int, choices=range(1, 101))
    parser.add_argument('--summary', type=Path, help='Write quality and resource measurements as JSON')
    parser.add_argument('--selected-manifest', type=Path, help='Manifest of precisely the selected recordings')
    args = parser.parse_args()
    if args.workers * args.cpu_threads > 8:
        parser.error('Use at most 8 inference threads in this benchmark')
    if args.per_language is not None and args.selected_manifest is None:
        parser.error('--per-language requires --selected-manifest')
    paths = [path for path in (args.output, args.summary, args.selected_manifest) if path is not None]
    if len(set(p.resolve() for p in paths)) != len(paths) or any(p.exists() for p in paths):
        parser.error('Output paths must be distinct and unused')
    import numpy as np
    from faster_whisper import WhisperModel

    rows = select_rows(json.loads((args.data / "manifest.json").read_text(encoding="utf-8")), args.per_language)
    if args.selected_manifest is not None:
        with args.selected_manifest.open("x", encoding="utf-8") as out:
            json.dump(rows, out, ensure_ascii=False, indent=2)
    # A missing tokenizer could cause a library fallback to the Hub. Never do so.
    for name in ('model.bin', 'config.json', 'tokenizer.json'):
        if not (args.model / name).is_file():
            parser.error(f'Missing local model file: {name}')
    model_hash = hashlib.sha256()
    with (args.model / "model.bin").open("rb") as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b""):
            model_hash.update(chunk)
    load_start = time.monotonic()
    model = WhisperModel(str(args.model), device="cpu", compute_type="int8",
                         cpu_threads=args.cpu_threads, num_workers=args.workers, local_files_only=True)
    model_load_seconds = time.monotonic() - load_start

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
                                          beam_size=args.beam_size, temperature=0, task='transcribe', language=None,
                                          condition_on_previous_text=False)
        transcript = "".join(s.text for s in segments).strip()
        return dict(file=path.name, language=info.language, transcript=transcript,
                    seconds=time.monotonic() - start, audio_seconds=row["samples"]/16000,
                    language_probability=info.language_probability,
                    model_sha256=model_hash.hexdigest())

    predictions = {}
    start = time.monotonic()
    with args.output.open("x", encoding="utf-8") as out, ThreadPoolExecutor(args.workers) as pool:
        for prediction in pool.map(transcribe, rows):
            predictions[prediction["file"]] = prediction
            print(json.dumps(prediction, ensure_ascii=False), file=out, flush=True)
    wall_seconds = time.monotonic() - start
    if args.summary is not None:
        times = sorted(p["seconds"] for p in predictions.values())
        audio_seconds = sum(p["audio_seconds"] for p in predictions.values())
        summary = dict(model_sha256=model_hash.hexdigest(), faster_whisper_version=version("faster-whisper"),
                       workers=args.workers, cpu_threads=args.cpu_threads, beam_size=args.beam_size,
                       device="cpu", compute_type="int8", files=len(predictions),
                       model_load_seconds=model_load_seconds, wall_seconds=wall_seconds,
                       audio_seconds=audio_seconds, real_time_factor=wall_seconds/audio_seconds,
                       median_latency_seconds=statistics.median(times),
                       p95_latency_seconds=times[(95*len(times)+99)//100-1],
                       peak_rss_linux_kib=resource.getrusage(resource.RUSAGE_SELF).ru_maxrss,
                       languages=score(rows, predictions))
        with args.summary.open("x", encoding="utf-8") as out:
            json.dump(summary, out, ensure_ascii=False, indent=2)
        print(json.dumps(summary, ensure_ascii=False), flush=True)


if __name__ == "__main__":
    main()
