"""Run local MADLAD-400 translation. No API or network calls.

Requires a locally downloaded CTranslate2-converted MADLAD-400 model and
its tokenizer files. Target language is explicit; reference text is never
passed to the model.
"""
import argparse
import hashlib
import json
import statistics
import sys
import time
from importlib.metadata import version
from pathlib import Path


# Prefer the sibling module staged by the pilot. Source-tree unit tests
# use the same canonical module from the Office checkout.
script_dir = Path(__file__).resolve().parent
if (script_dir / "onsite_translation_preservation.py").is_file():
    sys.path.insert(0, str(script_dir))
else:
    sys.path.insert(0, str(script_dir.parents[1] / "office-independent" / "local-services"))
from onsite_translation_preservation import (
    number_signature, measurement_signature, negation_signature, negations_preserved,
    MAX_INPUT_TOKENS, MAX_OUTPUT_TOKENS, TranslationLengthError,
    enforce_input_length, enforce_output_length,
)


def load_model_hash(model_dir):
    digest = hashlib.sha256()
    files = sorted(model_dir.glob("*.bin"))
    if not files:
        raise ValueError("No CTranslate2 model .bin file found")
    for path in files:
        digest.update(path.name.encode("utf-8"))
        with path.open("rb") as stream:
            for chunk in iter(lambda: stream.read(1024 * 1024), b""):
                digest.update(chunk)
    return digest.hexdigest()


def run(manifest, model_dir, output, threads=2, beam_size=2, limit=None):
    if not 1 <= threads <= 4 or not 1 <= beam_size <= 4:
        raise ValueError("threads and beam_size must be 1..4")
    if output.exists():
        raise ValueError("Output must be a new file")
    for required in ("config.json", "model.bin", "spiece.model"):
        if not (model_dir / required).is_file():
            raise ValueError(f"Missing local model file: {required}")
    rows = json.loads(manifest.read_text(encoding="utf-8"))
    if not rows or len({r["case_id"] for r in rows}) != len(rows):
        raise ValueError("Empty or duplicate translation manifest")
    if limit is not None:
        if not 1 <= limit <= len(rows):
            raise ValueError("limit outside manifest")
        rows = rows[:limit]

    # Keep lightweight scoring/unit tests independent from optional ML wheels.
    import ctranslate2
    from transformers import T5Tokenizer

    source = json.loads((model_dir / "model-source.json").read_text(encoding="utf-8"))
    model_hash = load_model_hash(model_dir)
    tokenizer = T5Tokenizer.from_pretrained(str(model_dir), local_files_only=True)
    load_start = time.monotonic()
    translator = ctranslate2.Translator(
        str(model_dir), device="cpu", compute_type="int8_float32",
        inter_threads=1, intra_threads=threads, max_queued_batches=1)
    model_load_seconds = time.monotonic() - load_start

    predictions = []
    start_all = time.monotonic()
    with output.open("x", encoding="utf-8") as stream:
        for row in rows:
            if row["source_language"] not in {"nl", "pl", "uk", "cs", "ro", "tr", "en"} or row["target_language"] not in {"nl", "pl", "uk", "cs", "ro", "tr", "en"}:
                raise ValueError("Unsupported language in manifest")
            if row["source_language"] == row["target_language"]:
                raise ValueError("Identity translation is not a benchmark case")
            prompt = f'<2{row["target_language"]}> {row["source_text"]}'
            input_ids = tokenizer.encode(prompt, add_special_tokens=True)
            enforce_input_length(input_ids)
            input_tokens = tokenizer.convert_ids_to_tokens(input_ids)
            started = time.monotonic()
            result = translator.translate_batch(
                [input_tokens], beam_size=beam_size, max_input_length=MAX_INPUT_TOKENS,
                max_decoding_length=MAX_OUTPUT_TOKENS)[0]
            enforce_output_length(result.hypotheses[0])
            elapsed = time.monotonic() - started
            output_tokens = result.hypotheses[0]
            output_ids = tokenizer.convert_tokens_to_ids(output_tokens)
            translated = tokenizer.decode(output_ids, skip_special_tokens=True).strip()
            item = {
                "case_id": row["case_id"],
                "source_language": row["source_language"],
                "target_language": row["target_language"],
                "translation": translated,
                "seconds": elapsed,
                "source_numbers": number_signature(row["source_text"], row["source_language"]),
                "translated_numbers": number_signature(translated, row["target_language"]),
                "numbers_preserved": number_signature(row["source_text"], row["source_language"]) == number_signature(translated, row["target_language"]),
                "source_measurements": measurement_signature(row["source_text"]),
                "translated_measurements": measurement_signature(translated),
                "measurements_preserved": measurement_signature(row["source_text"]) == measurement_signature(translated),
                "negations_preserved": negations_preserved(row["source_text"], translated, row["source_language"], row["target_language"]),
                "model_sha256": model_hash,
                "model_repo": source["repo"],
                "model_revision": source["revision"],
            }
            predictions.append(item)
            stream.write(json.dumps(item, ensure_ascii=False) + "\n")
            stream.flush()

    wall_seconds = time.monotonic() - start_all
    latencies = sorted(item["seconds"] for item in predictions)
    total_chars = sum(len(row["source_text"]) for row in rows)
    summary = {
        "model_repo": source["repo"],
        "model_revision": source["revision"],
        "model_sha256": model_hash,
        "ctranslate2_version": ctranslate2.__version__,
        "transformers_version": version("transformers"),
        "sentencepiece_version": version("sentencepiece"),
        "device": "cpu",
        "compute_type": "int8_float32",
        "threads": threads,
        "beam_size": beam_size,
        "cases": len(predictions),
        "model_load_seconds": model_load_seconds,
        "wall_seconds": wall_seconds,
        "source_characters": total_chars,
        "median_latency_seconds": statistics.median(latencies),
        "p95_latency_seconds": latencies[(95 * len(latencies) + 99) // 100 - 1],
        "number_preservation_rate": sum(x["numbers_preserved"] for x in predictions) / len(predictions),
        "measurement_preservation_rate": sum(x["measurements_preserved"] for x in predictions) / len(predictions),
    }
    summary_path = output.with_suffix(output.suffix + ".summary.json")
    with summary_path.open("x", encoding="utf-8") as stream:
        json.dump(summary, stream, ensure_ascii=False, indent=2)
    print(json.dumps(summary, ensure_ascii=False), flush=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("manifest", type=Path)
    parser.add_argument("model", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--threads", type=int, default=2)
    parser.add_argument("--beam-size", type=int, default=2)
    parser.add_argument("--limit", type=int)
    args = parser.parse_args()
    run(args.manifest, args.model, args.output, args.threads, args.beam_size, args.limit)


if __name__ == "__main__":
    main()
