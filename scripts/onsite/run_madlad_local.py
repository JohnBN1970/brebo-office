"""Run local MADLAD-400 translation. No API or network calls.

Requires a locally downloaded CTranslate2-converted MADLAD-400 model and
its tokenizer files. Target language is explicit; reference text is never
passed to the model.
"""
import argparse
import hashlib
import json
import re
import statistics
import time
from importlib.metadata import version
from pathlib import Path


NUMBER_TOKEN = r"[+\-−]?(?:\d{1,3}(?:[ .,'’\u00a0\u202f]\d{3})+|\d+)(?:[.,]\d+)?"
NUMBER_RE = re.compile(rf"(?<!\d){NUMBER_TOKEN}(?!\d)")


AREA_ASCII_EXPONENT_RE = re.compile(r"(?i)(?:(?<=\d)|(?<!\w))(?:mm|мм|cm|см|m|м)2(?!\w)")


def number_signature(text):
    # The trailing ASCII 2 is a unit exponent in m2/cm2/mm2, not a second
    # measurement value. Preserve it in measurement_signature instead.
    normalized = AREA_ASCII_EXPONENT_RE.sub(lambda match: match.group()[:-1], text)
    return [re.sub(r"[ \u00a0\u202f]", "", match.group()) for match in NUMBER_RE.finditer(normalized)]


UNIT_RULES = [
    ("mm2", r"mm(?:²|2)|мм(?:²|2)|square\s+millimeters?|square\s+millimetres?|millimeters?\s*(?:square|squared)|millimetres?\s*(?:square|squared)"),
    ("cm2", r"cm(?:²|2)|см(?:²|2)|square\s+centimeters?|square\s+centimetres?|centimeters?\s*(?:square|squared)|centimetres?\s*(?:square|squared)"),
    ("m2", r"m(?:²|2)|м(?:²|2)|square\s+meters?|square\s+metres?|meters?\s*(?:square|squared)|metres?\s*(?:square|squared)"),
    ("mm", r"mm|мм|millimeters?|millimetres?|milimeters?|milimetres?|milimetr(?:y|ů|ów|ow)?|milimet(?:er|ers|re|res|ro|ros|ri)|milimetro(?:s)?|milímetros?|milimetri|міліметр\w*|миллиметр\w*"),
    ("cm", r"cm|см|centimeters?|centimetres?|centymetr(?:y|ů|ów|ow)?|centimet(?:er|ers|re|res|ro|ros|ri)|centimetr(?:y|ů|ów|ow)?|centimetro(?:s)?|centímetros?|centimetri|santimet(?:er|re|ri|ro)?|сантиметр\w*"),
    ("kg", r"kg|кг|kilograms?|kilogram(?:y|ów|ow)?|кілограми|килограмм\w*"),
    ("g", r"g|г|grams?|gram(?:y|ów|ow)?|gramos?"),
    ("m", r"m|м|meters?|metres?|metr(?:y|ů|ów|ow)?|met(?:er|ers|re|res|ro|ros)|метр\w*|метри|metri"),
    ("l", r"l|л|lit(?:er|ers|re|res)|litro(?:s)?|litry|літр\w*"),
    ("%", r"%|percent(?:age)?|procent(?:y|ów|ow)?|відсот\w*|процент\w*"),
]
UNIT_PATTERN = re.compile(
    rf"(?<!\d)(?P<number>{NUMBER_TOKEN})(?:\s*)(?P<unit>" +
    "|".join(f"(?:{pattern})" for _, pattern in UNIT_RULES) +
    r")(?![\w])", re.IGNORECASE
)


# Lexical guard only: it flags missing/changed negation markers; it does not
# establish semantic equivalence, grammatical scope, or construction safety.
NEGATION_WORDS = {
    "en": {"not": "not", "no": "none", "never": "never", "without": "without"},
    "nl": {"niet": "not", "geen": "none", "nooit": "never", "zonder": "without"},
    "pl": {"nie": "not", "żaden": "none", "żadna": "none", "żadne": "none", "nigdy": "never", "bez": "without"},
    "uk": {"не": "not", "ні": "not", "жоден": "none", "жодна": "none", "ніколи": "never", "без": "without"},
    "cs": {"ne": "not", "žádný": "none", "žádná": "none", "nikdy": "never", "bez": "without"},
    "ro": {"nu": "not", "niciun": "none", "nicio": "none", "niciodată": "never", "fără": "without"},
    "tr": {"değil": "not", "yok": "none", "asla": "never", "olmadan": "without"},
}


def negation_signature(text, language):
    words = NEGATION_WORDS[language]
    return [words[word] for word in re.findall(r"\b\w+\b", text.casefold()) if word in words]


def negations_preserved(source, translated, source_language, target_language):
    target = negation_signature(translated, target_language)
    if source_language is None:
        # Without a known source language, possible negation needs review;
        # never infer its meaning solely from an ambiguous multilingual token.
        return not target and not any(negation_signature(source, lang) for lang in NEGATION_WORDS)
    return negation_signature(source, source_language) == target

def measurement_signature(text):
    result = []
    for match in UNIT_PATTERN.finditer(text):
        raw_unit = match.group("unit").casefold()
        canonical = None
        for name, pattern in UNIT_RULES:
            if re.fullmatch(pattern, raw_unit, re.IGNORECASE):
                canonical = name
                break
        if canonical is not None:
            result.append((re.sub(r"[ \u00a0\u202f]", "", match.group("number")), canonical))
    return result


MAX_INPUT_TOKENS = 512
MAX_OUTPUT_TOKENS = 256


class TranslationLengthError(ValueError):
    pass


def enforce_input_length(tokens):
    if len(tokens) > MAX_INPUT_TOKENS:
        raise TranslationLengthError("input_token_limit")


def enforce_output_length(tokens):
    # The decoder may omit its end token from the returned hypothesis.
    # Near the limit, fail conservatively rather than publish partial text.
    if len(tokens) >= MAX_OUTPUT_TOKENS - 1:
        raise TranslationLengthError("output_token_limit")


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
                "source_numbers": number_signature(row["source_text"]),
                "translated_numbers": number_signature(translated),
                "numbers_preserved": number_signature(row["source_text"]) == number_signature(translated),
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
