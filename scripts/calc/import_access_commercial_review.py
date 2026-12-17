#!/usr/bin/env python3
"""Verify historical Access v29 tail evidence; never price a native draft.

This is a source-specific read-only reconciliation of stored amounts, not a
new commercial pricing method. Raw decimals stay unchanged. No writes or
approval, no inferred AK/profit/risk names, no commercial adjustment plug.
"""
import argparse
from decimal import Decimal, localcontext, ROUND_HALF_UP
import json
import os
from pathlib import Path
import re
import sys

NULL = "__OFFICE_NULL_REVIEW__"
PARTS = ("loon", "materiaal", "materieel", "onderaanneming", "stelpost")
FIELDS = ("recnr", "volgnr", "itemtype", "itemstyle", "aantal", "ehprijs",
          "percentage", *PARTS, "bedrag", "subtotaal", "totaal")
CONTRACT = "office-calc-access-commercial-evidence-v1"
EPSILON = Decimal("0.00000001")


class CommercialEvidenceError(ValueError):
    pass


def require(ok, code):
    if not ok:
        raise CommercialEvidenceError(code)


def value(row, key, optional=False):
    raw = row.get(key)
    if optional and raw in (NULL, ""):
        return Decimal(0)
    require(isinstance(raw, str) and len(raw) <= 64 and re.fullmatch(
        r"[+-]?[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]{1,3})?", raw), "numeric_field_required")
    n = Decimal(raw)
    require(0 <= n <= Decimal("1e12") and (not n or n.adjusted() >= -24), "numeric_range")
    return n


def close(a, b):
    # Absolute tolerance only for exported Access binary Double arithmetic;
    # never use it to change stored source decimals or native costs.
    require(abs(a - b) <= EPSILON, "source_trace_arithmetic_mismatch")


def cents(n):
    return n.quantize(Decimal("0.01"), rounding=ROUND_HALF_UP)


def fields_zero(row, keys):
    require(all(value(row, k, True) == 0 for k in keys), "unexpected_tail_value")


def trace(tables, digest):
    with localcontext() as ctx:
        ctx.prec = 70
        return _trace(tables, digest)


