#!/usr/bin/env python3
"""Build a narrow native direct-cost candidate from a private v29 review.

Never discard source records, infer a Deal, write canonical data or authorize
an import. The existing immutable package remains the source of headings,
texts, unit/rate references, exact tail and all other unprojected properties.
"""
import argparse
from decimal import Decimal, localcontext
import json
import os
from pathlib import Path
import re
import sys

from import_access_financial_review import (NULL, diagnostic, number, rounded,
                                            unique, read_verified_tables)
from import_access_revision_review import scope_diagnostic

CONTRACT = "office-calc-access-native-candidate-v1"
MAPPING = "access-v29-simple-direct-candidate-v1"
COSTS = ("labor", "material", "equipment", "subcontract", "other")
COLUMNS = dict(zip(COSTS, ("labour_unit_cost", "material_unit_cost",
                          "equipment_unit_cost", "subcontracting_unit_cost",
                          "other_unit_cost")))


class CandidateError(ValueError):
    pass


def require(condition, reason):
    if not condition:
        raise CandidateError(reason)


def exact(value, places, whole=18):
    """No truncation, residual balancing or binary Double normalization."""
    require(isinstance(value, Decimal) and value.is_finite()
            and 0 <= value < Decimal(10) ** whole, "native_numeric_range")
    normalized = value.quantize(Decimal(1).scaleb(-places))
    require(normalized == value, "native_decimal_precision")
    return format(normalized, "f")


def text(row, key, limit):
    value = row.get(key)
    require(isinstance(value, str) and value not in ("", NULL)
            and bool(value.strip()) and len(value.encode("utf-8")) <= limit,
            "source_description_or_unit_required")
    return value


def candidate(tables, digest):
    with localcontext() as ctx:
        ctx.prec = 70
        return _candidate(tables, digest)


