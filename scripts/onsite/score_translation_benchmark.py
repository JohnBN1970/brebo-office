"""Score local translation predictions against aligned FLEURS references."""
import argparse
import json
import unicodedata
from collections import Counter, defaultdict
from pathlib import Path

from run_madlad_local import measurement_signature, number_signature, negations_preserved
from score_fleurs_benchmark import distance, tokens


def char_ngrams(text, n):
    value = "".join(c for c in unicodedata.normalize("NFC", text).casefold() if not c.isspace())
    return Counter(value[i:i+n] for i in range(max(0, len(value)-n+1)))


def chrf(reference, hypothesis, max_order=6, beta=2.0):
    precisions, recalls = [], []
    for n in range(1, max_order + 1):
        ref = char_ngrams(reference, n)
        hyp = char_ngrams(hypothesis, n)
        overlap = sum((ref & hyp).values())
        p = overlap / sum(hyp.values()) if hyp else 0.0
        r = overlap / sum(ref.values()) if ref else 0.0
        if ref or hyp:
            # Keep zero-overlap orders; skip only orders unavailable on both sides.
            precisions.append(p)
            recalls.append(r)
    if not precisions or not recalls:
        return 0.0
    p, r = sum(precisions) / len(precisions), sum(recalls) / len(recalls)
    return (1 + beta * beta) * p * r / (beta * beta * p + r) if p + r else 0.0


def score(manifest, predictions):
    expected = {row["case_id"]: row for row in manifest}
    if not expected or len(expected) != len(manifest) or set(expected) != set(predictions):
        raise ValueError("Predictions must exactly match the translation manifest")
    groups = defaultdict(list)
    for case_id, row in expected.items():
        prediction = predictions[case_id]
        if (prediction["source_language"] != row["source_language"] or
                prediction["target_language"] != row["target_language"]):
            raise ValueError(f"Language mismatch for {case_id}")
        groups[(row["source_language"], row["target_language"])].append((row, prediction))

    reports = {}
    for pair, items in sorted(groups.items()):
        ref_words = hyp_words = edits = 0
        chrf_scores = []
        number_checks = []
        measurement_checks = []
        negation_checks = []
        for row, prediction in items:
            ref = tokens(row["reference_text"])
            hyp = tokens(prediction["translation"])
            ref_words += len(ref)
            hyp_words += len(hyp)
            edits += distance(ref, hyp)
            chrf_scores.append(chrf(row["reference_text"], prediction["translation"]))
            if not isinstance(prediction.get("translation"), str):
                raise ValueError(f"Invalid translation text for {case_id}")
            expected_numbers = number_signature(row["source_text"], row["source_language"]) == number_signature(prediction["translation"], row["target_language"])
            expected_measurements = measurement_signature(row["source_text"]) == measurement_signature(prediction["translation"])
            expected_negations = negations_preserved(row["source_text"], prediction["translation"], row["source_language"], row["target_language"])
            if prediction.get("numbers_preserved") is not expected_numbers:
                raise ValueError(f"Number-preservation flag mismatch for {case_id}")
            if prediction.get("measurements_preserved") is not expected_measurements:
                raise ValueError(f"Measurement-preservation flag mismatch for {case_id}")
            if prediction.get("negations_preserved") is not expected_negations:
                raise ValueError(f"Negation-preservation flag mismatch for {case_id}")
            number_checks.append(expected_numbers)
            measurement_checks.append(expected_measurements)
            negation_checks.append(expected_negations)
        reports[f"{pair[0]}->{pair[1]}"] = {
            "cases": len(items),
            "wer": edits / ref_words if ref_words else None,
            "chrf": sum(chrf_scores) / len(chrf_scores),
            "number_preservation_rate": sum(number_checks) / len(number_checks),
            "measurement_preservation_rate": sum(measurement_checks) / len(measurement_checks),
            "negation_preservation_rate": sum(negation_checks) / len(negation_checks),
        }
    return {"pairs": reports, "total_cases": len(manifest)}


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
        row = json.loads(line)
        if row["case_id"] in predictions:
            raise ValueError(f"Duplicate prediction: {row['case_id']}")
        predictions[row["case_id"]] = row
    print(json.dumps(score(manifest, predictions), ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
