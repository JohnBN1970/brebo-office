#!/usr/bin/env python3
"""Synthetic cross-language upload -> verified inventory -> owner-visible status."""
import hashlib
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch
import zipfile

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "calc"))
import process_uploaded_archive as worker
import import_access_archive as bulk
import import_access_preview as preview

REPO = Path(__file__).resolve().parents[2]
PHP = REPO / "office-independent/src/Documents/OfficeArchiveUpload.php"


class UploadInventoryTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.space = patch.object(bulk, "FREE_RESERVE", 0)
        self.space.start()
        self.addCleanup(self.space.stop)
        self.buffer = patch.object(worker, "WORKER_BUFFER", 0)
        self.buffer.start()
        self.addCleanup(self.buffer.stop)

    def php(self, source, *args, data=b""):
        code = ("require $argv[1]; $s=new \\Brebo\\Office\\Documents\\OfficeArchiveUpload"
                "($argv[2],static fn()=>200*1024**3); " + source)
        out = subprocess.run(["php", "-r", code, str(PHP), str(self.root), *args],
                             input=data, capture_output=True, check=True)
        return json.loads(out.stdout)

    def upload(self, data, name="projects.zip", owner="7"):
        return self.php(
            "$b=stream_get_contents(STDIN);$j=$s->begin($argv[3],$argv[4],strlen($b));"
            "$id=$j['id'];for($i=0;$i<strlen($b);$i+=\\Brebo\\Office\\Documents\\OfficeArchiveUpload::CHUNK_BYTES){"
            "$c=substr($b,$i,\\Brebo\\Office\\Documents\\OfficeArchiveUpload::CHUNK_BYTES);"
            "$j=$s->chunk($argv[3],$id,$i,$c,hash('sha256',$c));}echo json_encode($j);",
            owner, name, data=data)

    def zip(self, entries):
        data = io.BytesIO()
        with zipfile.ZipFile(data, "w") as archive:
            for path, content in entries:
                archive.writestr(path, content)
        return data.getvalue()

    def status(self, job):
        return self.php("echo json_encode($s->status('7',$argv[3]));", job)

    def test_exact_upload_to_inventory_and_status(self):
        data = self.zip([("Archief/Project A/Tekeningen/gevel.pdf", b"drawing"),
                         ("Archief/Project A/Calculaties/raming.calc", b"fixture"),
                         ("Archief/Project B/Offerteaanvragen/aanvraag.pdf", b"request")])
        j = self.upload(data)
        self.assertEqual(j["inventory"]["state"], "awaiting_inventory")
        result = worker.process(self.root, "7", j["id"])
        self.assertEqual(result["state"], "inventory_ready")
        self.assertEqual(result["archive_sha256"], hashlib.sha256(data).hexdigest())
        self.assertEqual(result["files"], 3)
        self.assertEqual(result["candidates"], 2)
        self.assertEqual(result["calc_files"], 1)
        self.assertFalse(result["canonical_records_created"])
        manifest = self.root / j["id"] / "inventory-work/batches" / (result["archive_sha256"] + ".inventory.json")
        self.assertEqual(hashlib.sha256(manifest.read_bytes()).hexdigest(), result["manifest_sha256"])
        self.assertEqual((self.root / j["id"] / "archive.bin").read_bytes(), data)
        exposed = self.status(j["id"])["inventory"]
        self.assertEqual(exposed["state"], "inventory_ready")
        self.assertEqual(exposed["candidates"], 2)
        self.assertNotIn("owner", exposed)
        self.assertEqual(self.php("echo json_encode($s->list('8'));"), [])
        self.assertEqual(worker.process(self.root, "7", j["id"])["manifest_sha256"], result["manifest_sha256"])

    def test_document_evidence_in_same_upload_scope(self):
        raw = b"Projectadres: Teststraat 10\n1234 AB Teststad\nFactuuradres: Anderelaan 2\n"
        data = self.zip([("A/Offerteaanvragen/aanvraag.txt", raw),
                         ("A/Offerteaanvragen/kopie.txt", raw),
                         ("B/Offerteaanvragen/aanvraag.txt", raw),
                         ("B/Tekeningen/gevel.dwg", b"fixture")])
        j = self.upload(data)
        result = worker.process(self.root, "7", j["id"])
        self.assertEqual(result["content_scanned"], 3)
        self.assertEqual(result["content_pending"], 1)
        self.assertEqual(result["site_address_observations"], 2)
        exposed = self.status(j["id"])["inventory"]
        self.assertEqual(exposed["content_scanned"], 3)
        self.assertEqual(exposed["site_address_observations"], 2)
        self.assertTrue(all(c["site_hints"] == 1 for c in exposed["candidate_preview"]))
        hint = exposed["candidate_preview"][0]["first_site_hint"]
        self.assertIn("Teststraat", hint["value"])
        self.assertNotIn("Anderelaan", hint["value"])
        self.assertIn("source_name", hint)
        manifest = self.root / j["id"] / "inventory-work/batches" / (result["archive_sha256"] + ".inventory.json")
        inventory = json.loads(manifest.read_text())["dossier_inventory"]
        self.assertTrue(inventory["document_content_inspected"])
        sources = [f for f in inventory["files"] if f["member"].endswith(".txt")]
        self.assertTrue(all(f["document_evidence"]["source_sha256"] == f["sha256"] for f in sources))
        self.assertFalse(inventory["canonical_records_created"])
        index = self.root / j["id"] / "address-proposals.json"
        self.assertEqual(hashlib.sha256(index.read_bytes()).hexdigest(), result["address_index_sha256"])
        page = self.php("echo json_encode($s->addressProposals('7',$argv[3],$argv[4],0));",
                        j["id"], result["manifest_sha256"])
        self.assertEqual(page["total"], 2)
        self.assertEqual(len(page["rows"]), 2)
        proposal = page["rows"][0]
        self.assertEqual(proposal["source_sha256"], hashlib.sha256(raw).hexdigest())
        self.assertEqual(self.php("echo json_encode($s->addressProposal('7',$argv[3],$argv[4],$argv[5]));",
                                  j["id"], result["manifest_sha256"], proposal["id"]), proposal)
        for owner, manifest in [("8", result["manifest_sha256"]), ("7", "0"*64)]:
            denied = self.php("try{$s->addressProposals($argv[3],$argv[4],$argv[5],0);echo json_encode(false);}catch(DomainException $e){echo json_encode(true);}",
                              owner, j["id"], manifest)
            self.assertTrue(denied)
        index.chmod(0o600)
        index.write_bytes(index.read_bytes()+b" ")
        self.assertTrue(self.php("try{$s->addressProposals('7',$argv[3],$argv[4],0);echo json_encode(false);}catch(DomainException $e){echo json_encode(true);}",
                                 j["id"], result["manifest_sha256"]))

    def test_wrong_owner_and_changed_bytes(self):
        j = self.upload(self.zip([("a.calc", b"fixture")]))
        with self.assertRaisesRegex(preview.ReviewError, "not_received_or_forbidden"):
            worker.process(self.root, "8", j["id"])
        source = self.root / j["id"] / "archive.bin"
        with source.open("r+b") as f:
            f.write(b"x")
        result = worker.process(self.root, "7", j["id"])
        self.assertEqual(result["state"], "blocked")
        self.assertEqual(result["reason"], "upload_inventory_chunk_mismatch")
        self.assertEqual(self.status(j["id"])["inventory"]["state"], "blocked")

    def test_unsafe_archive_and_forged_status(self):
        j = self.upload(self.zip([("../escape.calc", b"fixture")]))
        result = worker.process(self.root, "7", j["id"])
        self.assertEqual(result["state"], "blocked")
        self.assertFalse((self.root / "escape.calc").exists())
        result["owner"] = "8"
        bulk.atomic_manifest(self.root / j["id"] / "inventory-status.json", result)
        self.assertEqual(self.status(j["id"])["inventory"]["state"], "inventory_status_unavailable")

    def test_incomplete_upload_is_not_processed(self):
        j = self.php("echo json_encode($s->begin('7','pending.zip',10));")
        with self.assertRaisesRegex(preview.ReviewError, "not_received_or_forbidden"):
            worker.process(self.root, "7", j["id"])
        self.assertEqual(self.status(j["id"])["inventory"]["state"], "not_received")
        self.php("$s->cancel('7',$argv[3]); echo json_encode(true);",j["id"])
        self.assertFalse((self.root / j["id"]).exists())

    def test_worker_lock_and_manifest_bound(self):
        j = self.upload(self.zip([("A/Tekeningen/gevel.pdf", b"fixture")]))
        with worker.locked(self.root / worker.WORKER_LOCK, create=True):
            with self.assertRaisesRegex(preview.ReviewError, "busy"):
                worker.process(self.root, "7", j["id"])
            self.assertEqual(self.status(j["id"])["inventory"]["state"], "awaiting_inventory")
        with patch.object(bulk, "MAX_INVENTORY_MANIFEST", 1):
            result = worker.process(self.root, "7", j["id"])
        self.assertEqual(result["reason"], "calc_archive_inventory_manifest_limit")
        self.assertEqual(worker.process(self.root, "7", j["id"])["state"], "inventory_ready")


if __name__ == "__main__":
    unittest.main()