def _candidate(tables, digest):
    require(isinstance(digest, str) and re.fullmatch(r"[a-f0-9]{64}", digest),
            "source_hash_required")
    financial = diagnostic(tables)
    require(financial["numeric_hypothesis_matches"], "financial_diagnostic_failed")
    require(set(financial["mapping_blockers"]) <= {"unverified_document_scope"},
            "unsupported_financial_mapping")
    scope = scope_diagnostic(tables)
    require(scope["header_count"] == 1, "single_header_required")
    h = tables["calculaties"][0]
    doc = h["docnr"]
    require(doc not in ("", NULL), "header_docnr_required")
    for table in ("data", "staart", "uren"):
        require(all(r["docnr"] == doc for r in tables[table]), "core_document_scope_unresolved")
    require(not tables["uittrekstaten"], "quantity_reference_mapping_required")
    # Some v29 exports have no rekenstring column at all. The verified
    # CSV reader checks the full header and row shape; distinguish that
    # source layout from a missing value in an otherwise present column.
    # Other references still require explicit empty/NULL values, and any
    # populated formula remains unsupported. Never infer a formula.
    formula_columns = {"rekenstring" in row for row in tables["data"]}
    require(len(formula_columns) == 1, "inconsistent_formula_column")
    formula_column_present = True in formula_columns
    require(scope["table_scope"]["tarieven"]["distinct_nonempty_docnr"] == 1
            and not scope["table_scope"]["tarieven"]["missing_docnr"]
            and not scope["duplicate_rate_groups"]
            and not scope["missing_rate_references"], "rate_scope_unresolved")
    rates = {r["tariefgroep"]: number(r, "tarief") for r in tables["tarieven"]}

    # Restricted candidate: the entire stored sales amount is taxed at the
    # high rate, all priced leaves use the same code as the header. No
    # mixed-VAT semantic mapping is implied.
    high, low = (unique(tables["staart"], "itemtype", k) for k in ("256", "512"))
    vat_rate = number(h, "btwhoog")
    sale = number(h, "totaalexclbtw")
    incl = number(h, "totaalinclbtw")
    require(number(h, "btwmethode") == 0 and h["btwcode"] == "2"
            and 0 < vat_rate <= 1 and number(high, "percentage") == vat_rate
            and rounded(number(high, "bedrag")) == rounded(sale)
            and number(low, "bedrag") == 0 and number(low, "subtotaal") == 0
            and rounded(number(high, "subtotaal")) == rounded(sale * vat_rate)
            and rounded(incl - sale) == rounded(number(high, "subtotaal")),
            "vat_scope_mapping_required")
    vat = exact(vat_rate * 100, 2, 3)

    pairs = []
    nonfinancial_ordinals = []
    for ordinal, row in enumerate(tables["data"], 1):
        if row["rectype"] != "0":
            nonfinancial_ordinals.append(ordinal)
            continue
        if row["aantal"] in ("", NULL) or row["kosteneh"] in ("", NULL):
            require(all(number(row, k, True) == 0 for k in
                        ("aantal", "prijs", "kosteneh", "norm", "minuten")),
                    "incomplete_priced_leaf")
            nonfinancial_ordinals.append(ordinal)
            continue
        require(all(number(row, k) == 0 for k in
                    ("materieel", "onderaanneming", "stelpost", "vastbedrag")),
                "special_cost_class_mapping_required")
        require(all(row.get(k) in ("", NULL) for k in
                    ("recref", "objref", "usref", "celref", "postsoort"))
                and (not formula_column_present or row.get("rekenstring") in ("", NULL)),
                "complex_rule_mapping_required")
        require(all(number(row, k, True) == 0 for k in
                    ("usaantal", "elaantal", "verbruik", "tarief", "procent",
                     "afrgtl", "hvhmrg1", "hvhmrg2", "prsmrg1", "prsmrg2")),
                "complex_quantity_or_price_mapping_required")
        require(row["btwcode"] == h["btwcode"], "mixed_line_vat_code")
        qty, norm, rate = number(row, "aantal"), number(row, "norm", True), rates[row["tariefgroep"]]
        price, total_per_unit = number(row, "prijs", True), number(row, "kosteneh")
        require(qty > 0 and norm * 60 == number(row, "minuten", True),
                "source_quantity_or_norm_mismatch")
        require(total_per_unit == price + norm * rate, "source_unit_cost_mismatch")
        description, unit = text(row, "omschrijving", 4096), text(row, "eenheid", 32)
        values = {k: Decimal(0) for k in COSTS}
        values["labor"], values["material"] = norm * rate, price
        quantity = exact(qty, 4, 6)
        unit_costs = {COLUMNS[k]: exact(v, 4, 8) for k, v in values.items()}
        hours = exact(qty * norm, 4, 8)
        labor = {"norm": exact(norm, 4, 8) if norm else None,
                 "hours": hours if norm else None,
                 "hourly_rate": exact(rate, 4, 8) if norm else None,
                 "driver": "norm" if norm else None}
        key = "data:" + str(ordinal)
        native = {"line_type": "item", "description": description, "unit": unit,
                  "quantity": quantity, **unit_costs,
                  **{"calc_labor_" + k: v for k, v in labor.items()},
                  "source_details": json.dumps({"_office_rule_v1": {
                      "type": "normal", "vat_percent": vat}}, separators=(",", ":"))}
        evidence = {"source_key": key, "quantity": quantity, "unit": unit,
                    "rule_type": "normal", "vat_percent": vat,
                    "entered_component_totals": {k: exact(qty * v, 8) for k, v in values.items()},
                    "direct_total": exact(qty * total_per_unit, 8), "option_total": "0",
                    "labor_hours": hours, "labor_norm": labor["norm"],
                    "labor_hourly_rate": labor["hourly_rate"], "labor_driver": labor["driver"]}
        pairs.append({"source_key": key, "row": native, "evidence": evidence})

    base = unique(tables["staart"], "itemtype", "32")
    require(len(pairs) == financial["leaf_hypothesis_rows"] and 0 < len(pairs) <= 10000,
            "source_leaf_count_mismatch")
    require(number(base, "stelpost") == 0, "allowance_mapping_required")
    totals = {"component_totals": {
        "labor": exact(number(base, "loon"), 8),
        "material": exact(number(base, "materiaal"), 8),
        "equipment": exact(number(base, "materieel"), 8),
        "subcontract": exact(number(base, "onderaanneming"), 8),
        "other": "0"},
        "direct_total": exact(number(base, "totaal"), 8),
        "options_total": "0", "labor_hours": exact(number(h, "totaaluren"), 4, 8),
        "option_labor_hours": "0"}
    # Exact check against independently stored control totals, before
    # sending the candidate through the native PHP calculation gate.
    for k in COSTS:
        require(sum(Decimal(p["evidence"]["entered_component_totals"][k]) for p in pairs)
                == Decimal(totals["component_totals"][k]), "exact_component_total_mismatch")
    require(sum(Decimal(p["evidence"]["direct_total"]) for p in pairs) == Decimal(totals["direct_total"])
            and sum(Decimal(p["evidence"]["labor_hours"]) for p in pairs) == Decimal(totals["labor_hours"]),
            "exact_source_total_mismatch")
    return {
        "contract": CONTRACT, "mapping_version": MAPPING, "source_sha256": digest,
        "pairs": pairs, "source_totals": totals,
        "source_row_count": len(tables["data"]),
        "unprojected_data_ordinals": nonfinancial_ordinals,
        "rate_scope": "file_level_candidate_only",
        "source_rekenstring_column_present": formula_column_present,
        "source_identity_verified": False, "source_rule_semantics_verified": False,
        "commercial_reconciled": False,
        "canonical_import_performed": False, "import_approved": False,
    }


