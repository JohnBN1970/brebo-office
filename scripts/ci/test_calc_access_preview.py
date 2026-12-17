#!/usr/bin/env python3
"""Synthetic reader contract: no real customer data or MDB dependency in CI."""
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest

spec = importlib.util.spec_from_file_location("calc_review", Path(__file__).resolve().parents[1] / "calc/import_access_preview.py")
mod = importlib.util.module_from_spec(spec)
spec.loader.exec_module(mod)


class FixtureReader:
    def __init__(self, *, inventory=b"Data\nTarieven\n", raw=b'ID,Prijs,Notitie\n1,12.3400,"regel 1\nregel 2"\n',
                 count=b"1\n", tamper=False, failure=False):
        self.inventory, self.raw, self.count = inventory, raw, count
        self.tamper, self.failure, self.calls = tamper, failure, []

    def run(self, tool, args, directory):
        self.calls.append((tool, args))
        if tool == "mdb-tables":
            if args == ["--version"]:
                return b"fixture reader 1.0\n"
            if "-t" in args:
                return b"Extern\n" if "linkedtable" in args else b"Query A\n"
            return self.inventory
        if tool == "mdb-schema":
            return b"CREATE TABLE [Data] ([ID] Long, [Prijs] Currency, [Notitie] Memo);\n"
        if tool == "mdb-count":
            return self.count
        if tool == "mdb-export":
            if self.failure:
                raise mod.ReviewError("calc_reader_warning_or_failure")
            if self.tamper:
                copy = Path(args[-2])
                copy.chmod(0o600)
                copy.write_bytes(copy.read_bytes() + b"x")
            return self.raw
        raise AssertionError(tool)


class ReviewTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        self.source = self.root / "fixture.calc"
        # Deliberately only a fake signature, not a real Jet DB.
        self.data = b"\x00\x01\x00\x00Standard Jet DB\x00" + b"\x00" * 100
        self.source.write_bytes(self.data)
        self.output = self.root / "review"

    def test_complete_private_review(self):
        reader = FixtureReader()
        result = mod.review(self.source, self.output, reader)
        self.assertEqual(self.source.read_bytes(), self.data)
        self.assertEqual((self.output / "source.calc").read_bytes(), self.data)
        self.assertEqual(result["source"]["sha256"], mod.sha(self.data))
        self.assertEqual(result["status"], "mapping_review_required")
        self.assertFalse(result["canonical_import_performed"])
        self.assertFalse(result["totals_reconciled"])
        self.assertEqual(result["linked_tables_not_read"], ["Extern"])
        self.assertEqual(result["queries_not_executed"], ["Query A"])
        self.assertEqual([x["rows"] for x in result["tables"]], [1, 1])
        self.assertEqual((self.output / "table-0001.raw-csv").read_bytes(), reader.raw)
        self.assertEqual(json.loads((self.output / "manifest.json").read_text()), result)
        self.assertEqual(self.output.stat().st_mode & 0o777, 0o700)
        self.assertTrue(all(p.stat().st_mode & 0o777 == 0o400 for p in self.output.iterdir()))
        exports = [args for tool, args in reader.calls if tool == "mdb-export"]
        self.assertEqual([a[-1] for a in exports], ["Data", "Tarieven"])
        self.assertTrue(all(a[-2] == str(self.output / "source.calc") for a in exports))
        self.assertTrue(all("--bin" in a and "hex" in a and "--null" in a for a in exports))
        with self.assertRaisesRegex(mod.ReviewError, "output_exists"):
            mod.review(self.source, self.output, reader)

    def test_invalid_sources_do_not_publish_package(self):
        cases = [
            (FixtureReader(inventory=b"Data\ndata\n"), "duplicate_table"),
            (FixtureReader(inventory=b"--version\n"), "name_requires_review"),
            (FixtureReader(inventory=b"Extern\n"), "linked_table_not_read"),
            (FixtureReader(count=b"2\n"), "row_count_mismatch"),
            (FixtureReader(raw=b"A,B\n1\n"), "csv_shape_invalid"),
            (FixtureReader(raw=b"A,A\n1,2\n"), "csv_header_invalid"),
            (FixtureReader(raw=b"A\n\xff\n"), "invalid_utf8"),
            (FixtureReader(tamper=True), "source_changed"),
            (FixtureReader(failure=True), "warning_or_failure"),
        ]
        for reader, reason in cases:
            with self.subTest(reason=reason):
                with self.assertRaisesRegex(mod.ReviewError, reason):
                    mod.review(self.source, self.output, reader)
                self.assertFalse(self.output.exists())
                self.assertEqual(self.source.read_bytes(), self.data)

    def test_source_and_output_guards(self):
        self.source.write_bytes(b"not an access file" * 2)
        with self.assertRaisesRegex(mod.ReviewError, "jet_signature_required"):
            mod.review(self.source, self.output, FixtureReader())
        self.source.write_bytes(self.data)
        linked = self.root / "linked.calc"
        linked.symlink_to(self.source)
        with self.assertRaisesRegex(mod.ReviewError, "symlink_not_allowed"):
            mod.review(linked, self.output, FixtureReader())
        with self.assertRaisesRegex(mod.ReviewError, "private_workspace_required"):
            mod.review(self.source, mod.REPO / "must-not-create", FixtureReader())
        self.root.chmod(0o755)
        with self.assertRaisesRegex(mod.ReviewError, "directory_permissions"):
            mod.review(self.source, self.output, FixtureReader())
        self.root.chmod(0o700)
        self.assertFalse(self.output.exists())



