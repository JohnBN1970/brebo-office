#!/usr/bin/env python3
"""Read private Access v29 revision-date evidence; never infer series identity.

The source exports local wall-clock timestamps, not proven UTC. The caller
must establish the source timezone independently. A date orders revisions
only after a separate, authorized canonical calculation assignment.
"""
import argparse
from datetime import datetime, timezone
import json
import os
from pathlib import Path
import re
import sys
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

NULL = "__OFFICE_NULL_REVIEW__"
DATE_FIELDS = ("gewijzigd", "aangemaakt", "calculatiedatum", "geopend")
REFERENCE_FIELDS = ("docnr", "projectnr", "offertenr", "calculatietitel")
MAX_HEADERS = 1000


class RevisionReviewError(ValueError):
    pass


def source_zone(name):
    if not isinstance(name, str) or not re.fullmatch(r"[A-Za-z0-9_+-]+(?:/[A-Za-z0-9_+-]+)*", name):
        raise RevisionReviewError("explicit_source_timezone_required")
    try:
        return ZoneInfo(name)
    except (ValueError, ZoneInfoNotFoundError):
        raise RevisionReviewError("unknown_source_timezone") from None


def normalize_modified(value, zone):
    """Distinguish missing, date-only, invalid, ambiguous and nonexistent times."""
    if value in ("", None, NULL):
        return None, "missing_modified"
    if not isinstance(value, str) or not re.fullmatch(r"[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}", value):
        return None, "unsupported_modified_format"
    try:
        local = datetime.fromisoformat(value)
        # Exclude default/sentinel Access dates rather than trusting them.
        if local.year < 1900:
            return None, "unsupported_modified_date"
        candidates = set()
        for fold in (0, 1):
            utc = local.replace(tzinfo=zone, fold=fold).astimezone(timezone.utc)
            if utc.astimezone(zone).replace(tzinfo=None) == local:
                candidates.add(utc)
    except (ValueError, OverflowError):
        return None, "invalid_modified_date"
    if len(candidates) != 1:
        return None, "ambiguous_local_time" if candidates else "nonexistent_local_time"
    return next(iter(candidates)).strftime("%Y-%m-%dT%H:%M:%SZ"), None


def review_metadata(tables, source_sha256, timezone_name):
    if not isinstance(source_sha256, str) or not re.fullmatch(r"[a-f0-9]{64}", source_sha256):
        raise RevisionReviewError("source_hash_required")
    zone = source_zone(timezone_name)
    specs = tables.get("dbspecs", [])
    if not specs or any(r.get("versie") != "29" for r in specs):
        raise RevisionReviewError("unsupported_source_version")
    headers = tables.get("calculaties", [])
    if not 1 <= len(headers) <= MAX_HEADERS:
        raise RevisionReviewError("unsupported_header_count")
    evidence = []
    issues = set()
    for index, row in enumerate(headers, 1):
        if any(field not in row for field in (*DATE_FIELDS, *REFERENCE_FIELDS)):
            raise RevisionReviewError("required_header_fields_missing")
        modified, issue = normalize_modified(row["gewijzigd"], zone)
        if issue:
            issues.add(issue)
        created, _ = normalize_modified(row["aangemaakt"], zone)
        if created and modified and created > modified:
            issues.add("modified_precedes_created")
        evidence.append({
            "header_ordinal": index,
            "raw_dates": {field: row[field] for field in DATE_FIELDS},
            "modified_at_utc": modified,
            "date_issue": issue,
            # Private hints, not trusted identifiers. Never print in CLI logs.
            "reference_hints": {field: row[field] for field in REFERENCE_FIELDS},
        })
    times = {row["modified_at_utc"] for row in evidence}
    if len(times) != 1:
        issues.add("conflicting_header_modified_dates")
    if len(headers) != 1:
        # Even identical timestamps do not prove all rows describe one revision.
        issues.add("multiple_header_scope_review_required")
    for field in REFERENCE_FIELDS:
        if len({r["reference_hints"][field] for r in evidence}) > 1:
            issues.add("conflicting_header_" + field)
    candidate = next(iter(times)) if not issues and len(times) == 1 else None
    return {
        "contract": "office-calc-access-revision-evidence-v1",
        "source_sha256": source_sha256,
        "source_timezone": timezone_name,
        "modified_origin": "embedded_modified" if candidate else None,
        "candidate_modified_at_utc": candidate,
        "date_status": "candidate" if candidate else "manual_review_required",
        "issues": sorted(issues),
        "header_evidence": evidence,
        "canonical_identity_verified": False,
        "canonical_import_performed": False,
        "import_approved": False,
    }


