#!/usr/bin/env python3
"""Private archive reader contracts with synthetic Jet-signature fixtures only."""
import bz2
import gzip
import io
import json
import lzma
import os
from pathlib import Path
import signal
import stat
import sys
import tarfile
import tempfile
import time
import unittest
from unittest.mock import patch
import zipfile

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "calc"))
import import_access_archive as bulk
import import_access_preview as preview
from test_calc_access_preview import FixtureReader


class ArchiveTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.workspace = self.root / "private"
        self.workspace.mkdir(mode=0o700)
        self.first = b"\x00\x01\x00\x00Standard Jet DB\x00" + b"\x00" * 100
        self.second = self.first + b"\x02"
        self.reader_calls = []
        self.space = patch.object(bulk, "FREE_RESERVE", 0)
        self.space.start()
        self.addCleanup(self.space.stop)

    def factory(self):
        reader = FixtureReader()
        self.reader_calls.append(reader)
        return reader

    def zip(self, name, entries):
        path = self.root / name
        with zipfile.ZipFile(path, "w", compression=zipfile.ZIP_DEFLATED) as archive:
            for member, value in entries:
                archive.writestr(member, value)
        return path

    def tar(self, name, entries):
        path = self.root / name
        with tarfile.open(path, "w:gz") as archive:
            for member, data in entries:
                item = tarfile.TarInfo(member)
                item.size = len(data)
                archive.addfile(item, io.BytesIO(data))
        return path

    def run_archive(self, path):
        return bulk.review_archive(path, self.workspace, self.factory)

    def test_zip_nested_duplicates_defective_and_non_calc(self):
        path = self.zip("all.zip", [("2019/a.calc", self.first),
            ("2020/b.CALC", self.second), ("2021/renamed.calc", self.first),
            ("2022/bad.calc", b"x" * 30), ("2022/not-a-calc.pdf", b"ignored")])
        original = path.read_bytes()
        result = self.run_archive(path)
        self.assertEqual(result["counts"], {"reviewed": 2, "already_reviewed": 1, "blocked": 1})
        self.assertEqual(result["status"], "review_completed_with_errors")
        self.assertEqual(result["calc_files"], 4)
        self.assertFalse(result["canonical_import_performed"])
        self.assertFalse(result["knowledge_approved"])
        self.assertFalse(result["totals_reconciled"])
        self.assertEqual(path.read_bytes(), original)
        self.assertEqual(len(list((self.workspace / "reviews").iterdir())), 2)
        self.assertEqual(len(list((self.workspace / "staging").iterdir())), 0)
        manifest = self.workspace / "batches" / (result["archive"]["sha256"] + ".json")
        self.assertEqual(json.loads(manifest.read_text()), result)
        self.assertEqual(manifest.stat().st_mode & 0o777, 0o400)
        repeated = self.run_archive(path)
        self.assertEqual(repeated["counts"], {"reviewed": 0, "already_reviewed": 3, "blocked": 1})

    def test_tar_incremental_same_private_scope(self):
        self.run_archive(self.zip("initial.zip", [("a.calc", self.first)]))
        result = self.run_archive(self.tar("additional.tar.gz", [
            ("old/copy.calc", self.first), ("new/b.calc", self.second)]))
        self.assertEqual(result["counts"], {"reviewed": 1, "already_reviewed": 1, "blocked": 0})
        self.assertEqual(len(list((self.workspace / "reviews").iterdir())), 2)

    def test_paths_and_links_never_extracted(self):
        for i, member in enumerate(["../escape.calc", "/absolute.calc",
                                    "project/../../escape.calc", "C:\\private.calc"]):
            with self.subTest(member=member):
                path = self.zip(f"bad-{i}.zip", [(member, self.first)])
                with self.assertRaisesRegex(preview.ReviewError, "unsafe_member_name"):
                    self.run_archive(path)
        link = self.root / "links.zip"
        with zipfile.ZipFile(link, "w") as archive:
            entry = zipfile.ZipInfo("linked.calc")
            entry.create_system = 3
            entry.external_attr = (stat.S_IFLNK | 0o777) << 16
            archive.writestr(entry, "../escape.calc")
        with self.assertRaisesRegex(preview.ReviewError, "non_regular_member"):
            self.run_archive(link)
        tar = self.root / "links.tar"
        with tarfile.open(tar, "w") as archive:
            item = tarfile.TarInfo("linked.calc")
            item.type = tarfile.SYMTYPE
            item.linkname = "../escape.calc"
            archive.addfile(item)
        with self.assertRaisesRegex(preview.ReviewError, "non_regular_member"):
            self.run_archive(tar)
        self.assertFalse((self.root / "escape.calc").exists())
        self.assertEqual(list((self.workspace / "batches").iterdir()), [])

    def test_resume_after_batch_error(self):
        path = self.tar("bad.tar.gz", [("first.calc", self.first),
                                       ("../bad.calc", self.second)])
        with self.assertRaisesRegex(preview.ReviewError, "unsafe_member_name"):
            self.run_archive(path)
        self.assertEqual(len(list((self.workspace / "reviews").iterdir())), 1)
        self.assertEqual(list((self.workspace / "batches").iterdir()), [])
        result = self.run_archive(self.tar("fixed.tar.gz", [
            ("first.calc", self.first), ("second.calc", self.second)]))
        self.assertEqual(result["counts"], {"reviewed": 1, "already_reviewed": 1, "blocked": 0})

    def test_tar_decompressed_budget_includes_metadata_and_padding(self):
        # A normal TAR with small PAX metadata is accepted in every supported
        # encoding; the full raw stream, not just its one-byte file, is bounded.
        raw = io.BytesIO()
        with tarfile.open(fileobj=raw, mode="w", format=tarfile.PAX_FORMAT,
                          pax_headers={"comment": "x" * 2048}) as archive:
            item = tarfile.TarInfo("A/Tekeningen/a.txt")
            item.size = 1
            archive.addfile(item, io.BytesIO(b"x"))
        payload = raw.getvalue()
        for suffix, compress in (("tar", lambda b: b), ("tar.gz", gzip.compress),
                                 ("tar.bz2", bz2.compress), ("tar.xz", lzma.compress)):
            with self.subTest(suffix=suffix):
                path = self.root / ("pax." + suffix)
                path.write_bytes(compress(payload))
                with patch.object(bulk, "MAX_EXPANDED", 1024):
                    with self.assertRaisesRegex(bulk.ArchiveBudgetExceeded, "expansion_limit"):
                        bulk.review_archive(path, self.workspace, inventory_only=True)
                with patch.object(bulk, "MAX_EXPANDED", len(payload)):
                    result = bulk.review_archive(path, self.workspace, inventory_only=True)
                    self.assertEqual(result["expanded_bytes"], 1)
        # Oversized PAX metadata is rejected before tarfile reads the body.
        big = self.root / "large-pax.tar.gz"
        with tarfile.open(big, "w:gz", format=tarfile.PAX_FORMAT,
                          pax_headers={"comment": "x" * (bulk.MAX_TAR_METADATA_MEMBER + 1)}) as archive:
            item = tarfile.TarInfo("tiny.txt")
            item.size = 1
            archive.addfile(item, io.BytesIO(b"x"))
        with self.assertRaisesRegex(bulk.ArchiveBudgetExceeded, "tar_metadata_limit"):
            bulk.review_archive(big, self.workspace, inventory_only=True)

    def test_hidden_header_count_and_metadata_chain_are_bounded(self):
        record = b"13 comment=x\n"
        extension = tarfile.TarInfo("pax")
        extension.type = tarfile.XGLTYPE
        extension.size = len(record)
        block = extension.tobuf(format=tarfile.USTAR_FORMAT) + record.ljust(512, b"\0")
        normal = tarfile.TarInfo("tiny.txt")
        normal.size = 1
        tail = normal.tobuf(format=tarfile.USTAR_FORMAT) + b"x".ljust(512,b"\0") + b"\0"*1024
        path = self.root / "repeated-pax.tar.gz"
        path.write_bytes(gzip.compress(block * 4 + tail))
        with patch.object(bulk, "MAX_ENTRIES", 3):
            with self.assertRaisesRegex(bulk.ArchiveBudgetExceeded, "entry_limit"):
                bulk.review_archive(path, self.workspace, inventory_only=True)
        with patch.object(bulk, "MAX_TAR_METADATA_CHAIN", 3):
            with self.assertRaisesRegex(bulk.ArchiveBudgetExceeded, "tar_metadata_limit"):
                bulk.review_archive(path, self.workspace, inventory_only=True)
        with patch.object(bulk, "MAX_TAR_METADATA_BYTES", 1024):
            with self.assertRaisesRegex(bulk.ArchiveBudgetExceeded, "tar_metadata_limit"):
                bulk.review_archive(path, self.workspace, inventory_only=True)
        self.assertEqual(list((self.workspace / "batches").iterdir()), [])

    def test_expansion_failure_during_file_read_and_trailing_data(self):
        raw = io.BytesIO()
        with tarfile.open(fileobj=raw, mode="w") as archive:
            item = tarfile.TarInfo("data.txt")
            item.size = 20000
            archive.addfile(item, io.BytesIO(b"x"*item.size))
        payload = raw.getvalue()
        path = self.root / "member.tar.gz"
        path.write_bytes(gzip.compress(payload))
        # The stream cap is reached while reading a file, rather than only
        # at admission. It must not be downgraded to an unreadable member.
        with patch.object(bulk, "MAX_EXPANDED", 20100):
            with self.assertRaisesRegex(bulk.ArchiveBudgetExceeded, "expansion_limit"):
                bulk.review_archive(path, self.workspace, inventory_only=True)
        path.write_bytes(gzip.compress(payload + b"\0" * 20000))
        with patch.object(bulk, "MAX_EXPANDED", len(payload)):
            with self.assertRaisesRegex(bulk.ArchiveBudgetExceeded, "expansion_limit"):
                bulk.review_archive(path, self.workspace, inventory_only=True)
        self.assertEqual(list((self.workspace / "batches").iterdir()), [])

    def test_corrupt_compressed_tar_is_whole_archive_failure(self):
        raw = io.BytesIO()
        with tarfile.open(fileobj=raw, mode="w") as archive:
            item = tarfile.TarInfo("A/Offerteaanvragen/a.txt")
            item.size = 3
            archive.addfile(item, io.BytesIO(b"abc"))
        for suffix, invalid, encode in (
                ("gz", b"\x1f\x8b" + b"\x00" * 64, gzip.compress),
                ("bz2", b"BZh9" + b"\x00" * 64, bz2.compress),
                ("xz", b"\xfd7zXZ\x00" + b"\x00" * 64, lzma.compress)):
            with self.subTest(suffix=suffix):
                path = self.root / ("corrupt.tar." + suffix)
                path.write_bytes(invalid)
                with self.assertRaisesRegex(bulk.ArchiveStreamError, "tar_decode_failed"):
                    bulk.review_archive(path, self.workspace, inventory_only=True)
                # A valid member followed by truncated compressed framing
                # is not a successful inventory either.
                path.write_bytes(encode(raw.getvalue())[:-8])
                with self.assertRaisesRegex(bulk.ArchiveStreamError, "tar_decode_failed"):
                    bulk.review_archive(path, self.workspace, inventory_only=True)
        self.assertEqual(list((self.workspace / "batches").iterdir()), [])

    def test_gnu_longname_before_member_processing(self):
        raw=io.BytesIO()
        name="Project A/Tekeningen/" + "a"*180 + ".txt"
        with tarfile.open(fileobj=raw, mode="w", format=tarfile.GNU_FORMAT) as archive:
            item=tarfile.TarInfo(name)
            item.size=3
            archive.addfile(item,io.BytesIO(b"abc"))
        path=self.root/"longname.tar.gz"
        path.write_bytes(gzip.compress(raw.getvalue()))
        with patch.object(bulk,"MAX_ENTRIES",1):
            with self.assertRaisesRegex(bulk.ArchiveBudgetExceeded,"entry_limit"):
                bulk.review_archive(path,self.workspace,inventory_only=True)
        result=bulk.review_archive(path,self.workspace,inventory_only=True)
        self.assertEqual(result["dossier_inventory"]["files"][0]["member"],name)

    def test_wall_deadline_and_signal_restoration(self):
        old = signal.getsignal(signal.SIGALRM)
        with patch.object(bulk, "MAX_PROCESS_SECONDS", 0.03):
            with self.assertRaisesRegex(bulk.ArchiveBudgetExceeded, "processing_timeout"):
                with bulk.processing_deadline():
                    time.sleep(1)
        self.assertEqual(signal.getitimer(signal.ITIMER_REAL), (0.0, 0.0))
        self.assertEqual(signal.getsignal(signal.SIGALRM), old)

    def test_existing_cache_must_remain_exact(self):
        path = self.zip("a.zip", [("a.calc", self.first)])
        self.run_archive(path)
        table = self.workspace / "reviews" / preview.sha(self.first) / "table-0001.raw-csv"
        table.chmod(0o600)
        table.write_bytes(b"tampered")
        with self.assertRaisesRegex(preview.ReviewError, "cached_review_changed"):
            self.run_archive(path)

    def test_limits_and_permissions(self):
        path = self.zip("a.zip", [("a.calc", self.first), ("b.calc", self.second)])
        with patch.object(bulk, "MAX_ARCHIVE", 1):
            with self.assertRaisesRegex(preview.ReviewError, "archive_size_or_type"):
                self.run_archive(path)
        with patch.object(bulk, "MAX_WORKSPACE", 64):
            with self.assertRaisesRegex(preview.ReviewError, "workspace_quota"):
                self.run_archive(path)
        with patch.object(bulk, "FREE_RESERVE", 10 ** 30):
            with self.assertRaisesRegex(preview.ReviewError, "insufficient_free_space"):
                self.run_archive(path)
        with patch.object(bulk, "MAX_EXPANDED", 1):
            with self.assertRaisesRegex(preview.ReviewError, "expansion_limit"):
                self.run_archive(path)
        self.workspace.chmod(0o755)
        with self.assertRaisesRegex(preview.ReviewError, "private_workspace_required"):
            self.run_archive(path)
        self.workspace.chmod(0o700)
        self.assertEqual(bulk.MAX_ARCHIVE, 10 * 1024 ** 3)
        self.assertEqual(bulk.MAX_WORKSPACE, 50 * 1024 ** 3)


    def test_inventory_all_documents_and_project_folders(self):
        path = self.zip("dossiers.zip", [
            ("Archief/2022/Project Noord/01 Offerteaanvragen/aanvraag.pdf", b"fixture request"),
            ("Archief/2022/Project Noord/02 Tekeningen/gevel.dwg", b"fixture drawing"),
            ("Archief/2022/Project Noord/03 Calculaties/begroting.calc", self.first),
            ("Archief/2022/Project Noord/04 Offertes/offerte.pdf", b"fixture offer"),
            ("Archief/2022/Project Noord/05 Opdracht/contract.pdf", b"fixture contract"),
            ("Archief/2022/Project Noord/overig/onbekend.dat", b"unknown"),
            ("Archief/2023/Project Zuid/02 Tekeningen/gevel.dwg", b"fixture drawing"),
            ("Archief/2023/Project Zuid/03 Calculaties/raming.calc", self.second),
            ("Archief/2023/Project Zuid/Offertes/offerteaanvraag.pdf", b"conflict"),
            ("Archief/2023/Project Zuid/overig/nested.zip", b"not expanded"),
            ("Archief/2023/Tekeningen/zonder-project.pdf", b"unassigned"),
            ("los.pdf", b"unassigned")
        ])
        result = self.run_archive(path)
        inventory = result["dossier_inventory"]
        self.assertEqual(len(inventory["files"]), 12)
        self.assertEqual(len(inventory["project_candidates"]), 2)
        self.assertEqual(inventory["unassigned_file_count"], 2)
        groups = {g["suggested_name"]: g for g in inventory["project_candidates"]}
        self.assertEqual(groups["Project Noord"]["role_counts"]["aanvraag"], 1)
        self.assertEqual(groups["Project Noord"]["role_counts"]["opdracht"], 1)
        self.assertEqual(groups["Project Noord"]["file_count"], 6)
        self.assertEqual(groups["Project Zuid"]["file_count"], 4)
        self.assertEqual(groups["Project Noord"]["verified_building_ids"], [])
        self.assertIsNone(groups["Project Noord"]["verified_project_id"])
        self.assertIn("verify_project_stage_from_documents", groups["Project Noord"]["proposed_checks"])
        drawings = [f for f in inventory["files"] if f["member"].endswith("gevel.dwg")]
        self.assertEqual(drawings[0]["sha256"], drawings[1]["sha256"])
        self.assertNotEqual(drawings[0]["candidate_id"], drawings[1]["candidate_id"])
        self.assertEqual(drawings[0]["identical_content_occurrences"], 2)
        conflict = next(f for f in inventory["files"] if f["member"].endswith("offerteaanvraag.pdf"))
        self.assertEqual(conflict["classification_status"], "conflicting_hints")
        self.assertEqual(conflict["suggested_role"], "onbekend")
        nested = next(f for f in inventory["files"] if f["member"].endswith("nested.zip"))
        self.assertTrue(nested["nested_archive"])
        self.assertFalse(inventory["document_content_inspected"])
        self.assertFalse(inventory["canonical_records_created"])
        self.assertFalse(inventory["documents_linked"])
        self.assertIn("Archief/2022/Project Noord/02 Tekeningen", inventory["directories"])

    def test_inventory_only_without_reader_and_preserves_full_review(self):
        path = self.tar("complete.tar.gz", [
            ("Werk A/Calculaties/a.calc", self.first),
            ("Werk A/Tekeningen/plattegrond.pdf", b"fixture drawing"),
            ("Werk A/Offerteaanvragen/aanvraag.docx", b"fixture request")
        ])
        reviewed = self.run_archive(path)
        def missing():
            raise AssertionError("inventory must not need a native Access reader")
        inventory_only = bulk.review_archive(path, self.workspace, missing, inventory_only=True)
        self.assertEqual(inventory_only["status"], "inventory_review_required")
        self.assertEqual(inventory_only["mode"], "inventory_only")
        self.assertEqual(inventory_only["calc_files"], 1)
        self.assertEqual(inventory_only["dossier_inventory"], reviewed["dossier_inventory"])
        self.assertEqual(inventory_only["counts"]["reviewed"], 0)
        digest = reviewed["archive"]["sha256"]
        self.assertEqual(json.loads((self.workspace / "batches" / (digest + ".json")).read_text()), reviewed)
        self.assertTrue((self.workspace / "batches" / (digest + ".inventory.json")).exists())
        self.assertFalse(inventory_only["canonical_import_performed"])

    def test_empty_and_unknown_folders_do_not_create_records(self):
        path = self.root / "folders.zip"
        with zipfile.ZipFile(path, "w") as archive:
            archive.writestr("Archief/2020/Lege map/", b"")
            archive.writestr("Archief/2020/diversen/tekst.txt", b"private fixture")
            archive.writestr("Archief/2020/los.calc", self.first)
        result = bulk.review_archive(path, self.workspace, inventory_only=True)
        inventory = result["dossier_inventory"]
        self.assertIn("Archief/2020/Lege map", inventory["directories"])
        self.assertEqual(inventory["project_candidates"], [])
        self.assertEqual(inventory["unassigned_file_count"], 2)
        self.assertFalse(inventory["canonical_records_created"])

    def test_no_reader_is_batch_blocker(self):
        path = self.zip("a.zip", [("a.calc", self.first)])
        def missing():
            raise preview.ReviewError("calc_reader_missing_mdbtools")
        with self.assertRaisesRegex(preview.ReviewError, "missing_mdbtools"):
            bulk.review_archive(path, self.workspace, missing)


if __name__ == "__main__":
    result = unittest.main(exit=False)
    if result.result.wasSuccessful():
        print("OFFICE_CALC_ACCESS_ARCHIVE_REVIEW=PASS synthetic_reader_only")
    else:
        raise SystemExit(1)
