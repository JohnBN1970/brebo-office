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



revision_spec = importlib.util.spec_from_file_location(
    "revision_review", Path(__file__).resolve().parents[1] / "calc/import_access_revision_review.py")
revision_review = importlib.util.module_from_spec(revision_spec)
revision_spec.loader.exec_module(revision_review)


class RevisionEvidenceTests(unittest.TestCase):
    def fixture(self, **changes):
        return {
            "dbspecs": [{"versie": "29"}],
            "calculaties": [dict({
                "docnr": "local-id",
                "projectnr": "PRIVATE-REF",
                "offertenr": revision_review.NULL,
                "calculatietitel": "PRIVATE TITLE",
                "gewijzigd": "2026-10-12T10:15:00",
                "aangemaakt": "2026-10-01T10:15:00",
                "calculatiedatum": "2026-10-01T00:00:00",
                "geopend": "2026-12-01T12:00:00",
            }, **changes)]
        }

    def check(self, fixture):
        return revision_review.review_metadata(fixture, "a" * 64, "Europe/Amsterdam")

    def test_explicit_zone_and_private_reference_hints(self):
        r = self.check(self.fixture())
        self.assertEqual(r["candidate_modified_at_utc"], "2026-10-12T08:15:00Z")
        self.assertEqual(r["modified_origin"], "embedded_modified")
        self.assertEqual(r["header_evidence"][0]["reference_hints"]["projectnr"], "PRIVATE-REF")
        self.assertFalse(r["canonical_identity_verified"])
        self.assertFalse(r["import_approved"])
        self.assertFalse(r["canonical_import_performed"])
        summary = json.dumps(revision_review.public_summary(r))
        self.assertNotIn("PRIVATE", summary)
        self.assertNotIn("local-id", summary)
        self.assertNotIn("raw_dates", summary)

    def test_missing_invalid_or_ambiguous_dates(self):
        cases = [
            (revision_review.NULL, "missing_modified"),
            ("2026-10-12", "unsupported_modified_format"),
            ("2026-10-12T10:15:00Z", "unsupported_modified_format"),
            ("2026-02-30T10:00:00", "invalid_modified_date"),
            ("1899-12-30T00:00:00", "unsupported_modified_date"),
            ("2026-10-25T02:30:00", "ambiguous_local_time"),
            ("2026-03-29T02:30:00", "nonexistent_local_time"),
            ("2026-09-01T10:15:00", "modified_precedes_created"),
        ]
        for value, issue in cases:
            with self.subTest(issue=issue):
                r = self.check(self.fixture(gewijzigd=value))
                self.assertIsNone(r["candidate_modified_at_utc"])
                self.assertEqual(r["date_status"], "manual_review_required")
                self.assertIn(issue, r["issues"])
                self.assertIsNone(r["modified_origin"])
        with self.assertRaises(revision_review.RevisionReviewError):
            revision_review.review_metadata(self.fixture(), "a"*64, "Unknown/Timezone")

    def test_multiple_headers_are_not_a_document_identity(self):
        t = self.fixture()
        t["calculaties"].append(dict(t["calculaties"][0]))
        r = self.check(t)
        self.assertEqual(r["issues"], ["multiple_header_scope_review_required"])
        self.assertIsNone(r["candidate_modified_at_utc"])
        t["calculaties"][1].update(projectnr="different", gewijzigd="2026-10-13T10:15:00")
        r = self.check(t)
        self.assertIn("conflicting_header_projectnr", r["issues"])
        self.assertIn("conflicting_header_modified_dates", r["issues"])
        self.assertEqual(len(r["header_evidence"]), 2)
        self.assertFalse(r["canonical_identity_verified"])


    def test_scope_report_distinguishes_full_headers_and_rate_links(self):
        tables = self.fixture()
        tables["calculaties"].append(dict(tables["calculaties"][0]))
        tables.update({
            "data": [{"docnr": "local-id", "tariefgroep": "T"},
                     {"docnr": "other-id", "tariefgroep": "T"},
                     {"docnr": revision_review.NULL, "tariefgroep": "missing"}],
            "staart": [{"docnr": "other-id"}],
            "uren": [{"docnr": "local-id", "tariefgroep": revision_review.NULL}],
            "tarieven": [{"docnr": "global", "tariefgroep": "T"}],
            "uittrekstaten": [],
        })
        report = revision_review.scope_diagnostic(tables)
        self.assertEqual(report["distinct_full_headers"], 1)
        self.assertEqual(report["differing_header_columns"], [])
        self.assertEqual(report["table_scope"]["data"], {
            "rows": 3, "distinct_nonempty_docnr": 2, "missing_docnr": 1,
            "rows_matching_header_docnr": 1, "group_sizes": [1, 1],
        })
        self.assertEqual(report["missing_rate_references"], 1)
        self.assertEqual(report["duplicate_rate_groups"], 0)
        self.assertFalse(report["source_identity_verified"])
        self.assertFalse(report["import_approved"])
        self.assertNotIn("PRIVATE", json.dumps(report))
        self.assertNotIn("local-id", json.dumps(report))
        tables["calculaties"][1]["calculatietitel"] = "PRIVATE CHANGED"
        report = revision_review.scope_diagnostic(tables)
        self.assertEqual(report["distinct_full_headers"], 2)
        self.assertEqual(report["differing_header_columns"], ["calculatietitel"])
        self.assertNotIn("PRIVATE", json.dumps(report))
        tables["tarieven"].append(dict(tables["tarieven"][0]))
        self.assertEqual(revision_review.scope_diagnostic(tables)["duplicate_rate_groups"], 1)


    def test_verified_reader_package(self):
        import csv
        import io
        import sys
        from unittest.mock import patch

        tables = self.fixture()

        class HeaderReader(FixtureReader):
            def run(self, tool, args, directory):
                if tool == "mdb-tables" and args != ["--version"]:
                    return b"" if "-t" in args else b"dbspecs\ncalculaties\n"
                if tool == "mdb-count":
                    return str(len(tables[args[-1]])).encode()
                if tool == "mdb-export":
                    rows = tables[args[-1]]
                    out = io.StringIO(newline="")
                    writer = csv.DictWriter(out, fieldnames=list(rows[0]))
                    writer.writeheader()
                    writer.writerows(rows)
                    return out.getvalue().encode()
                return super().run(tool, args, directory)

        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            source = root / "fixture.calc"
            source.write_bytes(b"\x00\x01\x00\x00Standard Jet DB\x00" + b"\x00" * 100)
            output = root / "review"
            manifest = mod.review(source, output, HeaderReader())
            with patch.object(sys, "path", [str(Path(__file__).resolve().parents[1]/"calc"), *sys.path]):
                r = revision_review.read_package(output, "Europe/Amsterdam")
                self.assertEqual(r["source_sha256"], manifest["source"]["sha256"])
                self.assertEqual(r["candidate_modified_at_utc"], "2026-10-12T08:15:00Z")
                table = output / manifest["tables"][1]["file"]
                table.chmod(0o600)
                table.write_bytes(table.read_bytes() + b"x")
                with self.assertRaises(Exception):
                    revision_review.read_package(output, "Europe/Amsterdam")



