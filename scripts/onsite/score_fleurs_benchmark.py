#!/usr/bin/env python3
"""Score manifest.json against JSONL predictions: file, language, transcript.
Missing predictions count as empty transcripts and incorrect language.
No network or paid API calls.
"""
import argparse
import json
import unicodedata
from pathlib import Path


def tokens(text):
    text = unicodedata.normalize("NFC", text).casefold()
    return "".join(" " if unicodedata.category(c).startswith("P") else c
                   for c in text).split()


def distance(a, b):
    row = list(range(len(b) + 1))
    for i, x in enumerate(a, 1):
        next_row = [i]
        for j, y in enumerate(b, 1):
            next_row.append(min(row[j] + 1, next_row[-1] + 1,
                                row[j-1] + (x != y)))
        row = next_row
    return row[-1]


def score(manifest, predictions):
    results = {}
    seen = set()
    for item in manifest:
        name = item["file"]
        if name in seen:
            raise ValueError(f"Duplicate fixture: {name}")
        seen.add(name)
        lang = item["language"]
        stats = results.setdefault(lang, dict(files=0, missing=0,
                                             correct_language=0, words=0, edits=0))
        prediction = predictions.get(name, {})
        ref = tokens(item["reference"])
        hyp = tokens(prediction.get("transcript", ""))
        stats["files"] += 1
        stats["missing"] += name not in predictions
        stats["correct_language"] += prediction.get("language") == lang
        stats["words"] += len(ref)
        stats["edits"] += distance(ref, hyp)
    if set(predictions) - seen:
        raise ValueError("Predictions contain unknown fixtures")
    for stats in results.values():
        stats["wer"] = stats["edits"] / stats["words"] if stats["words"] else None
        stats["language_accuracy"] = stats["correct_language"] / stats["files"]
    return results


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("manifest", type=Path)
    parser.add_argument("predictions", type=Path)
    args = parser.parse_args()
    manifest = json.loads(args.manifest.read_text(encoding="utf-8"))
    predictions = {}
    for line in args.predictions.read_text(encoding="utf-8").splitlines():
        if not line.strip():
            continue
        item = json.loads(line)
        if item["file"] in predictions:
            raise ValueError("Duplicate prediction")
        predictions[item["file"]] = item
    if not manifest:
        raise ValueError("Empty manifest")
    print(json.dumps(score(manifest, predictions), indent=2))


if __name__ == "__main__":
    main()
