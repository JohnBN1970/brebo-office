#!/usr/bin/env python3
"""Private, read-only financial source diagnostic for Access review v29.

This is evidence for mapping, not an import, valuation or approval. Keep the
original raw reader package, including nulls, all rows and source precision.
No database, network, or canonical writes. Never put real input/output in Git.
"""
import argparse
from collections import Counter
import csv
from decimal import Decimal, ROUND_HALF_UP, localcontext
import io
import json
import os
from pathlib import Path
import re
import sys

NULL = "__OFFICE_NULL_REVIEW__"
COMPONENTS = ("loon", "materiaal", "materieel", "onderaanneming", "stelpost", "vastbedrag")
HEADER = ("totaaluren", "totaalexclbtw", "totaalinclbtw", "btwhoog", "btwlaag", "btwgeen", "btwcode", "btwmethode", "koers")
KNOWN_TAIL = {"1", "4", "8", "32", "64", "128", "256", "512"}
KNOWN_ROWS = {"0", "4", "5", "8", "16"}


class FinancialReviewError(ValueError):
    pass


def number(row, field, optional=False):
    v = row.get(field)
    if optional and v in (NULL, ""):
        return Decimal(0)
    if not isinstance(v, str) or len(v) > 64 or not re.fullmatch(
            r"[+-]?[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]{1,3})?", v):
        raise FinancialReviewError("invalid_or_missing_numeric_field:" + field)
    d = Decimal(v)
    if abs(d) > Decimal("1e14") or (d and d.adjusted() < -24):
        raise FinancialReviewError("numeric_range:" + field)
    return d


def rounded(value, places="0.01"):
    return value.quantize(Decimal(places), rounding=ROUND_HALF_UP)


def unique(rows, field, value):
    candidates = [r for r in rows if r.get(field) == value]
    if len(candidates) != 1:
        raise FinancialReviewError("ambiguous_control:" + field + ":" + value)
    return candidates[0]


def diagnostic(tables):
    """Report hypotheses and discrepancies, never generate canonical rows."""
    with localcontext() as ctx:
        ctx.prec = 70
        return _diagnostic(tables)


