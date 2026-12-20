"""Offline hybrid-policy experiment. No audio decoding, model or API calls.

Uses prior paired predictions; route decisions never read reference text or
expected language. This is diagnostic only, never automatic release.
"""
import argparse
import json
import math
import re
import unicodedata
from pathlib import Path

from score_fleurs_benchmark import score, tokens

LANGUAGES = {"nl", "pl", "uk", "cs", "ro", "tr", "en"}
# Initial conservative vocabulary, not a complete detector of spoken numbers.
CRITICAL = re.compile(
    r"(?<!\w)(?:mm|cm|m|kg|m2|m3|millimet\w*|millimetr\w*|milimetr\w*|"
    r"milimet\w*|міліметр\w*|сантиметр\w*|centimet\w*|santimet\w*|"
    r"breedte|hoogte|lengte|maatvoering|width|height|length|"
    r"szerokoś\w*|wysokoś\w*|ширин\w*|висот\w*|šířk\w*|výšk\w*|"
    r"lățim\w*|înălțim\w*|genişli\w*|yüksekli\w*)(?!\w)", re.IGNORECASE)


def normalized(text):
    # Preserve punctuation, digit order, decimal markers and units.
    return " ".join(unicodedata.normalize("NFC", text).casefold().split())


def probability(row):
    p = row.get("language_probability")
    return p if isinstance(p, (int, float)) and math.isfinite(p) and 0 <= p <= 1 else 0


def critical(text):
    return any(c.isnumeric() for c in text) or bool(CRITICAL.search(text))


def reasons(row, threshold=0.95):
    text = row["transcript"]
    result = []
    if not text.strip():
        result.append("empty")
    if row["language"] not in LANGUAGES or probability(row) < threshold:
        result.append("language_uncertain")
    if critical(text):
        result.append("possible_measurement")
    return result


def route(primary, secondary, threshold=0.95):
    why = reasons(primary, threshold)
    if not why:
        return {"second_read": False, "review": False, "reasons": []}
    # Never choose the alternative simply because its language score is higher.
    if primary["language"] != secondary["language"]:
        why.append("language_disagreement")
    if normalized(primary["transcript"]) != normalized(secondary["transcript"]):
        why.append("transcript_disagreement")
    if probability(secondary) < threshold:
        why.append("secondary_language_uncertain")
    # Critical or uncertain content stays subject to human review even if
    # both models agree. No reference text is available at this stage.
    return {"second_read": True, "review": True, "reasons": why}


def read_predictions(path):
    result = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        if not line.strip():
            continue
        row = json.loads(line)
        name = row["file"]
        if name in result:
            raise ValueError(f"Duplicate prediction: {name}")
        if (not isinstance(row["transcript"], str) or
                not isinstance(row["seconds"], (int, float)) or
                not math.isfinite(row["seconds"]) or row["seconds"] < 0):
            raise ValueError(f"Invalid prediction: {name}")
        result[name] = row
    return result


def evaluate(manifest, turbo, large, threshold=0.95):
    names = {r["file"] for r in manifest}
    if not names or len(names) != len(manifest) or names != set(turbo) or names != set(large):
        raise ValueError("Both models must have exactly the same complete fixture set")
    reports = {}
    for label, primary, secondary in (("turbo_first", turbo, large),
                                      ("large_first", large, turbo)):
        decisions = {n: route(primary[n], secondary[n], threshold) for n in names}
        # Only after routing is frozen may we use the ground truth for scoring.
        unflagged = [r for r in manifest if not decisions[r["file"]]["review"]]
        per_language = score(unflagged, {r["file"]: primary[r["file"]] for r in unflagged})
        flagged = len(names) - len(unflagged)
        missed_language = sum(primary[r["file"]]["language"] != r["language"] for r in unflagged)
        missed_text = sum(tokens(primary[r["file"]]["transcript"]) != tokens(r["reference"])
                          for r in unflagged)
        disagreement = sum(normalized(turbo[n]["transcript"]) != normalized(large[n]["transcript"])
                           or turbo[n]["language"] != large[n]["language"] for n in names)
        total_words = sum(s["words"] for s in per_language.values())
        total_edits = sum(s["edits"] for s in per_language.values())
        reports[label] = dict(
            files=len(names), second_read=flagged, review_required=flagged,
            unflagged=len(unflagged), unflagged_wrong_language=missed_language,
            unflagged_nonexact_text=missed_text,
            unflagged_wer=total_edits / total_words if total_words else None,
            paired_disagreements=disagreement,
            reason_counts={reason: sum(reason in d["reasons"] for d in decisions.values())
                           for reason in sorted({s for d in decisions.values() for s in d["reasons"]})},
            estimated_serial_seconds=sum(primary[n]["seconds"] +
                (secondary[n]["seconds"] if decisions[n]["second_read"] else 0) for n in names),
            unflagged_by_language=per_language)
    return dict(policy="diagnostic-v1", language_threshold=threshold,
                warning="No automatic release; language confidence is not text confidence. "
                        "Unflagged is not verified. Timing sums existing serial measurements.",
                reports=reports)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("manifest", type=Path)
    parser.add_argument("turbo", type=Path)
    parser.add_argument("large", type=Path)
    args = parser.parse_args()
    manifest = json.loads(args.manifest.read_text(encoding="utf-8"))
    print(json.dumps(evaluate(manifest, read_predictions(args.turbo),
                              read_predictions(args.large)), ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