financial_spec = importlib.util.spec_from_file_location(
    "financial_review", Path(__file__).resolve().parents[1] / "calc/import_access_financial_review.py")
financial = importlib.util.module_from_spec(financial_spec)
financial_spec.loader.exec_module(financial)


class FinancialReviewTests(unittest.TestCase):
    def fixture(self):
        null = financial.NULL
        def row(**changes):
            return dict({
                "recnr": "1", "docnr": "different", "rectype": "0",
                "aantal": "2", "prijs": "3", "norm": "0.5",
                "minuten": "30", "kosteneh": "23", "tariefgroep": "labor",
                "wfa": "1", "wfm": "1", "tarief": "0", "procent": "0",
                "materieel": "0", "onderaanneming": "0", "stelpost": "0",
                "vastbedrag": "0",
            }, **changes)
        return {
            "dbspecs": [{"versie": "29"}],
            "calculaties": [{
                "docnr": "header", "totaaluren": "1",
                "totaalexclbtw": "61.60", "totaalinclbtw": "74.54",
                "btwhoog": "0.21", "btwlaag": "0.09", "btwgeen": "0",
                "btwcode": "2", "btwmethode": "0", "koers": "1",
            }],
            "data": [
                row(),
                row(recnr="2", aantal="1", prijs="10", kosteneh="10",
                    norm=null, minuten=null, materieel="1"),
                row(recnr="3", rectype="4", aantal="2", kosteneh="23"),
                row(recnr="4", aantal="7", prijs="100", kosteneh=null,
                    norm=null, minuten=null),
            ],
            "staart": [
                {"itemtype": "32", "docnr": "tail", "totaal": "56",
                 "loon": "40", "materiaal": "6", "materieel": "10",
                 "onderaanneming": "0", "stelpost": "0"},
                {"itemtype": "1", "docnr": "tail", "subtotaal": "5.60"},
                {"itemtype": "4", "docnr": "tail", "totaal": "61.60"},
                {"itemtype": "64", "docnr": "tail", "totaal": "61.60"},
                {"itemtype": "256", "docnr": "tail", "subtotaal": "12.94"},
                {"itemtype": "512", "docnr": "tail", "subtotaal": "0"},
                {"itemtype": "128", "docnr": "tail", "totaal": "74.54"},
            ],
            "uren": [
                {"tariefgroep": "labor", "aantal": "1", "bedrag": "40"},
                {"tariefgroep": null, "aantal": "1", "bedrag": "40"},
            ],
            "tarieven": [
                {"docnr": "rates", "tariefgroep": "labor",
                 "tarief": "40", "uurtarief": "1"}
            ],
        }

    def test_numeric_hypothesis_preserves_blockers(self):
        t = self.fixture()
        t["calculaties"].append(dict(t["calculaties"][0]))
        r = financial.diagnostic(t)
        self.assertTrue(r["numeric_hypothesis_matches"])
        self.assertTrue(all(r["checks_at_display_precision"].values()))
        self.assertEqual(r["leaf_hypothesis_rows"], 2)
        self.assertEqual(r["mapping_blockers"], {
            "incomplete_financial_leaf": 1,
            "multiple_header_records": 1,
            "unverified_document_scope": 1,
        })
        self.assertFalse(r["canonical_import_performed"])
        self.assertFalse(r["import_approved"])
        self.assertFalse(r["source_identity_verified"])

    def test_discrepancies_and_native_precision(self):
        t = self.fixture()
        t["data"][0]["aantal"] = "2.00001"
        r = financial.diagnostic(t)
        self.assertTrue(r["numeric_hypothesis_matches"])
        self.assertEqual(r["mapping_blockers"]["native_four_decimal_precision"], 1)
        t["data"][0]["prijs"] = "-3"
        r = financial.diagnostic(t)
        self.assertFalse(r["numeric_hypothesis_matches"])
        self.assertEqual(r["mapping_blockers"]["signed_or_nonpositive_native_values"], 1)
        self.assertEqual(r["row_mismatches"]["unit_cost_decomposition"], 1)
        t = self.fixture()
        t["staart"][1]["subtotaal"] = "1.00"
        self.assertFalse(financial.diagnostic(t)["checks_at_display_precision"]["tail_ex_vat"])

    def test_ambiguous_or_missing_data_fails_closed(self):
        for mutate in (
            lambda t: t["calculaties"].append(dict(t["calculaties"][0], totaaluren="2")),
            lambda t: t["data"].append(dict(t["data"][0])),
            lambda t: t["staart"].append(dict(t["staart"][0])),
            lambda t: t["data"][0].pop("prijs"),
            lambda t: t["data"][0].update(rectype="99"),
            lambda t: t["tarieven"].clear(),
        ):
            t = self.fixture()
            mutate(t)
            with self.assertRaises(financial.FinancialReviewError):
                financial.diagnostic(t)


if __name__ == "__main__":
    result = unittest.main(exit=False)
    if result.result.wasSuccessful():
        print("OFFICE_CALC_ACCESS_REVIEW_CONTRACT=PASS synthetic_reader_only")
    else:
        raise SystemExit(1)