def scope_diagnostic(tables):
    """Private, non-authorizing inventory of source relationships.

    Compare full headers, not only their financial projection. Report counts
    and known column names only; never emit raw header or docnr values.
    A matching total or one header cannot prove document membership.
    """
    from collections import Counter

    names = ("calculaties", "data", "staart", "uren", "tarieven", "uittrekstaten")
    if any(name not in tables for name in names):
        raise RevisionReviewError("scope_tables_missing")
    headers = tables["calculaties"]
    if not 1 <= len(headers) <= MAX_HEADERS:
        raise RevisionReviewError("unsupported_header_count")
    fields = set(headers[0])
    if any(set(row) != fields for row in headers) or "docnr" not in fields:
        raise RevisionReviewError("header_shape_changed")
    different = sorted(field for field in fields
                       if len({r[field] for r in headers}) > 1)
    header_docnrs = {r["docnr"] for r in headers if r["docnr"] not in ("", NULL)}
    groups = {}
    for name in names:
        rows = tables[name]
        if any("docnr" not in r for r in rows):
            raise RevisionReviewError("scope_field_missing")
        ids = Counter(r["docnr"] for r in rows if r["docnr"] not in ("", NULL))
        groups[name] = {
            "rows": len(rows),
            "distinct_nonempty_docnr": len(ids),
            "missing_docnr": len(rows) - sum(ids.values()),
            "rows_matching_header_docnr": sum(n for k, n in ids.items() if k in header_docnrs),
            "group_sizes": sorted(ids.values(), reverse=True),
        }
    rate_rows = tables["tarieven"]
    if any("tariefgroep" not in r for r in rate_rows + tables["data"] + tables["uren"]):
        raise RevisionReviewError("rate_group_field_missing")
    rate_groups = Counter(r["tariefgroep"] for r in rate_rows if r["tariefgroep"] not in ("", NULL))
    missing_rate_refs = sum(r["tariefgroep"] not in rate_groups for r in tables["data"]
                            if r["tariefgroep"] not in ("", NULL))
    duplicate_rate_groups = sum(n > 1 for n in rate_groups.values())
    return {
        "contract": "office-calc-access-scope-diagnostic-v1",
        "header_count": len(headers),
        "distinct_full_headers": len({tuple(sorted(r.items())) for r in headers}),
        "differing_header_columns": different,
        "table_scope": groups,
        "missing_rate_references": missing_rate_refs,
        "duplicate_rate_groups": duplicate_rate_groups,
        "source_identity_verified": False,
        "canonical_import_performed": False,
        "import_approved": False,
    }


def read_scope_package(directory):
    from import_access_financial_review import read_verified_tables

    _, tables = read_verified_tables(directory, {
        "calculaties", "data", "staart", "uren", "tarieven", "uittrekstaten", "dbspecs"})
    specs = tables["dbspecs"]
    if not specs or any(r.get("versie") != "29" for r in specs):
        raise RevisionReviewError("unsupported_source_version")
    return scope_diagnostic(tables)


def read_package(directory, timezone_name):
    from import_access_financial_review import read_verified_tables

    manifest, tables = read_verified_tables(directory, {"dbspecs", "calculaties"})
    return review_metadata(tables, manifest["source"]["sha256"], timezone_name)


def public_summary(report):
    """Do not print raw reference hints, names or arbitrary raw source strings."""
    result = {k: v for k, v in report.items() if k != "header_evidence"}
    result["headers"] = [
        {"header_ordinal": r["header_ordinal"], "modified_at_utc": r["modified_at_utc"],
         "date_issue": r["date_issue"]} for r in report["header_evidence"]
    ]
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("review_directory", type=Path)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--source-timezone", help="Independently established IANA timezone; no default")
    mode.add_argument("--scope-only", action="store_true", help="Report private source relationship counts without values")
    args = parser.parse_args()
    if os.geteuid() == 0:
        print("CALC_REVISION_REVIEW_BLOCKED: nonroot_required", file=sys.stderr)
        return 2
    try:
        if args.scope_only:
            print(json.dumps(read_scope_package(args.review_directory), indent=2))
            return 0
        report = read_package(args.review_directory, args.source_timezone)
    except Exception:
        print("CALC_REVISION_REVIEW_BLOCKED: review_required", file=sys.stderr)
        return 2
    print(json.dumps(public_summary(report), indent=2))
    return 0 if report["date_status"] == "candidate" else 2


if __name__ == "__main__":
    sys.exit(main())
