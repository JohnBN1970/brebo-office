#!/usr/bin/env python3
"""Synthetic cross-language upload -> verified inventory -> owner-visible status."""
import hashlib
import io
import json
import lzma
import os
from pathlib import Path
import subprocess
import sys
import tarfile
import tempfile
import time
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

    def test_deal_calc_queue_is_scoped_and_never_approved(self):
        import review_uploaded_calc as calc
        data = b"\x00\x01\x00\x00Standard Jet DB" + b"\x00" * 100
        job = self.php(
            "$b=stream_get_contents(STDIN);$j=$s->beginCalcPreview('7','pilot.calc',strlen($b),14,3);"
            "echo json_encode($s->chunk('7',$j['id'],0,$b,hash('sha256',$b)));", data=data)
        self.assertEqual(job["kind"], "calc_preview")
        self.assertEqual(job["deal_revision"], 3)
        self.assertEqual(self.php("echo json_encode($s->list('7'));"), [])
        self.assertEqual(self.php("echo json_encode($s->listCalcPreviews('8',14));"), [])
        self.assertEqual(self.php("echo json_encode($s->listCalcPreviews('7',15));"), [])
        self.assertEqual(len(self.php("echo json_encode($s->listCalcPreviews('7',14));")), 1)
        with self.assertRaisesRegex(preview.ReviewError, "not_received_or_forbidden"):
            worker.process(self.root, "7", job["id"])
        with self.assertRaisesRegex(preview.ReviewError, "not_received_or_forbidden"):
            worker.process(self.root, "8", job["id"], calc_preview=True)
        evidence = {"source_sha256": hashlib.sha256(data).hexdigest(),
                    "source_manifest_sha256": "a"*64, "review_sha256": "c"*64, "source_retained": True,
                    "direct_total": "46.00000000", "labor_hours": "1.0000", "sale_ex_vat": "50.60",
                    "vat_amount": "10.63", "sale_incl_vat": "61.23", "record_count": 55, "line_count": 7,
                    "work_budget_line_count": 14, "budget_persisted": False,
                    "structure_semantics_verified": False, "commercial_reconciled": False,
                    "import_approved": False}
        with patch.object(calc,"review_received_calc",return_value=evidence):
            result = worker.process(self.root,"7",job["id"],calc_preview=True,pending_only=True)
        self.assertEqual(result["state"], "calc_preview_ready")
        self.assertFalse(result["canonical_records_created"])
        self.assertFalse(result["import_approved"])
        status = self.status(job["id"])["inventory"]
        self.assertEqual(status["record_count"], 55)
        self.assertEqual(status["line_count"], 7)
        self.assertEqual(status["sale_ex_vat"], "50.60")
        self.assertEqual(status["work_budget_line_count"],14)
        self.assertEqual((self.root/job["id"]/"archive.bin").read_bytes(),data)
        self.assertEqual(worker.process(self.root,"7",job["id"],calc_preview=True,pending_only=True),
                         {"state":"skipped_not_pending"})
        # Original source, scope and boundary are checked independently.
        path=self.root/job["id"]/"inventory-status.json"
        bad=json.loads(path.read_text())
        bad["deal_revision"]=4
        path.chmod(0o600)
        path.write_text(json.dumps(bad))
        self.assertEqual(self.status(job["id"])["inventory"]["state"],"inventory_status_unavailable")
        (self.root/job["id"]/"archive.bin").write_bytes(data[:-1]+b"x")
        with patch.object(calc,"review_received_calc",return_value=evidence) as reader:
            changed=worker.process(self.root,"7",job["id"],calc_preview=True)
        self.assertEqual(changed["state"],"blocked")
        reader.assert_not_called()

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

    def test_pending_worker_selection_is_rechecked_under_lock(self):
        j = self.upload(self.zip([("A/Offerteaanvragen/a.txt", b"Projectadres: Teststraat 10\n1234 AB Teststad\n")]))
        pick = self.php("echo json_encode($s->nextPendingInventory(static fn($owner)=>$owner==='7'));")
        self.assertEqual(pick, {"owner":"7","id":j["id"]})
        result = worker.process(self.root, "7", j["id"], pending_only=True)
        self.assertEqual(result["state"], "inventory_ready")
        status = self.root/j["id"]/"inventory-status.json"
        before = status.read_bytes()
        self.assertEqual(worker.process(self.root,"7",j["id"],pending_only=True),{"state":"skipped_not_pending"})
        self.assertEqual(status.read_bytes(),before)
        self.assertIsNone(self.php("echo json_encode($s->nextPendingInventory(static fn($owner)=>true));"))
        broken = self.upload(b"not an archive")
        self.assertEqual(worker.process(self.root,"7",broken["id"],pending_only=True)["state"],"blocked")
        before=(self.root/broken["id"]/"inventory-status.json").read_bytes()
        self.assertEqual(worker.process(self.root,"7",broken["id"],pending_only=True),{"state":"skipped_not_pending"})
        self.assertEqual((self.root/broken["id"]/"inventory-status.json").read_bytes(),before)
        self.assertIsNone(self.php("echo json_encode($s->nextPendingInventory(static fn($owner)=>true));"))
        # Explicit owner/job retry still exists, with the original error contract.
        self.assertEqual(worker.process(self.root,"7",broken["id"])["state"],"blocked")

    def test_prepared_document_sources_are_bounded_and_exact(self):
        raw=b"Projectadres: Teststraat 10\n1234 AB Teststad\n"
        content=b"Original drawing fixture"
        j=self.upload(self.zip([("A/Offerteaanvragen/aanvraag.txt",raw),
                                ("A/Tekeningen/gevel.pdf",content),
                                ("A/Tekeningen/kopie.pdf",content),
                                ("A/Tekeningen/gevel.dwg",b"CAD"),
                                ("B/Tekeningen/privaat.pdf",b"other")]))
        result=worker.process(self.root,"7",j["id"])
        self.assertEqual(result["state"],"inventory_ready")
        folder=self.root/j["id"]
        index=json.loads((folder/"project-documents.json").read_text())
        self.assertEqual(result["prepared_documents"],3)
        self.assertEqual(len(list((folder/"document-stage").iterdir())),2)
        self.assertEqual((folder/"document-stage"/hashlib.sha256(content).hexdigest()).read_bytes(),content)
        self.assertTrue(all(d["source_member"].startswith("A/") for d in index["documents"]))
        self.assertEqual(worker.process(self.root,"7",j["id"])["document_index_sha256"],result["document_index_sha256"])
        target=folder/"document-stage"/hashlib.sha256(content).hexdigest()
        target.chmod(0o600)
        target.write_bytes(b"changed")
        self.assertEqual(worker.process(self.root,"7",j["id"])["state"],"blocked")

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
                                  j["id"], result["manifest_sha256"], proposal["id"]), {k:v for k,v in proposal.items() if k != "decision"})
        for owner, manifest in [("8", result["manifest_sha256"]), ("7", "0"*64)]:
            denied = self.php("try{$s->addressProposals($argv[3],$argv[4],$argv[5],0);echo json_encode(false);}catch(DomainException $e){echo json_encode(true);}",
                              owner, j["id"], manifest)
            self.assertTrue(denied)
        index.chmod(0o600)
        index.write_bytes(index.read_bytes()+b" ")
        self.assertTrue(self.php("try{$s->addressProposals('7',$argv[3],$argv[4],0);echo json_encode(false);}catch(DomainException $e){echo json_encode(true);}",
                                 j["id"], result["manifest_sha256"]))

    def test_address_decision_history_and_scope(self):
        raw = b"Projectadres: Teststraat 10\n1234 AB Teststad\n"
        j = self.upload(self.zip([("A/Offerteaanvragen/aanvraag.txt",raw)]))
        result = worker.process(self.root,"7",j["id"])
        manifest=result["manifest_sha256"]
        args=(j["id"],manifest)
        page=self.php("echo json_encode($s->addressProposals('7',$argv[3],$argv[4],0));",*args)
        proposal=page["rows"][0]["id"]
        self.assertIsNone(page["rows"][0]["decision"])
        review_path=REPO/"office-independent/src/Documents/OfficeArchiveAddressReview.php"
        command=(
            "require $argv[5];$e=$s->addressProposal('7',$argv[3],$argv[4],$argv[6]);"
            "$d=\\Brebo\\Office\\Documents\\OfficeArchiveAddressReview::decision($argv[7],null,$argv[8],null,null);"
            "try{echo json_encode($s->saveAddressDecision('7',$argv[3],$argv[4],$e,(int)$argv[9],$d));}"
            "catch(DomainException $ex){echo json_encode(['error'=>$ex->getMessage()]);}")
        def decide(choice,reason,revision):
            return self.php(command,*args,str(review_path),proposal,choice,reason,str(revision))
        first=decide("manual_review","Meerdere woonblokken mogelijk",0)
        self.assertEqual(first["revision"],1)
        self.assertFalse(first["import_authorized"])
        self.assertEqual(decide("manual_review","Meerdere woonblokken mogelijk",0),first)
        self.assertEqual(decide("not_project_address","Geen werklocatie",0)["error"],"address_decision_revision_conflict")
        with worker.locked(self.root/worker.WORKER_LOCK,create=True):
            self.assertEqual(decide("not_project_address","Geen werklocatie",1)["error"],"address_review_inventory_busy")
        second=decide("not_project_address","Geen werklocatie",1)
        self.assertEqual(second["revision"],2)
        ledger=self.root/j["id"]/"address-decisions.json"
        records=json.loads(ledger.read_text())["records"]
        self.assertEqual(len(records),2)
        self.assertEqual(records[1]["previous_hash"],records[0]["record_hash"])
        self.assertEqual(records[0]["source_sha256"],hashlib.sha256(raw).hexdigest())
        self.assertFalse(records[1]["canonical_records_created"])
        page=self.php("echo json_encode($s->addressProposals('7',$argv[3],$argv[4],0));",*args)
        self.assertEqual(page["decision_counts"]["not_project_address"],1)
        self.assertEqual(page["rows"][0]["decision"],second)
        self.assertNotIn("building_id",page["rows"][0]["decision"])
        self.assertEqual(worker.process(self.root,"7",j["id"])["manifest_sha256"],manifest)
        self.assertEqual(decide("not_project_address","Geen werklocatie",1),second)
        self.assertEqual(len(json.loads(ledger.read_text())["records"]),2)
        checked=self.php("echo json_encode($s->withAddressDecision('7',$argv[3],$argv[4],$argv[5],2,$argv[6],static fn($context)=>['archive'=>$context['archive_sha256'],'source'=>$context['evidence']['source_sha256'],'revision'=>$context['record']['revision']]));",
                         j["id"],manifest,proposal,second["record_hash"])
        self.assertEqual(checked,{"archive":result["archive_sha256"],"source":hashlib.sha256(raw).hexdigest(),"revision":2})
        dossier=self.php("echo json_encode($s->withAddressDecision('7',$argv[3],$argv[4],$argv[5],2,$argv[6],static fn($context)=>$context['dossier']));",
                         j["id"],manifest,proposal,second["record_hash"])
        self.assertEqual(dossier["source_folder"],"A")
        self.assertEqual(dossier["file_count"],1)
        self.assertEqual(dossier["role_counts"],{"aanvraag":1})
        doc_args=(j["id"],manifest,proposal,second["record_hash"])
        prepared=self.php("echo json_encode($s->withAddressDecision('7',$argv[3],$argv[4],$argv[5],2,$argv[6],static fn($context)=>$context['documents'],true));",*doc_args)
        self.assertEqual(len(prepared),1)
        self.assertNotIn("path",prepared[0])
        self.assertEqual(prepared[0]["sha256"],hashlib.sha256(raw).hexdigest())
        selected=self.php("echo json_encode($s->withAddressDecision('7',$argv[3],$argv[4],$argv[5],2,$argv[6],static fn($context)=>hash_file('sha256',$context['document']['path']),true,$argv[7]));",*doc_args,prepared[0]["id"])
        self.assertEqual(selected,prepared[0]["sha256"])
        bad="try{$s->withAddressDecision('7',$argv[3],$argv[4],$argv[5],2,$argv[6],static fn($x)=>throw new RuntimeException('called'),true,$argv[7]);echo json_encode(false);}catch(DomainException $ex){echo json_encode(true);}"
        self.assertTrue(self.php(bad,*doc_args,"0"*64))
        path=self.root/j["id"]/"document-stage"/prepared[0]["sha256"]
        path.chmod(0o600)
        path.write_bytes(b"x"*len(raw))
        self.assertTrue(self.php(bad,*doc_args,prepared[0]["id"]))
        path.write_bytes(raw)
        path.chmod(0o400)

        denied=self.php("try{$s->withAddressDecision('7',$argv[3],$argv[4],$argv[5],1,$argv[6],static fn($x)=>throw new RuntimeException('called'));echo json_encode(false);}catch(DomainException $ex){echo json_encode(true);}",
                        j["id"],manifest,proposal,first["record_hash"])
        self.assertTrue(denied)
        # A new extraction version keeps the history but cannot inherit its authority.
        status_path=self.root/j["id"]/"inventory-status.json"
        index_path=self.root/j["id"]/"address-proposals.json"
        status=json.loads(status_path.read_text())
        index=json.loads(index_path.read_text())
        changed="a"*64 if manifest!="a"*64 else "b"*64
        index["manifest_sha256"]=changed
        bulk.atomic_manifest(index_path,index)
        status["manifest_sha256"]=changed
        status["address_index_sha256"]=hashlib.sha256(index_path.read_bytes()).hexdigest()
        bulk.atomic_manifest(status_path,status)
        changed_page=self.php("echo json_encode($s->addressProposals('7',$argv[3],$argv[4],0));",j["id"],changed)
        self.assertIsNone(changed_page["rows"][0]["decision"])
        self.assertEqual(changed_page["decision_counts"]["unreviewed"],1)
        self.assertEqual(len(json.loads(ledger.read_text())["records"]),2)
        # A changed ledger is not silently treated as an empty review.
        tampered=json.loads(ledger.read_text())
        tampered["records"][0]["decision"]["reason"]="gewijzigd"
        bulk.atomic_manifest(ledger,tampered)
        self.assertTrue(self.php("try{$s->addressProposals('7',$argv[3],$argv[4],0);echo json_encode(false);}catch(RuntimeException $e){echo json_encode(true);}",j["id"],changed))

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

    def test_invalid_xz_reports_blocked_and_releases_global_lock(self):
        broken=self.upload(b"\xfd7zXZ\x00"+b"\x00"*64,name="broken.tar.xz")
        result=worker.process(self.root,"7",broken["id"])
        self.assertEqual(result["state"],"blocked")
        self.assertEqual(result["reason"],"calc_archive_tar_decode_failed")
        exposed=self.status(broken["id"])["inventory"]
        self.assertEqual(exposed["state"],"blocked")
        self.assertEqual(exposed["reason"],"calc_archive_tar_decode_failed")
        raw=io.BytesIO()
        with tarfile.open(fileobj=raw,mode="w") as archive:
            item=tarfile.TarInfo("A/Offerteaanvragen/a.txt")
            content=b"Projectadres: Teststraat 10\n1234 AB Teststad\n"
            item.size=len(content)
            archive.addfile(item,io.BytesIO(content))
        valid=self.upload(lzma.compress(raw.getvalue()),name="valid.tar.xz")
        self.assertEqual(worker.process(self.root,"7",valid["id"])["state"],"inventory_ready")

    def test_whole_archive_resource_failure_blocks_and_releases_worker(self):
        raw = io.BytesIO()
        with tarfile.open(fileobj=raw, mode="w:gz", format=tarfile.PAX_FORMAT,
                          pax_headers={"comment":"x"*2048}) as archive:
            item=tarfile.TarInfo("tiny.txt")
            item.size=1
            archive.addfile(item,io.BytesIO(b"x"))
        job=self.upload(raw.getvalue(),name="metadata.tar.gz")
        with patch.object(bulk,"MAX_EXPANDED",1024):
            result=worker.process(self.root,"7",job["id"])
        self.assertEqual(result["state"],"blocked")
        self.assertEqual(result["reason"],"calc_archive_expansion_limit")
        self.assertEqual(self.status(job["id"])["inventory"]["state"],"blocked")
        # Timeout during the later document pass must be a job-level failure
        # and not leave the global worker lock held.
        valid=self.upload(self.zip([("A/Offerteaanvragen/a.txt",b"Projectadres: Teststraat 10\n1234 AB Teststad\n")]))
        with patch.object(bulk,"MAX_PROCESS_SECONDS",0.15), patch.object(worker.project_documents,"prepare",side_effect=lambda *a:time.sleep(2)):
            result=worker.process(self.root,"7",valid["id"])
        self.assertEqual(result["state"],"blocked")
        self.assertEqual(result["reason"],"calc_archive_processing_timeout")
        self.assertEqual(worker.process(self.root,"7",valid["id"])["state"],"inventory_ready")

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