class NativeCandidateTests(unittest.TestCase):
    def fixture(self):
        tables = FinancialReviewTests().fixture()
        header = tables["calculaties"][0]
        header.update(totaalexclbtw="50.60", totaalinclbtw="61.23")
        row = tables["data"][0]
        null = financial.NULL
        row.update(docnr="header", btwcode="2", omschrijving="Synthetic priced leaf", eenheid="st")
        for key in ("recref", "objref", "usref", "celref", "postsoort", "rekenstring",
                    "usaantal", "elaantal", "verbruik", "afrgtl", "hvhmrg1",
                    "hvhmrg2", "prsmrg1", "prsmrg2"):
            row[key] = null
        heading = dict(row, recnr="2", rectype="4", omschrijving="Synthetic heading")
        tables["data"] = [row, heading]
        tables["uittrekstaten"] = []
        for r in tables["uren"]:
            r["docnr"] = "header"
        for r in tables["staart"]:
            r["docnr"] = "header"
            kind = r["itemtype"]
            if kind == "32":
                r.update(totaal="46", materieel="0")
            elif kind == "1":
                r["subtotaal"] = "4.60"
            elif kind in ("4", "64"):
                r["totaal"] = "50.60"
            elif kind == "256":
                r.update(percentage="0.21", bedrag="50.60", subtotaal="10.63")
            elif kind == "512":
                r.update(bedrag="0", subtotaal="0")
            elif kind == "128":
                r["totaal"] = "61.23"
        return tables

    def mapper(self):
        import sys
        from unittest.mock import patch
        with patch.object(sys, "path", [str(Path(__file__).resolve().parents[1]/"calc"), *sys.path]):
            import import_access_native_candidate
        return import_access_native_candidate

    def test_exact_native_candidate_and_existing_php_gate(self):
        import subprocess
        mapper = self.mapper()
        report = mapper.candidate(self.fixture(), "a"*64)
        self.assertEqual(report["source_row_count"], 2)
        self.assertEqual(report["unprojected_data_ordinals"], [2])
        self.assertEqual(len(report["pairs"]), 1)
        self.assertEqual(report["pairs"][0]["row"]["labour_unit_cost"], "20.0000")
        self.assertEqual(report["source_totals"]["direct_total"], "46.00000000")
        self.assertEqual(report["source_totals"]["labor_hours"], "1.0000")
        self.assertFalse(report["source_identity_verified"])
        self.assertFalse(report["import_approved"])
        self.assertNotIn("Synthetic", json.dumps(mapper.summary(report)))
        checker = Path(__file__).resolve().parents[1]/"calc/review_native_calc_candidate.php"
        result = subprocess.run(["php", str(checker)], input=json.dumps(report),
                                capture_output=True, text=True, timeout=30)
        self.assertEqual(result.returncode, 0, result.stderr)
        output = json.loads(result.stdout)
        self.assertEqual(output["status"], "direct_costs_hours_reconciled_only")
        self.assertEqual(output["line_count"], 1)
        self.assertFalse(output["import_approved"])
        report["pairs"][0]["row"]["material_unit_cost"] = "9.0000"
        result = subprocess.run(["php", str(checker)], input=json.dumps(report),
                                capture_output=True, text=True, timeout=30)
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn("Synthetic", result.stderr)


    def commercial_fixture(self):
        tables = self.fixture()
        # Fill the original trace controls for this synthetic source only.
        for n, r in enumerate(tables["staart"]):
            for field in ("itemstyle","aantal","ehprijs","percentage","loon","materiaal",
                          "materieel","onderaanneming","stelpost","bedrag","subtotaal","totaal"):
                r.setdefault(field, financial.NULL)
            r.update(recnr=str(n+1), volgnr=str(n))
            if r["itemtype"] == "1":
                r.update(itemstyle="3", percentage="0.1", loon="4", materiaal="0.60")
            elif r["itemtype"] == "4":
                r.update(loon="44", materiaal="6.60", materieel="0",
                         onderaanneming="0", stelpost="0", subtotaal="0")
            elif r["itemtype"] == "256":
                r.update(itemstyle="32")
            elif r["itemtype"] == "512":
                r.update(itemstyle="32", percentage="0.09")
            elif r["itemtype"] == "128":
                r.update(bedrag="50.60", subtotaal="10.63")
        return tables

    def test_native_candidate_with_same_source_commercial_trace(self):
        import subprocess
        mapper = self.mapper()
        tables = self.commercial_fixture()
        import sys
        from unittest.mock import patch
        with patch.object(sys, "path", [str(Path(__file__).resolve().parents[1]/"calc"), *sys.path]):
            report = mapper.candidate_with_commercial(tables, "a"*64)
        self.assertEqual(report["source_commercial_evidence"]["sale_ex_vat_display"], "50.60")
        self.assertFalse(report["source_commercial_evidence"]["native_commercial_binding_verified"])
        self.assertTrue(mapper.summary(report)["source_commercial_trace_attached"])
        checker = Path(__file__).resolve().parents[1]/"calc/review_native_calc_candidate.php"
        def run():
            return subprocess.run(["php", str(checker)], input=json.dumps(report),
                                  capture_output=True, text=True, timeout=30)
        result = run()
        self.assertEqual(result.returncode, 0, result.stderr)
        output = json.loads(result.stdout)
        self.assertTrue(output["source_commercial_trace_attached"])
        self.assertFalse(output["commercial_reconciled"])
        self.assertFalse(output["import_approved"])
        trace = report["source_commercial_evidence"]
        trace["source_sha256"] = "b"*64
        self.assertNotEqual(run().returncode, 0)
        trace["source_sha256"] = "a"*64
        trace["direct_source_decimal"] = "46.000000001"
        self.assertNotEqual(run().returncode, 0)
        trace["direct_source_decimal"] = "46"
        trace["import_approved"] = True
        self.assertNotEqual(run().returncode, 0)


    def test_absent_formula_column_is_not_a_populated_formula(self):
        mapper = self.mapper()
        base = self.fixture()
        expected = mapper.candidate(base, "a"*64)
        self.assertTrue(expected["source_rekenstring_column_present"])
        tables = self.fixture()
        for row in tables["data"]:
            row.pop("rekenstring")
        result = mapper.candidate(tables, "a"*64)
        self.assertFalse(result["source_rekenstring_column_present"])
        self.assertFalse(result["source_rule_semantics_verified"])
        self.assertFalse(result["import_approved"])
        self.assertEqual(result["pairs"], expected["pairs"])
        self.assertEqual(result["source_totals"], expected["source_totals"])
        self.assertTrue(all("rekenstring" not in row for row in tables["data"]))
        # Missing fields on individual rows are not a supported layout.
        tables["data"][1]["rekenstring"] = financial.NULL
        with self.assertRaisesRegex(mapper.CandidateError, "inconsistent_formula_column"):
            mapper.candidate(tables, "a"*64)
        # A missing or populated reference never passes as empty.
        for field in ("recref", "objref", "usref", "celref", "postsoort"):
            for value in (None, "synthetic-reference"):
                tables = self.fixture()
                for row in tables["data"]:
                    row.pop("rekenstring")
                if value is None:
                    tables["data"][0].pop(field)
                else:
                    tables["data"][0][field] = value
                with self.subTest(field=field, value=value):
                    with self.assertRaisesRegex(mapper.CandidateError, "complex_rule_mapping_required"):
                        mapper.candidate(tables, "a"*64)
        # Even with a consistent header, actual formulas are not evaluated.
        tables = self.fixture()
        tables["data"][0]["rekenstring"] = "2*1"
        with self.assertRaisesRegex(mapper.CandidateError, "complex_rule_mapping_required"):
            mapper.candidate(tables, "a"*64)

    def test_candidate_rejects_unproven_scope_and_mapping(self):
        mapper = self.mapper()
        for change in (
            lambda t: t["calculaties"].append(dict(t["calculaties"][0])),
            lambda t: t["data"][1].update(docnr="unrelated"),
            lambda t: t["data"][0].update(eenheid=financial.NULL),
            lambda t: t["data"][0].update(rekenstring="2*1"),
            lambda t: t["data"][0].update(stelpost="1"),
            lambda t: t["data"][0].update(btwcode="1"),
            lambda t: t["data"][0].update(aantal="2.00001"),
            lambda t: t["data"][0].update(kosteneh="23.000000001"),
            lambda t: t["tarieven"].append(dict(t["tarieven"][0])),
            lambda t: t["uittrekstaten"].append({"docnr":"header"}),
        ):
            t = self.fixture()
            change(t)
            with self.assertRaises((mapper.CandidateError, ValueError)):
                mapper.candidate(t, "a"*64)