def candidate_with_commercial(tables, digest):
    # Both sections are derived from the same verified immutable package.
    # This is an import preview, not a native commercial price calculation.
    from import_access_commercial_review import trace

    report = candidate(tables, digest)
    commercial = trace(tables, digest)
    require(Decimal(commercial["direct_source_decimal"]) == Decimal(report["source_totals"]["direct_total"]),
            "commercial_direct_source_mismatch")
    report["source_commercial_evidence"] = commercial
    return report


def read_candidate(directory, with_commercial=False):
    manifest, tables = read_verified_tables(directory, {
        "dbspecs", "calculaties", "data", "staart", "uren", "tarieven", "uittrekstaten"})
    mapper = candidate_with_commercial if with_commercial else candidate
    return mapper(tables, manifest["source"]["sha256"])


def summary(report):
    return {"contract": CONTRACT, "status": "native_direct_candidate_prepared",
            "source_row_count": report["source_row_count"],
            "priced_candidate_rows": len(report["pairs"]),
            "unprojected_source_rows": len(report["unprojected_data_ordinals"]),
            "source_commercial_trace_attached": "source_commercial_evidence" in report,
            "source_rekenstring_column_present": report["source_rekenstring_column_present"],
            "commercial_reconciled": False, "source_identity_verified": False,
            "canonical_import_performed": False, "import_approved": False}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("review_directory", type=Path)
    parser.add_argument("--private-payload", action="store_true",
                        help="Confidential native-gate payload; pipe directly to authorized local checker")
    parser.add_argument("--with-commercial-trace", action="store_true",
                        help="Include the independently checked original commercial tail in the private preview")
    args = parser.parse_args()
    if os.geteuid() == 0 or (args.private_payload and sys.stdout.isatty()):
        print("CALC_NATIVE_CANDIDATE_BLOCKED: private_nonroot_pipeline_required", file=sys.stderr)
        return 2
    try:
        report = read_candidate(args.review_directory, args.with_commercial_trace)
    except CandidateError as e:
        print("CALC_NATIVE_CANDIDATE_BLOCKED: " + str(e), file=sys.stderr)
        return 2
    except Exception:
        print("CALC_NATIVE_CANDIDATE_BLOCKED: source_review_required", file=sys.stderr)
        return 2
    print(json.dumps(report if args.private_payload else summary(report), indent=2))
    return 0


if __name__ == "__main__":
    sys.exit(main())

