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


if __name__ == "__main__":
    result = unittest.main(exit=False)
    if result.result.wasSuccessful():
        print("OFFICE_CALC_ACCESS_REVIEW_CONTRACT=PASS synthetic_reader_only")
    else:
        raise SystemExit(1)