commercial_spec = importlib.util.spec_from_file_location(
    "commercial_review", Path(__file__).resolve().parents[1] / "calc/import_access_commercial_review.py")
commercial_review = importlib.util.module_from_spec(commercial_spec)
commercial_spec.loader.exec_module(commercial_review)


class ExternalCommercialEvidenceTests(unittest.TestCase):
    def fixture(self):
        # Fictional direct cost 100 + 50, component markup 10 on labor,
        # cumulative 5% on 160, then 3% on 168. No native per-line rounding.
        def row(order, kind, **values):
            return dict(dict.fromkeys(commercial_review.FIELDS, commercial_review.NULL),
                        recnr=str(order + 1), volgnr=str(order), itemtype=str(kind), **values)
        return {
            "dbspecs": [{"versie": "29"}],
            "calculaties": [{"totaalexclbtw":"173.04", "totaalinclbtw":"209.38",
                            "btwhoog":"0.21", "btwlaag":"0.09", "btwcode":"2",
                            "btwmethode":"0", "koers":"1"}],
            "staart": [
                row(0,32,loon="100",materiaal="50",materieel="0",
                    onderaanneming="0",stelpost="0",totaal="150"),
                row(1,1,itemstyle="1",percentage="0.1",loon="10.000000000000002",
                    subtotaal="10"),
                row(2,4,loon="110",materiaal="50",materieel="0",
                    onderaanneming="0",stelpost="0",totaal="160",subtotaal="0"),
                row(3,8,itemstyle="32",percentage="0.05",bedrag="160",subtotaal="8"),
                row(4,8,itemstyle="32",percentage="0.03",bedrag="168",subtotaal="5.04"),
                row(5,64,totaal="173.04"),
                row(6,256,itemstyle="32",percentage="0.21",bedrag="173.04",subtotaal="36.34"),
                row(7,512,itemstyle="32",percentage="0.09",bedrag="0",subtotaal="0"),
                row(8,128,bedrag="173.04",subtotaal="36.34",totaal="209.38"),
            ],
        }

    def test_source_trace_preserves_original_precision_and_order(self):
        tables = self.fixture()
        tables["staart"].reverse()
        report = commercial_review.trace(tables, "a"*64)
        self.assertTrue(report["source_commercial_trace_reconciled"])
        self.assertFalse(report["native_commercial_binding_verified"])
        self.assertFalse(report["canonical_import_performed"])
        self.assertFalse(report["import_approved"])
        self.assertEqual(report["direct_source_decimal"], "150")
        self.assertEqual(report["sale_ex_vat_display"], "173.04")
        self.assertEqual(report["sale_incl_vat_display"], "209.38")
        self.assertEqual(report["tail_rows"][1]["loon"], "10.000000000000002")
        self.assertEqual(report["tail_rows"][1]["materiaal"], commercial_review.NULL)
        self.assertEqual(report["tail_rows"][1]["percentage"], "0.1")
        self.assertNotIn("173.04", json.dumps(commercial_review.summary(report)))

    def test_trace_rejects_mismatches_even_when_display_cents_match(self):
        for mutate in (
            lambda t: t["staart"][1].update(loon="10.0001"),
            lambda t: t["staart"][1].update(totaal="1"),
            lambda t: t["staart"][3].update(bedrag="159.9999"),
            lambda t: t["staart"][4].update(percentage="0.031"),
            lambda t: t["staart"][4].update(volgnr="3"),
            lambda t: t["staart"][4].update(recnr="4"),
            lambda t: t["staart"][6].update(subtotaal="36.35"),
            lambda t: t["staart"][7].update(bedrag="1"),
            lambda t: t["staart"][8].update(totaal="209.39"),
            lambda t: t["calculaties"][0].update(totaalexclbtw="173.05"),
            lambda t: t["calculaties"].append(dict(t["calculaties"][0],btwhoog="0.09")),
            lambda t: t["staart"][0].pop("loon"),
        ):
            t = self.fixture()
            mutate(t)
            with self.assertRaises(commercial_review.CommercialEvidenceError):
                commercial_review.trace(t, "a"*64)