def _diagnostic(tables):
    required = {"dbspecs", "calculaties", "data", "staart", "uren", "tarieven"}
    if not required.issubset(tables):
        raise FinancialReviewError("required_tables_missing")
    if not tables["dbspecs"] or any(r.get("versie") != "29" for r in tables["dbspecs"]):
        raise FinancialReviewError("unsupported_source_version")
    headers = tables["calculaties"]
    if not headers:
        raise FinancialReviewError("header_missing")
    if any(tuple(r.get(k) for k in ("docnr", *HEADER)) !=
           tuple(headers[0].get(k) for k in ("docnr", *HEADER)) for r in headers):
        raise FinancialReviewError("multiple_financial_header_scopes")
    h = headers[0]  # reference for comparison only, not a document choice
    for field in HEADER:
        number(h, field)
    if number(h, "koers") != 1:
        raise FinancialReviewError("unsupported_currency_factor")
    rates = {}
    for r in tables["tarieven"]:
        key = r.get("tariefgroep")
        if not key or key in ("", NULL) or key in rates or number(r, "uurtarief") != 1:
            raise FinancialReviewError("ambiguous_or_unsupported_rate")
        rates[key] = number(r, "tarief")
    base = unique(tables["staart"], "itemtype", "32")
    excl = unique(tables["staart"], "itemtype", "64")
    incl = unique(tables["staart"], "itemtype", "128")
    if any(r.get("itemtype") not in KNOWN_TAIL for r in tables["staart"]):
        raise FinancialReviewError("unknown_tail_type")
    seen = set()
    parts = dict.fromkeys(COMPONENTS, Decimal(0))
    hours = direct = Decimal(0)
    blocks = Counter()
    mismatches = Counter()
    count = 0
    for r in tables["data"]:
        key = r.get("recnr")
        if not key or key in ("", NULL) or key in seen:
            raise FinancialReviewError("ambiguous_source_record")
        seen.add(key)
        kind = r.get("rectype")
        if kind not in KNOWN_ROWS:
            raise FinancialReviewError("unknown_row_type")
        # Types 4/5 can hold derived heading costs. Test the leaf hypothesis
        # only; preserve their original records, do not treat as new costs.
        if kind != "0":
            continue
        q = number(r, "aantal", True)
        price = number(r, "prijs", True)
        norm = number(r, "norm", True)
        minute = number(r, "minuten", True)
        cost = number(r, "kosteneh", True)
        if r["kosteneh"] in ("", NULL) or r["aantal"] in ("", NULL):
            if q or price or norm or minute or cost:
                blocks["incomplete_financial_leaf"] += 1
            continue
        count += 1
        if q <= 0 or price < 0 or cost < 0 or norm < 0:
            blocks["signed_or_nonpositive_native_values"] += 1
        if number(r, "wfa") != 1 or number(r, "wfm") != 1 or number(r, "tarief", True) != 0 or number(r, "procent", True) != 0:
            blocks["unsupported_factor_or_override"] += 1
        flags = [k for k in ("materieel", "onderaanneming", "stelpost", "vastbedrag") if number(r, k) != 0]
        if len(flags) > 1 or any(number(r, k) not in (0, 1) for k in ("materieel", "onderaanneming", "stelpost", "vastbedrag")):
            raise FinancialReviewError("ambiguous_cost_class")
        if norm and r.get("tariefgroep") not in rates:
            raise FinancialReviewError("labor_rate_missing")
        rate = rates.get(r.get("tariefgroep"), Decimal(0))
        labor = norm * rate
        if rounded(norm * 60 - minute, "0.00000001") != 0:
            mismatches["norm_minutes"] += 1
        # Compare unit decomposition at a small diagnostic tolerance for
        # binary Double export tails; do NOT normalize stored source values.
        if rounded(cost - price - labor, "0.00000001") != 0:
            mismatches["unit_cost_decomposition"] += 1
        if any(rounded(v - rounded(v, "0.0001"), "0.00000001") != 0 for v in (q, price, norm, labor, cost)):
            blocks["native_four_decimal_precision"] += 1
        parts["loon"] += q * labor
        parts[flags[0] if flags else "materiaal"] += q * price
        direct += q * cost
        hours += q * norm

    # The v29 tail has no separate fixed-cost column. Never fabricate one.
    source_parts = {k: number(base, k, True) for k in COMPONENTS if k != "vastbedrag"}
    checks = {k: rounded(parts[k]) == rounded(source_parts[k]) for k in source_parts}
    checks["no_unrepresented_fixed_cost"] = parts["vastbedrag"] == 0
    checks["direct"] = rounded(direct) == rounded(number(base, "totaal"))
    checks["component_sum"] = rounded(sum(parts.values())) == rounded(direct)
    checks["source_component_sum"] = rounded(sum(source_parts.values())) == rounded(number(base, "totaal"))
    checks["hours"] = rounded(hours) == rounded(number(h, "totaaluren"))
    # Uren table also contains an aggregate, not just individual rate rows.
    rate_hours = [r for r in tables["uren"] if r.get("tariefgroep") not in (None, "", NULL)]
    aggregate_hours = [r for r in tables["uren"] if r.get("tariefgroep") in (None, "", NULL)]
    if len(aggregate_hours) != 1:
        raise FinancialReviewError("ambiguous_hours_total")
    checks["hours_by_rate"] = rounded(sum(number(r, "aantal") for r in rate_hours)) == rounded(hours)
    checks["hours_aggregate"] = rounded(number(aggregate_hours[0], "aantal")) == rounded(hours)
    checks["labor_by_rate"] = rounded(sum(number(r, "bedrag") for r in rate_hours)) == rounded(parts["loon"])
    checks["labor_aggregate"] = rounded(number(aggregate_hours[0], "bedrag")) == rounded(parts["loon"])
    # The stored tail contains both costs, markups and subtotal rows.
    # This is an independent aggregate reconciliation, not a proof of
    # individual markup semantics or approval of native commercial mapping.
    markup = sum(number(r, "subtotaal", True) for r in tables["staart"] if r["itemtype"] in ("1", "8"))
    vat = sum(number(r, "subtotaal", True) for r in tables["staart"] if r["itemtype"] in ("256", "512"))
    checks["tail_ex_vat"] = rounded(number(base, "totaal") + markup) == rounded(number(excl, "totaal"))
    checks["header_ex_vat"] = rounded(number(excl, "totaal")) == rounded(number(h, "totaalexclbtw"))
    checks["tail_incl_vat"] = rounded(number(excl, "totaal") + vat) == rounded(number(incl, "totaal"))
    checks["header_incl_vat"] = rounded(number(incl, "totaal")) == rounded(number(h, "totaalinclbtw"))
    if len(headers) != 1:
        blocks["multiple_header_records"] += 1
    if any(r.get("docnr") != h.get("docnr") for t in ("data", "staart", "tarieven") for r in tables[t]):
        blocks["unverified_document_scope"] += 1
    return {
        "contract": "office-calc-access-financial-diagnostic-v1",
        "leaf_hypothesis_rows": count,
        "record_types": dict(Counter(r["rectype"] for r in tables["data"])),
        "checks_at_display_precision": checks,
        "numeric_hypothesis_matches": all(checks.values()) and not mismatches,
        "row_mismatches": dict(mismatches),
        "mapping_blockers": dict(blocks),
        "canonical_import_performed": False,
        "import_approved": False,
        "source_identity_verified": False,
    }


