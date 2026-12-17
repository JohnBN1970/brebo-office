#!/usr/bin/env python3
"""Offline inventory worker for an exact, received Office archive upload.

Production entry is the trusted CLI PHP authorization wrapper, not HTTP.
No extraction of arbitrary paths, MDB dependency, external call or canonical write.
"""
import argparse
import contextlib
import fcntl
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import stat
import sys
import time

import import_access_archive as bulk
import import_access_preview as preview
import prepare_archive_project_documents as project_documents

CHUNK_BYTES = 8 * 1024 ** 2
MAX_BYTES = 10 * 1024 ** 3
MAX_JOBS = 128
WORKER_BUFFER = 512 * 1024 ** 2
MAX_ADDRESS_INDEX = 8 * 1024 ** 2
CONTRACT = "office-archive-upload-inventory-v1"
JOB_ID = re.compile(r"[a-f0-9]{32}\Z")
OWNER = re.compile(r"[1-9][0-9]{0,18}\Z")
HEX = re.compile(r"[a-f0-9]{64}\Z")
WORKER_LOCK = ".inventory-worker.lock"


def fail(code):
    raise preview.ReviewError(code)


@contextlib.contextmanager
def private_file(path, *, create=False, write=False):
    flags = (os.O_RDWR if write else os.O_RDONLY) | os.O_NOFOLLOW | os.O_NONBLOCK
    if create:
        flags |= os.O_CREAT
    fd = os.open(path, flags, 0o600)
    with os.fdopen(fd, "r+b" if write else "rb") as stream:
        info = os.fstat(stream.fileno())
        if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid()
                or info.st_mode & 0o077 or info.st_nlink != 1):
            fail("upload_inventory_private_file_required")
        yield stream, info


