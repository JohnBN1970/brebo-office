"""Build a no-network, aligned FLEURS translation benchmark.

Uses the already downloaded Google FLEURS manifest. Only source IDs present
for all seven languages are retained. The model receives source text and a
target tag only; reference translations are used exclusively for scoring.
"""
import argparse
import json
from collections import defaultdict
from pathlib import Path

LANGUAGES = ("nl", "pl", "uk", "cs", "ro", "tr", "en")
FLEURS_SOURCE = "https://huggingface.co/datasets/google/fleurs"
FLEURS_REVISION = "70bb2e84b976b7e960aa89f1c648e09c59f894dd"


def build_cases(rows, source_ids=10):
    if not 1 <= source_ids <= 100:
        raise ValueError("source_ids must be 1..100")
    grouped = defaultdict(dict)
    for row in rows:
        if (row.get("source") != FLEURS_SOURCE or
                row.get("license") != "CC BY 4.0" or
                row.get("revision") != FLEURS_REVISION):
            raise ValueError("Unexpected FLEURS source, license or revision")
        language = row.get("language")
        sid = str(row.get("source_id", ""))
        reference = row.get("reference")
        if language not in LANGUAGES or not sid or not isinstance(reference, str) or not reference.strip():
            raise ValueError("Invalid FLEURS manifest row")
        if language in grouped[sid]:
            raise ValueError(f"Duplicate language {language} for source_id {sid}")
        grouped[sid][language] = reference

    complete = sorted(sid for sid, translations in grouped.items()
                      if set(translations) == set(LANGUAGES))
    if len(complete) < source_ids:
        raise ValueError(f"Need {source_ids} parallel source IDs; found {len(complete)}")
    selected = complete[:source_ids]
    cases = []
    for sid in selected:
        translations = grouped[sid]
        # OnSite's primary direction is worker -> Dutch. The reverse direction
        # is required for Dutch -> each worker's preferred language.
        pairs = [(lang, "nl") for lang in LANGUAGES if lang != "nl"]
        pairs += [("nl", lang) for lang in LANGUAGES if lang != "nl"]
        for source, target in pairs:
            cases.append({
                "case_id": f"{sid}:{source}>{target}",
                "source_id": sid,
                "source_language": source,
                "target_language": target,
                "source_text": translations[source],
                "reference_text": translations[target],
                "dataset": "google/fleurs",
                "dataset_revision": FLEURS_REVISION,
                "license": "CC BY 4.0",
            })
    return cases


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("fleurs_manifest", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--source-ids", type=int, default=10)
    args = parser.parse_args()
    if args.output.exists():
        parser.error("Output must be a new file")
    rows = json.loads(args.fleurs_manifest.read_text(encoding="utf-8"))
    cases = build_cases(rows, args.source_ids)
    with args.output.open("x", encoding="utf-8") as stream:
        json.dump(cases, stream, ensure_ascii=False, indent=2)
    print(f"TRANSLATION_CASES={len(cases)} SOURCE_IDS={args.source_ids}")


if __name__ == "__main__":
    main()