def read_verified_tables(directory, selected_tables=None):
    # Reuse the existing private source review and content-hash contract.
    import import_access_preview as preview
    import import_access_archive as archive

    if directory.is_symlink() or directory.resolve().is_relative_to(preview.REPO):
        raise FinancialReviewError("private_workspace_required")
    manifest_path = directory / "manifest.json"
    if manifest_path.is_symlink() or manifest_path.stat().st_mode & 0o077:
        raise FinancialReviewError("private_manifest_required")
    archive.private_directory(directory)
    if manifest_path.stat().st_size > 2 * 1024 ** 2:
        raise FinancialReviewError("manifest_size")
    source = json.loads(manifest_path.read_text(encoding="utf-8"))["source"]
    manifest = archive.verify_cache(directory, source["sha256"])
    if manifest.get("null_marker") != NULL:
        raise FinancialReviewError("unsupported_null_marker")
    tables = {}
    csv.field_size_limit(preview.MAX_OUTPUT)
    for t in manifest["tables"]:
        name = t["table"]
        if selected_tables is not None and name not in selected_tables:
            continue
        if name in tables:
            raise FinancialReviewError("duplicate_table")
        raw = (directory / t["file"]).read_bytes()
        if preview.sha(raw) != t["sha256"]:
            raise FinancialReviewError("source_changed")
        columns, rows = preview.count_rows(raw, str(t["rows"]))
        if columns != t["columns"]:
            raise FinancialReviewError("columns_changed")
        tables[name] = list(csv.DictReader(io.StringIO(preview.decode(raw), newline=""), strict=True))
        if len(tables[name]) != rows:
            raise FinancialReviewError("row_count_changed")
    if selected_tables is not None and set(tables) != set(selected_tables):
        raise FinancialReviewError("required_tables_missing")
    return manifest, tables


def read_package(directory):
    manifest, tables = read_verified_tables(directory)
    result = diagnostic(tables)
    # This is the verified stored copy identity, not proof of document scope
    # or authenticity of the source records.
    result["review_package_sha256"] = manifest["source"]["sha256"]
    return result


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("review_directory", type=Path)
    args = parser.parse_args()
    if os.geteuid() == 0:
        print("CALC_FINANCIAL_DIAGNOSTIC_BLOCKED: nonroot_required", file=sys.stderr)
        return 2
    try:
        report = read_package(args.review_directory)
    except Exception:
        # Never put private source values, filesystem paths or parser errors
        # containing customer information into shared logs.
        print("CALC_FINANCIAL_DIAGNOSTIC_BLOCKED: review_required", file=sys.stderr)
        return 2
    print(json.dumps(report, indent=2))
    return 0 if report["numeric_hypothesis_matches"] else 2


if __name__ == "__main__":
    sys.exit(main())