class ExternalStructureTests(unittest.TestCase):
    def test_complete_structure_and_rejections(self):
        import sys
        from unittest.mock import patch
        with patch.object(sys, "path", [str(Path(__file__).resolve().parents[1]/"calc"), *sys.path]):
            import import_access_structure_review as structure_review
        def fixture():
            base = dict(groep="G", paragraaf="P", aantal="0", prijs="0",
                        kosteneh="0", norm="0", minuten="0")
            return {"data": [
                dict(base, rectype="8"),
                dict(base, rectype="4"),
                dict(base, rectype="0", volgnr="1", tabs="0", aantal="2"),
                dict(base, rectype="0", volgnr="2", tabs="0"),
                dict(base, rectype="16"),
            ]}
        # Isolate hierarchy validation from the separately tested financial mapper.
        with patch.object(structure_review, "candidate_with_commercial",
                          return_value={"pairs": [{"source_key": "data:3"}]}):
            tables = fixture()
            result = structure_review.structure(tables, "a"*64)
            self.assertEqual(result["source_records"], tables["data"])
            self.assertEqual([x["parent_ordinal"] for x in result["records"]],
                             [None, 1, 2, 2, 1])
            self.assertEqual([x["kind"] for x in result["records"]],
                             ["group_candidate", "paragraph_candidate", "priced_leaf",
                              "nonfinancial_leaf_candidate", "closure_candidate"])
            self.assertFalse(result["structure_semantics_verified"])
            self.assertFalse(result["import_approved"])
            self.assertFalse(result["canonical_import_performed"])
            for mutate, reason in (
                (lambda t: t["data"].pop(), "group_closure_mismatch"),
                (lambda t: t["data"][3].update(paragraaf="missing"), "orphan_leaf"),
                (lambda t: t["data"][3].update(volgnr="1"), "ambiguous_leaf_position"),
                (lambda t: t["data"][3].update(prijs="1"), "unmapped_financial_leaf"),
                (lambda t: t["data"][3].update(rectype="99"), "unknown_structure_type"),
            ):
                tables = fixture()
                mutate(tables)
                with self.subTest(reason=reason):
                    with self.assertRaisesRegex(ValueError, reason):
                        structure_review.structure(tables, "a"*64)


    def _checked_private_package(self, verify_native=False):

        import copy
        import csv
        import hashlib
        import io
        import os
        import subprocess
        import sys
        from unittest.mock import patch
        local_path = patch.object(sys, "path", [str(Path(__file__).resolve().parents[1]/"calc"), *sys.path])
        local_path.start()
        self.addCleanup(local_path.stop)
        import import_access_structure_review as structure_review

        # Real mapper, fictional 55-row shape: 4 groups, 8 paragraphs,
        # 7 priced leaves, 32 text candidates, 4 closures. No source data.
        t = NativeCandidateTests().commercial_fixture()
        template = dict(t["data"][0])
        # Match the reported source layout: the whole CSV lacks rekenstring.
        template.pop("rekenstring")
        rows = []
        priced = []
        def add(kind, group, paragraph, **fields):
            r = dict(template, rectype=kind, groep=str(group), paragraaf=str(paragraph),
                     recnr=str(len(rows)+1), volgnr=str(len(rows)+1), tabs="0",
                     unknown_source_field="PRIVATE SYNTHETIC\nnotitie")
            r.update(fields)
            rows.append(r)
            return len(rows)
        for g in range(1, 5):
            add("8", g, 0)
            for p in (1, 2):
                add("4", g, p)
                if len(priced) < 7:
                    qty = "0.50" if len(priced) == 6 else "0.25"
                    priced.append(add("0", g, p, aantal=qty))
                for _ in range(4):
                    add("0", g, p, aantal=financial.NULL, prijs="0", norm="0",
                        minuten="0", kosteneh=financial.NULL)
            add("16", g, 0)
        t["data"] = rows
        before = copy.deepcopy(t)

        class PackageReader(FixtureReader):
            def run(self, tool, args, directory):
                if tool == "mdb-tables" and args != ["--version"]:
                    return b"" if "-t" in args else ("\n".join(t) + "\n").encode()
                if tool == "mdb-count":
                    return str(len(t[args[-1]])).encode()
                if tool == "mdb-export":
                    source_rows = t[args[-1]]
                    fields = sorted(set().union(*(row.keys() for row in source_rows))) or ["docnr"]
                    out = io.StringIO(newline="")
                    writer = csv.DictWriter(out, fieldnames=fields, restval=financial.NULL)
                    writer.writeheader()
                    writer.writerows(source_rows)
                    return out.getvalue().encode()
                return super().run(tool, args, directory)

        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            source = root / "fixture.calc"
            source.write_bytes(b"\x00\x01\x00\x00Standard Jet DB\x00" + b"\x00" * 100)
            package = root / "review"
            manifest = mod.review(source, package, PackageReader())
            result = structure_review.read_structure(package)
            self.assertEqual(t, before)
            self.assertEqual(result["source_records"], rows)
            self.assertEqual(result["source_sha256"], manifest["source"]["sha256"])
            self.assertEqual(result["source_manifest_sha256"],
                             hashlib.sha256((package / "manifest.json").read_bytes()).hexdigest())
            self.assertEqual([x["ordinal"] for x in result["records"]], list(range(1, 56)))
            self.assertEqual(structure_review.summary(result)["record_kinds"], {
                "group_candidate": 4, "paragraph_candidate": 8, "closure_candidate": 4,
                "priced_leaf": 7, "nonfinancial_leaf_candidate": 32,
            })
            native = result["native_candidate"]
            self.assertFalse(native["source_rekenstring_column_present"])
            self.assertTrue(all("rekenstring" not in r for r in result["source_records"]))
            self.assertEqual([p["source_key"] for p in native["pairs"]],
                             ["data:" + str(i) for i in priced])
            self.assertEqual(native["source_totals"]["direct_total"], "46.00000000")
            self.assertEqual(native["source_totals"]["labor_hours"], "1.0000")
            self.assertEqual(native["source_commercial_evidence"]["sale_ex_vat_display"], "50.60")
            for flag in ("structure_semantics_verified", "canonical_import_performed", "import_approved"):
                self.assertFalse(result[flag])
            summary = json.dumps(structure_review.summary(result))
            self.assertNotIn("PRIVATE", summary)
            self.assertNotIn("50.60", summary)
            self.assertNotIn(manifest["source"]["sha256"], summary)
            cli = Path(__file__).resolve().parents[1] / "calc/import_access_structure_review.py"
            if os.geteuid() != 0:
                proc = subprocess.run([sys.executable, str(cli), str(package)],
                                      capture_output=True, text=True, timeout=30)
                self.assertEqual(proc.returncode, 0, proc.stderr)
                self.assertEqual(json.loads(proc.stdout), structure_review.summary(result))
            if verify_native:
                import review_uploaded_calc as uploaded
                import shutil
                import process_uploaded_archive as worker
                import import_access_archive as bulk
                queue=root/"queue";queue.mkdir(mode=0o700)
                php_store=Path(__file__).resolve().parents[2]/"office-independent/src/Documents/OfficeArchiveUpload.php"
                def php_store_call(expr,*args,raw=b""):
                    code=("require $argv[1];$store=new \\Brebo\\Office\\Documents\\OfficeArchiveUpload($argv[2],static fn()=>200*1024**3);"+expr)
                    return subprocess.run(["php","-r",code,str(php_store),str(queue),*args],input=raw,capture_output=True,check=True)
                j=json.loads(php_store_call("$b=stream_get_contents(STDIN);$j=$store->beginCalcPreview('7','pilot.calc',strlen($b),14,3);"
                    "echo json_encode($store->chunk('7',$j['id'],0,$b,hash('sha256',$b)));",raw=source.read_bytes()).stdout)
                job=queue/j["id"]
                original_review=uploaded.preview.review
                original_run=subprocess.run
                def run(cmd, **kwargs):
                    if cmd[0]=="/usr/bin/php":
                        cmd=[shutil.which("php"),*cmd[1:]]
                    return original_run(cmd,**kwargs)
                with patch.object(uploaded.preview,"review",side_effect=lambda s,p: original_review(s,p,PackageReader())), \
                     patch.object(uploaded.subprocess,"run",side_effect=run), \
                     patch.object(bulk,"FREE_RESERVE",0),patch.object(worker,"WORKER_BUFFER",0):
                    verified=worker.process(queue,"7",j["id"],calc_preview=True)
                    again=worker.process(queue,"7",j["id"],calc_preview=True)
                    self.assertEqual(again["review_sha256"],verified["review_sha256"])
                self.assertEqual(verified["record_count"],55)
                self.assertEqual(verified["line_count"],7)
                self.assertFalse(verified["import_approved"])
                self.assertEqual(verified["state"],"calc_preview_ready")
                self.assertEqual(verified["direct_total"],"46.00000000")
                self.assertEqual(verified["sale_ex_vat"],"50.60")
                self.assertGreaterEqual(verified["work_budget_line_count"],7)
                self.assertFalse(verified["budget_persisted"])
                self.assertTrue(verified["source_retained"])
                self.assertEqual({p.name for p in job.iterdir()},{"archive.bin","upload.json","inventory-status.json","calc-review"})
                loaded=php_store_call("echo $store->loadCalcPreviewEvidence('7',14,3,$argv[3],$argv[4]);",j["id"],verified["review_sha256"]).stdout
                self.assertEqual(json.loads(loaded),result)
                self.assertEqual(hashlib.sha256(loaded).hexdigest(),verified["review_sha256"])
                for owner,deal,rev,sha in (("8",14,3,verified["review_sha256"]),("7",15,3,verified["review_sha256"]),("7",14,4,verified["review_sha256"]),("7",14,3,"0"*64)):
                    answer=php_store_call("try{$store->loadCalcPreviewEvidence($argv[3],(int)$argv[4],(int)$argv[5],$argv[6],$argv[7]);echo 'wrong';}catch(DomainException $e){echo 'blocked';}",owner,str(deal),str(rev),j["id"],sha)
                    self.assertEqual(answer.stdout,b"blocked")
                saved=job/"calc-review"/"package"/"schema-review.txt"
                saved.chmod(0o600);saved.write_bytes(saved.read_bytes()+b"x")
                answer=php_store_call("try{$store->loadCalcPreviewEvidence('7',14,3,$argv[3],$argv[4]);echo 'wrong';}catch(DomainException $e){echo 'blocked';}",j["id"],verified["review_sha256"])
                self.assertEqual(answer.stdout,b"blocked")
                with self.assertRaisesRegex(uploaded.preview.ReviewError,"source_changed"):
                    uploaded.review_received_calc(job,"0"*64,source.stat().st_size)
                checker = Path(__file__).resolve().parents[1] / "calc/review_native_calc_candidate.php"
                def check(payload):
                    return subprocess.run(["php", str(checker)], input=json.dumps(payload),
                                          capture_output=True, text=True, timeout=30)
                accepted = check(result)
                self.assertEqual(accepted.returncode, 0, accepted.stderr)
                output = json.loads(accepted.stdout)
                self.assertEqual(output["status"], "direct_costs_hours_reconciled_only")
                self.assertEqual(output["line_count"], 7)
                self.assertEqual(output["structure_record_inventory"], {
                    "record_count": 55, "record_kinds": structure_review.summary(result)["record_kinds"],
                })
                self.assertTrue(output["structure_record_inventory_checked"])
                self.assertTrue(output["work_budget_projection"]["decimal_component_totals_exact"])
                self.assertTrue(output["work_budget_projection"]["labor_hours_exact"])
                self.assertFalse(output["work_budget_projection"]["budget_persisted"])
                self.assertFalse(output["work_budget_projection"]["project_created"])
                # Existing budget columns have four decimal places; an exact
                # eight-place multiplication must not silently truncate.
                checker_path=Path(__file__).resolve().parents[2]/"office-independent/src/Calculation/OfficeCalcExternalImportPreflight.php"
                budget_candidate=copy.deepcopy(result["native_candidate"])
                budget_candidate["pairs"]=budget_candidate["pairs"][:1]
                row=budget_candidate["pairs"][0]["row"]
                row.update(quantity="0.0001",labour_unit_cost="0.0000",material_unit_cost="0.0001",
                           calc_labor_norm=None,calc_labor_hours=None,calc_labor_hourly_rate=None,calc_labor_driver=None)
                code=("require $argv[1];$c=json_decode(stream_get_contents(STDIN),true);"
                      "try{\\Brebo\\Office\\Calculation\\OfficeCalcExternalImportPreflight::reviewWorkBudgetProjection($c,[]);echo 'wrong';}"
                      "catch(DomainException $e){echo $e->getMessage();}")
                exact=subprocess.run(["php","-r",code,str(checker_path)],input=json.dumps(budget_candidate),
                                     capture_output=True,text=True,timeout=30)
                self.assertEqual(exact.returncode,0,exact.stderr)
                self.assertIn("werkbegrotingsprecisie",exact.stdout)
                self.assertTrue(output["source_commercial_trace_attached"])
                self.assertFalse(output["structure_semantics_verified"])
                self.assertFalse(output["import_approved"])
                self.assertNotIn("PRIVATE", accepted.stdout)
                self.assertNotIn(manifest["source"]["sha256"], accepted.stdout)
                for mutate in (
                    lambda p: p.update(source_sha256="b"*64),
                    lambda p: p.pop("source_manifest_sha256"),
                    lambda p: p.update(import_approved=True),
                    lambda p: p["records"].pop(),
                    lambda p: p["records"][1].update(ordinal=1),
                    lambda p: p["records"][1].update(parent_ordinal=55),
                    lambda p: p["records"][2].update(kind="nonfinancial_leaf_candidate"),
                    lambda p: p["source_records"][0].update(rectype="08"),
                    lambda p: p["source_records"][2].update(omschrijving="different"),
                    lambda p: p["source_records"][3].update(prijs="1e-24"),
                    lambda p: p["source_records"][3].update(volgnr=p["source_records"][2]["volgnr"]),
                    lambda p: p["native_candidate"]["unprojected_data_ordinals"].pop(),
                    lambda p: p["native_candidate"]["pairs"][0].update(source_key="data:1"),
                    lambda p: p["native_candidate"]["pairs"][0]["row"].update(material_unit_cost="9.0000"),
                    lambda p: p["native_candidate"].pop("source_commercial_evidence"),
                ):
                    bad = copy.deepcopy(result)
                    mutate(bad)
                    rejected = check(bad)
                    self.assertNotEqual(rejected.returncode, 0)
                    self.assertEqual(rejected.stdout, "")
                    self.assertNotIn("PRIVATE", rejected.stderr)
            # Tampering anywhere in the original package cannot be accepted.
            exported = package / next(x["file"] for x in manifest["tables"] if x["table"] == "data")
            exported.chmod(0o600)
            exported.write_bytes(exported.read_bytes() + b"x")
            with self.assertRaises(Exception):
                structure_review.read_structure(package)
            if os.geteuid() != 0:
                proc = subprocess.run([sys.executable, str(cli), str(package)],
                                      capture_output=True, text=True, timeout=30)
                self.assertNotEqual(proc.returncode, 0)
                self.assertNotIn("PRIVATE", proc.stderr)
                self.assertEqual(proc.stdout, "")

    def test_verified_package_structure_and_financial_candidate(self):
        self._checked_private_package()

    def test_verified_package_combined_native_gate(self):
        self._checked_private_package(verify_native=True)


if __name__ == "__main__":
    result = unittest.main(exit=False)
    if result.result.wasSuccessful():
        print("OFFICE_CALC_ACCESS_REVIEW_CONTRACT=PASS synthetic_reader_only")
    else:
        raise SystemExit(1)

