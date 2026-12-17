"""Read-only structural candidate; never interprets source labels as approved headings."""
import argparse
from collections import Counter
import hashlib
import json
import os
from pathlib import Path
import sys

from import_access_financial_review import NULL, number, read_verified_tables
from import_access_native_candidate import CandidateError, require, candidate_with_commercial

CONTRACT = "office-calc-access-structure-evidence-v1"
TABLES = {"dbspecs", "calculaties", "data", "staart", "uren", "tarieven", "uittrekstaten"}


def structure(tables, digest):
    rows = tables["data"]
    require(0 < len(rows) <= 10000, "structure_limit")
    report = candidate_with_commercial(tables, digest)
    groups, paragraphs, closures, leaves = {}, {}, {}, []
    priced = {int(p["source_key"].split(":")[1]) for p in report["pairs"]}
    require(len(priced) == len(report["pairs"]) and
            all(1 <= i <= len(rows) and rows[i-1]["rectype"] == "0" for i in priced),
            "priced_structure_scope_mismatch")
    seen = set()
    for ordinal, row in enumerate(rows, 1):
        kind = row["rectype"]
        require(kind in ("0", "4", "8", "16"), "unknown_structure_type")
        group, paragraph = row.get("groep"), row.get("paragraaf")
        require(isinstance(group, str) and group not in ("", NULL), "missing_group")
        require(isinstance(paragraph, str), "missing_paragraph")
        key = (group, paragraph)
        if kind in ("8", "16"):
            target = groups if kind == "8" else closures
            require(group not in target, "ambiguous_group")
            target[group] = ordinal
        elif kind == "4":
            require(key not in paragraphs, "ambiguous_paragraph")
            paragraphs[key] = ordinal
        else:
            position = (key, row.get("volgnr"), row.get("tabs"))
            require(all(isinstance(v, str) and v not in ("", NULL) for v in position[1:]), "missing_position")
            require(position not in seen, "ambiguous_leaf_position")
            seen.add(position)
            leaves.append((ordinal, key))
        if ordinal not in priced and kind == "0":
            require(all(number(row, field, True) == 0 for field in
                        ("aantal", "prijs", "kosteneh", "norm", "minuten")),
                    "unmapped_financial_leaf")
    require(set(groups) == set(closures) and bool(groups), "group_closure_mismatch")
    require(all(g in groups for g, _ in paragraphs), "orphan_paragraph")
    require(all(key in paragraphs for _, key in leaves), "orphan_leaf")
    links = []
    for key, ordinal in paragraphs.items():
        links.append({"ordinal": ordinal, "parent_ordinal": groups[key[0]], "kind": "paragraph_candidate"})
    for ordinal, key in leaves:
        links.append({"ordinal": ordinal, "parent_ordinal": paragraphs[key],
                      "kind": "priced_leaf" if ordinal in priced else "nonfinancial_leaf_candidate"})
    for group, ordinal in groups.items():
        links.append({"ordinal": ordinal, "parent_ordinal": None, "kind": "group_candidate"})
        links.append({"ordinal": closures[group], "parent_ordinal": ordinal, "kind": "closure_candidate"})
    require(sorted(x["ordinal"] for x in links) == list(range(1, len(rows)+1)), "incomplete_structure")
    return {"contract": CONTRACT, "source_sha256": digest,
            "records": sorted(links, key=lambda x: x["ordinal"]),
            "source_records": rows, "native_candidate": report,
            "structure_semantics_verified": False,
            "canonical_import_performed": False, "import_approved": False}



def read_structure(directory):
    """One verified private package provides both financial and structure evidence."""
    manifest, tables = read_verified_tables(directory, TABLES)
    # Bind the original manifest bytes, not a reconstructed set of filenames.
    raw = (directory / "manifest.json").read_bytes()
    require(len(raw) <= 2 * 1024 ** 2 and json.loads(raw) == manifest, "manifest_changed")
    result = structure(tables, manifest["source"]["sha256"])
    result["source_manifest_sha256"] = hashlib.sha256(raw).hexdigest()
    return result


def summary(report):
    """Counts only: raw fields, financial values and source identities stay private."""
    return {"contract": CONTRACT, "status": "structure_candidate_prepared",
            "record_count": len(report["records"]),
            "record_kinds": dict(Counter(r["kind"] for r in report["records"])),
            "structure_semantics_verified": False,
            "canonical_import_performed": False, "import_approved": False}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("review_directory", type=Path)
    parser.add_argument("--private-payload", action="store_true",
                        help="Confidential evidence; pipe only to an authorized local checker")
    args = parser.parse_args()
    if os.geteuid() == 0 or (args.private_payload and sys.stdout.isatty()):
        print("CALC_STRUCTURE_REVIEW_BLOCKED: private_nonroot_pipeline_required", file=sys.stderr)
        return 2
    try:
        report = read_structure(args.review_directory)
    except CandidateError as e:
        # CandidateError codes are fixed constants, not source values.
        print("CALC_STRUCTURE_REVIEW_BLOCKED: " + str(e), file=sys.stderr)
        return 2
    except Exception:
        print("CALC_STRUCTURE_REVIEW_BLOCKED: source_review_required", file=sys.stderr)
        return 2
    print(json.dumps(report if args.private_payload else summary(report), indent=2))
    return 0


if __name__ == "__main__":
    sys.exit(main())