@contextlib.contextmanager
def locked(path, *, create=False):
    with private_file(path, create=create, write=True) as (stream, _):
        try:
            fcntl.flock(stream, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            fail("upload_inventory_busy")
        try:
            yield
        finally:
            fcntl.flock(stream, fcntl.LOCK_UN)


def read_job(directory):
    bulk.private_directory(directory)
    with private_file(directory / "upload.json") as (stream, info):
        if info.st_size > 262144:
            fail("upload_inventory_metadata_invalid")
        job = json.load(stream)
    if (not isinstance(job, dict) or job.get("id") != directory.name
            or not isinstance(job.get("owner"), str) or not OWNER.fullmatch(job["owner"])
            or type(job.get("size")) is not int or not 1 <= job["size"] <= MAX_BYTES
            or type(job.get("offset")) is not int or not 0 <= job["offset"] <= job["size"]
            or job.get("state") not in ("receiving", "received_unverified")
            or (job["state"] == "received_unverified") != (job["offset"] == job["size"])
            or (job["offset"] != job["size"] and job["offset"] % CHUNK_BYTES)
            or not isinstance(job.get("hashes"), list)
            or len(job["hashes"]) != (job["offset"] + CHUNK_BYTES - 1) // CHUNK_BYTES
            or any(not isinstance(h, str) or not HEX.fullmatch(h) for h in job["hashes"])):
        fail("upload_inventory_metadata_invalid")
    if "kind" in job:
        if (job["kind"] != "calc_preview" or not 24 <= job["size"] <= CHUNK_BYTES
                or type(job.get("deal_id")) is not int or job["deal_id"] < 1
                or type(job.get("deal_revision")) is not int or job["deal_revision"] < 1
                or not isinstance(job.get("name"), str)
                or not job["name"].lower().endswith(".calc")):
            fail("upload_inventory_metadata_invalid")
    return job


def exact_source(directory, job):
    digest = hashlib.sha256()
    remaining = job["size"]
    with private_file(directory / "archive.bin") as (stream, initial):
        if initial.st_size != remaining:
            fail("upload_inventory_source_changed")
        for expected in job["hashes"]:
            length = min(CHUNK_BYTES, remaining)
            data = stream.read(length)
            if len(data) != length or hashlib.sha256(data).hexdigest() != expected:
                fail("upload_inventory_chunk_mismatch")
            digest.update(data)
            remaining -= length
        final = os.fstat(stream.fileno())
        if (remaining or stream.read(1) or
                (initial.st_size, initial.st_mtime_ns, initial.st_ctime_ns) !=
                (final.st_size, final.st_mtime_ns, final.st_ctime_ns)):
            fail("upload_inventory_source_changed")
    return digest.hexdigest()


def check_capacity(root):
    jobs = []
    for path in root.iterdir():
        if path.name in (".lock", WORKER_LOCK):
            with private_file(path):
                pass
            continue
        if not JOB_ID.fullmatch(path.name) or path.is_symlink() or len(jobs) >= MAX_JOBS:
            fail("upload_inventory_storage_invalid")
        jobs.append(read_job(path))
    remaining = sum(job["size"] - job["offset"] for job in jobs)
    if shutil.disk_usage(root).free < remaining + bulk.FREE_RESERVE + WORKER_BUFFER:
        fail("upload_inventory_insufficient_space")


def process(root, owner, job_id, *, pending_only=False, calc_preview=False):
    with bulk.processing_deadline():
        return process_within_deadline(root, owner, job_id, pending_only=pending_only, calc_preview=calc_preview)


def process_within_deadline(root, owner, job_id, *, pending_only=False, calc_preview=False):
    root = Path(root)
    if (not root.is_absolute() or root.is_symlink()
            or root.resolve().is_relative_to(preview.REPO)
            or not OWNER.fullmatch(owner) or not JOB_ID.fullmatch(job_id)):
        fail("upload_inventory_scope_invalid")
    root = bulk.private_directory(root.resolve(strict=True))
    directory = root / job_id
    # Serialize inventory workers. Hold the upload lock only for admission;
    # normal upload/list requests stay available during archive parsing.
    with locked(root / WORKER_LOCK, create=True):
        with locked(root / ".lock"):
            job = read_job(directory)
            if (job["owner"] != owner or job["state"] != "received_unverified"
                    or calc_preview != (job.get("kind") == "calc_preview")):
                fail("upload_inventory_not_received_or_forbidden")
            # CLI queue selection is only a hint. Recheck under the actual
            # worker lock so two invocations cannot reprocess a completed job.
            if pending_only:
                status_path = directory / "inventory-status.json"
                if status_path.exists() or status_path.is_symlink():
                    with private_file(status_path):
                        pass
                    return {"state": "skipped_not_pending"}
            check_capacity(root)
        report = {"contract": CONTRACT, "job_id": job_id, "owner": owner,
                  "bytes": job["size"],
                  "chunk_commitment": hashlib.sha256("".join(job["hashes"]).encode("ascii")).hexdigest(),
                  "canonical_records_created": False, "knowledge_approved": False,
                  "updated_at": int(time.time())}
        if job.get("kind") == "calc_preview":
            report.update(kind="calc_preview", deal_id=job["deal_id"], deal_revision=job["deal_revision"])
        report_path = directory / "inventory-status.json"
        if report_path.exists() or report_path.is_symlink():
            with private_file(report_path):
                pass
        def publish(state, **fields):
            data = {**report, **fields, "state": state, "updated_at": int(time.time())}
            bulk.atomic_manifest(report_path, data)
            return data
        publish("processing")
        try:
            archive_hash = exact_source(directory, job)
            if job.get("kind") == "calc_preview":
                from review_uploaded_calc import review_received_calc
                result = review_received_calc(directory, archive_hash, job["size"])
                if exact_source(directory, job) != archive_hash:
                    fail("upload_inventory_source_changed")
                return publish("calc_preview_ready", **result)
            workspace = bulk.private_directory(directory / "inventory-work", create=True)
            result = bulk.review_archive(directory / "archive.bin", workspace, inventory_only=True,
                                         inspect_documents=True)
            if result["archive"] != {"sha256": archive_hash, "bytes": job["size"]}:
                fail("upload_inventory_source_changed")
            # Verify the received bytes again before publishing the proposal.
            if exact_source(directory, job) != archive_hash:
                fail("upload_inventory_source_changed")
            manifest = workspace / "batches" / (archive_hash + ".inventory.json")
            with private_file(manifest) as (stream, info):
                if info.st_size > bulk.MAX_INVENTORY_MANIFEST:
                    fail("upload_inventory_manifest_limit")
                manifest_hash = bulk.stream_hash(stream)
            inventory = result["dossier_inventory"]
            candidates = inventory["project_candidates"]
            rows = inventory["files"]
            scanned = sum(row.get("content_inspected", False) for row in rows)
            # Counts are source observations, not building counts. Duplicate
            # content in a dossier is one address observation, not new proof.
            address_observations = set()
            grouped = {}
            address_index = []
            candidate_names = {item['candidate_id']: item['suggested_name'] for item in candidates}
            for row in rows:
                for finding in row.get("document_evidence", {}).get("findings", []):
                    if finding["field"] != "site_address":
                        continue
                    loc = finding["locator"]
                    key = (row["candidate_id"], row["sha256"], loc["kind"],
                           loc["number"], loc["line"], finding["value"])
                    if key in address_observations:
                        continue
                    address_observations.add(key)
                    identity = hashlib.sha256(json.dumps(key, ensure_ascii=False, separators=(",", ":")).encode("utf-8")).hexdigest()
                    address_index.append({"id": identity, "candidate_id": row["candidate_id"],
                                          "candidate_name": candidate_names.get(row["candidate_id"]),
                                          "source_member": row["member"], "source_sha256": row["sha256"],
                                          "value": finding["value"], "locator": loc})
                    if row["candidate_id"]:
                        grouped.setdefault(row["candidate_id"], []).append({
                            "value": finding["value"][:200],
                            "source_name": PurePosixPath(row["member"]).name[:160],
                            "locator": loc})
            candidate_preview = []
            for item in candidates[:20]:
                hints = grouped.get(item["candidate_id"], [])
                candidate_preview.append({"name": item["suggested_name"][:160],
                                          "files": item["file_count"],
                                          "site_hints": len(hints),
                                          "first_site_hint": hints[0] if hints else None})
            # Keep source folder summaries separate from address evidence: adding
            # metadata must not change previously reviewed evidence fingerprints.
            referenced = {row["candidate_id"] for row in address_index if row["candidate_id"]}
            dossier_summaries = {item["candidate_id"]: {
                "candidate_id": item["candidate_id"], "source_folder": item["source_folder"],
                "suggested_name": item["suggested_name"], "file_count": item["file_count"],
                "role_counts": item["role_counts"], "nested_candidate": item["nested_candidate"],
            } for item in candidates if item["candidate_id"] in referenced}
            index_data = {"contract": "office-archive-address-proposals-v1", "job_id": job_id,
                          "archive_sha256": archive_hash, "manifest_sha256": manifest_hash,
                          "observations": address_index, "dossiers": dossier_summaries}
            index_bytes = len(json.dumps(index_data, ensure_ascii=False, indent=2).encode("utf-8")) + 1
            if len(address_index) > 3000 or index_bytes > MAX_ADDRESS_INDEX:
                fail("upload_inventory_address_index_limit")
            index_path = directory / "address-proposals.json"
            if index_path.exists() or index_path.is_symlink():
                with private_file(index_path):
                    pass
            bulk.atomic_manifest(index_path, index_data)
            with private_file(index_path) as (stream, _):
                index_hash = bulk.stream_hash(stream)
            prepared = project_documents.prepare(directory, archive_hash, rows, referenced)
            # Do not publish a preparation against an altered source.
            if exact_source(directory, job) != archive_hash:
                fail("upload_inventory_source_changed")
            document_index = {"contract": "office-archive-project-documents-v1",
                              "archive_sha256": archive_hash, "manifest_sha256": manifest_hash,
                              "job_id": job_id, "documents": prepared}
            document_path = directory / "project-documents.json"
            if document_path.exists() or document_path.is_symlink():
                with private_file(document_path):
                    pass
            if len(json.dumps(document_index, ensure_ascii=False, indent=2).encode("utf-8")) + 1 > 1024 ** 2:
                fail("upload_inventory_document_index_limit")
            bulk.atomic_manifest(document_path, document_index)
            with private_file(document_path) as (stream, _):
                document_hash = bulk.stream_hash(stream)
            return publish(
                "inventory_ready_with_errors" if result["unreadable_dossier_files"] else "inventory_ready",
                archive_sha256=archive_hash, manifest_sha256=manifest_hash,
                files=len(inventory["files"]), directories=len(inventory["directories"]),
                calc_files=result["calc_files"], candidates=len(candidates),
                unassigned=inventory["unassigned_file_count"],
                unreadable=result["unreadable_dossier_files"],
                distinct_content=inventory["distinct_hashed_content_count"],
                candidate_preview=candidate_preview,
                content_scanned=scanned, content_pending=len(rows) - scanned,
                site_address_observations=len(address_observations), address_index_sha256=index_hash,
                document_index_sha256=document_hash, prepared_documents=len(prepared),
            )
        except (preview.ReviewError, OSError, ValueError, KeyError, TypeError,
                MemoryError, EOFError, RuntimeError, bulk.tarfile.TarError,
                bulk.zipfile.BadZipFile) as exc:
            code = str(exc) if isinstance(exc, preview.ReviewError) else "upload_inventory_invalid_archive"
            if not re.fullmatch(r"(?:upload_inventory|calc_archive)_[a-z0-9_]{1,90}", code):
                code = "upload_inventory_invalid_archive"
            return publish("blocked", reason=code)


def main():
    if os.geteuid() == 0:
        print("OFFICE_UPLOAD_INVENTORY_BLOCKED nonroot_required", file=sys.stderr)
        return 2
    if sys.argv[1:] == ["--check-runtime"]:
        # All worker modules have already imported. No upload or DB access.
        if sys.version_info < (3, 9):
            print("OFFICE_ARCHIVE_PYTHON_UNSUPPORTED", file=sys.stderr)
            return 2
        print("OFFICE_ARCHIVE_PYTHON=" + ".".join(str(n) for n in sys.version_info[:3]))
        print("OFFICE_ARCHIVE_PDF_TEXT=" + ("AVAILABLE" if os.access("/usr/bin/pdftotext", os.X_OK) else "NOT_AVAILABLE"))
        # Import the complete preview module without reading a source or DB.
        try:
            import review_uploaded_calc
            print("OFFICE_CALC_PREVIEW_MODULE=AVAILABLE")
        except ImportError:
            print("OFFICE_CALC_PREVIEW_MODULE=NOT_AVAILABLE")
        print("OFFICE_ARCHIVE_NATIVE_CALC_READER=" + ("AVAILABLE" if all(shutil.which(n, path="/usr/bin:/bin") for n in preview.TOOLS) else "NOT_AVAILABLE"))
        return 0
    parser = argparse.ArgumentParser(description="Authorized offline upload inventory")
    parser.add_argument("--root", type=Path, required=True)
    parser.add_argument("--owner", required=True)
    parser.add_argument("--job", required=True)
    parser.add_argument("--pending-only", action="store_true")
    parser.add_argument("--calc-preview", action="store_true")
    args = parser.parse_args()
    os.umask(0o077)
    try:
        bulk.cli_resource_limits()
        result = process(args.root, args.owner, args.job, pending_only=args.pending_only, calc_preview=args.calc_preview)
        print("OFFICE_UPLOAD_INVENTORY " + result["state"])
        return 0 if result["state"] in ("inventory_ready", "inventory_ready_with_errors", "calc_preview_ready", "skipped_not_pending") else 3
    except (preview.ReviewError, OSError, ValueError, KeyError, TypeError, MemoryError):
        print("OFFICE_UPLOAD_INVENTORY_BLOCKED admission_failed", file=sys.stderr)
        return 2


if __name__ == "__main__":
    sys.exit(main())