def _trace(tables, digest):
    require(isinstance(digest, str) and re.fullmatch(r"[a-f0-9]{64}", digest), "source_hash_required")
    specs = tables.get("dbspecs", [])
    require(specs and all(r.get("versie") == "29" for r in specs), "unsupported_version")
    headers = tables.get("calculaties", [])
    header_fields = ("totaalexclbtw", "totaalinclbtw", "btwhoog", "btwlaag", "btwcode", "btwmethode", "koers")
    require(1 <= len(headers) <= 1000 and all(tuple(r.get(k) for k in header_fields) ==
        tuple(headers[0].get(k) for k in header_fields) for r in headers), "conflicting_financial_headers")
    h = headers[0]
    require(value(h, "koers") == 1 and value(h, "btwmethode") == 0 and h.get("btwcode") == "2",
            "unsupported_tax_or_currency_basis")
    rows = tables.get("staart", [])
    require(6 <= len(rows) <= 1000 and all(set(FIELDS) <= set(r) for r in rows), "tail_shape")
    require(all(isinstance(r["volgnr"], str) and re.fullmatch(r"[0-9]{1,6}", r["volgnr"])
                and isinstance(r["recnr"], str) and r["recnr"] not in (NULL, "") for r in rows), "tail_order")
    require(len({r["recnr"] for r in rows}) == len(rows), "duplicate_tail_record")
    ordered = sorted(rows, key=lambda r: int(r["volgnr"]))
    order = [int(r["volgnr"]) for r in ordered]
    require(order[0] in (0, 1) and order == list(range(order[0], order[0] + len(order))), "tail_order")
    kinds = [r["itemtype"] for r in ordered]
    require(re.fullmatch(r"32(?:,1)*,4(?:,8)*,64,256,512,128", ",".join(kinds)), "unsupported_tail_sequence")
    base, subtotal, sale, high, low, gross = (ordered[kinds.index(k)] for k in ("32", "4", "64", "256", "512", "128"))
    base_parts = {k: value(base, k) for k in PARTS}
    direct = value(base, "totaal")
    close(sum(base_parts.values()), direct)
    fields_zero(base, ("aantal", "ehprijs", "percentage", "bedrag", "subtotaal"))
    accumulated = dict(base_parts)
    for r in ordered:
        fields_zero(r, ("aantal", "ehprijs"))
        if r["itemtype"] != "1":
            continue
        rate = value(r, "percentage")
        require(rate <= 1, "unsupported_rate")
        fields_zero(r, ("bedrag", "totaal"))
        contributions = {k: value(r, k, True) for k in PARTS}
        # A non-null component is explicit source evidence. Do not infer the
        # complete meaning of itemstyle flags from zero/absent components.
        for k, amount in contributions.items():
            if r[k] not in (NULL, ""):
                close(amount, base_parts[k] * rate)
            accumulated[k] += amount
        close(sum(contributions.values()), value(r, "subtotaal"))
    for k in PARTS:
        close(value(subtotal, k), accumulated[k])
    running = value(subtotal, "totaal")
    close(running, sum(accumulated.values()))
    fields_zero(subtotal, ("percentage", "bedrag", "subtotaal"))
    for r in ordered:
        if r["itemtype"] != "8":
            continue
        require(r["itemstyle"] == "32", "unsupported_cumulative_style")
        fields_zero(r, (*PARTS, "totaal"))
        rate, basis, markup = (value(r, k) for k in ("percentage", "bedrag", "subtotaal"))
        require(rate <= 1, "unsupported_rate")
        close(basis, running)
        close(markup, basis * rate)
        running += markup
    close(value(sale, "totaal"), running)
    fields_zero(sale, (*PARTS, "percentage", "bedrag", "subtotaal"))
    # The three observed sources are entirely high-rate or zero basis for low.
    # Mixed rates / exempt bases need their own mapping and are not guessed.
    for r, k, basis in ((high, "btwhoog", running), (low, "btwlaag", Decimal(0))):
        require(r["itemstyle"] == "32", "unsupported_vat_style")
        fields_zero(r, (*PARTS, "totaal"))
        rate = value(r, "percentage")
        require(0 <= rate <= 1 and rate == value(h, k), "vat_rate_mismatch")
        close(value(r, "bedrag"), basis)
        require(value(r, "subtotaal") == cents(basis * rate), "vat_amount_mismatch")
    vat = value(high, "subtotaal") + value(low, "subtotaal")
    close(value(gross, "subtotaal"), vat)
    close(value(gross, "bedrag"), cents(running))
    close(value(gross, "totaal"), running + vat)
    fields_zero(gross, (*PARTS, "percentage"))
    close(value(h, "totaalexclbtw"), cents(running))
    close(value(h, "totaalinclbtw"), cents(running + vat))
    return {
        "contract": CONTRACT, "source_sha256": digest,
        "tail_rows": [{k: r[k] for k in FIELDS} for r in ordered],
        "raw_header_amounts": {k: h[k] for k in header_fields},
        "direct_source_decimal": base["totaal"],
        "sales_source_decimal": sale["totaal"],
        "sale_ex_vat_display": format(cents(running), "f"),
        "vat_display": format(vat, ".2f"),
        "sale_incl_vat_display": format(cents(running + vat), "f"),
        "source_commercial_trace_reconciled": True,
        "native_commercial_binding_verified": False,
        "source_identity_verified": False,
        "canonical_import_performed": False, "import_approved": False,
    }


def summary(result):
    return {"contract": CONTRACT, "tail_row_count": len(result["tail_rows"]),
            **{k: result[k] for k in ("source_commercial_trace_reconciled",
                 "native_commercial_binding_verified", "source_identity_verified",
                 "canonical_import_performed", "import_approved")}}


def read_package(directory):
    from import_access_financial_review import read_verified_tables, diagnostic
    manifest, tables = read_verified_tables(directory, {
        "dbspecs", "calculaties", "data", "staart", "uren", "tarieven"})
    require(diagnostic(tables)["numeric_hypothesis_matches"], "financial_diagnostic_failed")
    return trace(tables, manifest["source"]["sha256"])


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("review_directory", type=Path)
    args = parser.parse_args()
    if os.geteuid() == 0:
        print("CALC_COMMERCIAL_REVIEW_BLOCKED: nonroot_required", file=sys.stderr)
        return 2
    try:
        print(json.dumps(summary(read_package(args.review_directory)), indent=2))
    except CommercialEvidenceError as e:
        print("CALC_COMMERCIAL_REVIEW_BLOCKED: " + str(e), file=sys.stderr)
        return 2
    except Exception:
        print("CALC_COMMERCIAL_REVIEW_BLOCKED: source_review_required", file=sys.stderr)
        return 2
    return 0


if __name__ == "__main__":
    sys.exit(main())
