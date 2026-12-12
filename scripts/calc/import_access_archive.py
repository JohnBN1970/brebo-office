#!/usr/bin/env python3
"""Private, bounded ZIP/TAR batch review using the existing native .calc reader.

No HTTP upload, database import, provider call or extraction of arbitrary paths.
Use a private workspace for a single authorized import scope.
"""
import argparse
import bz2
import contextlib
import gzip
import fcntl
import hashlib
import json
import lzma
import os
from pathlib import Path, PurePosixPath
import re
import resource
import shutil
import signal
import stat
import sys
import tarfile
import tempfile
import zipfile
import zlib

import import_access_preview as preview
import import_project_archive_inventory as dossier
import import_project_document_evidence as document_evidence

GIB = 1024 ** 3
MAX_ARCHIVE = 10 * GIB
MAX_EXPANDED = 100 * GIB
MAX_WORKSPACE = 50 * GIB
FREE_RESERVE = 5 * GIB
MAX_ENTRIES = 20_000
MAX_TAR_METADATA_MEMBER = 1024 ** 2
MAX_TAR_METADATA_BYTES = 16 * 1024 ** 2
MAX_TAR_METADATA_CHAIN = 16
MAX_PROCESS_SECONDS = 3600
MAX_CPU_SECONDS = 2700
MAX_CALC = 5_000
MAX_INVENTORY_MANIFEST = 64 * 1024 ** 2
CHUNK = 4 * 1024 ** 2
CONTRACT = "office-calc-access-archive-review-v1"
HEX = re.compile(r"[0-9a-f]{64}\Z")


def error(code):
    raise preview.ReviewError(code)


class ArchiveStreamError(preview.ReviewError):
    """A whole-archive input failure; never downgrade to an unreadable member."""


class ArchiveBudgetExceeded(ArchiveStreamError):
    """Archive-wide resource exhaustion."""


@contextlib.contextmanager
def processing_deadline():
    """One wall clock deadline covering the entire CLI job, including all passes."""
    if signal.getitimer(signal.ITIMER_REAL) != (0.0, 0.0):
        raise ArchiveBudgetExceeded("calc_archive_processing_timer_busy")
    signals = (signal.SIGALRM, signal.SIGXCPU)
    previous = {sig: signal.getsignal(sig) for sig in signals}

    def expired(signum, frame):
        raise ArchiveBudgetExceeded("calc_archive_processing_timeout")

    try:
        for sig in signals:
            signal.signal(sig, expired)
        signal.setitimer(signal.ITIMER_REAL, MAX_PROCESS_SECONDS)
        yield
    finally:
        signal.setitimer(signal.ITIMER_REAL, 0)
        for sig, handler in previous.items():
            signal.signal(sig, handler)


def cli_resource_limits():
    resource.setrlimit(resource.RLIMIT_AS, (1024 ** 3,) * 2)
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
    soft, hard = resource.getrlimit(resource.RLIMIT_CPU)
    hard = MAX_CPU_SECONDS + 5 if hard == resource.RLIM_INFINITY else min(hard, MAX_CPU_SECONDS + 5)
    soft = min(hard, MAX_CPU_SECONDS) if soft == resource.RLIM_INFINITY else min(soft, hard, MAX_CPU_SECONDS)
    resource.setrlimit(resource.RLIMIT_CPU, (soft, hard))


class BoundedTarStream:
    """Count actual uncompressed bytes before tarfile can consume them."""
    def __init__(self, stream):
        self.stream = stream
        self.consumed = 0

    def read(self, size):
        if not isinstance(size, int) or size < 0:
            raise ArchiveBudgetExceeded("calc_archive_expansion_limit")
        # No unbounded read or allocation. tarfile's streaming reader requests
        # small blocks; our trailer drain also uses bounded chunks.
        try:
            data = self.stream.read(min(size, CHUNK, MAX_EXPANDED - self.consumed + 1))
        except (OSError, EOFError, lzma.LZMAError, zlib.error):
            # Decoder failures, including a bad compressed trailer, invalidate
            # the entire stream. Do not mask the separate resource exception.
            raise ArchiveStreamError("calc_archive_tar_decode_failed") from None
        self.consumed += len(data)
        if self.consumed > MAX_EXPANDED:
            raise ArchiveBudgetExceeded("calc_archive_expansion_limit")
        return data


@contextlib.contextmanager
def bounded_tar_input(stream):
    stream.seek(0)
    magic = stream.read(6)
    stream.seek(0)
    if magic.startswith(b"\x1f\x8b"):
        decoder = gzip.GzipFile(fileobj=stream, mode="rb")
    elif magic.startswith(b"BZh"):
        decoder = bz2.BZ2File(stream, mode="rb")
    elif magic.startswith(b"\xfd7zXZ\x00"):
        decoder = lzma.LZMAFile(stream, mode="rb")
    else:
        decoder = contextlib.nullcontext(stream)
    with decoder as source:
        yield BoundedTarStream(source)


def bounded_tar_info():
    """Bound raw TAR header counts and extension bytes before internal parsing.

    tarfile otherwise consumes PAX and GNU long-name/link headers recursively
    without yielding them to the application member iterator.
    """
    header_count = metadata_bytes = metadata_chain = 0
    metadata_types = {tarfile.XHDTYPE, tarfile.XGLTYPE, tarfile.SOLARIS_XHDTYPE,
                      tarfile.GNUTYPE_LONGNAME, tarfile.GNUTYPE_LONGLINK}

    class BoundedTarInfo(tarfile.TarInfo):
        def _proc_member(self, archive):
            # The common dispatch hook is used by fromtarfile in CPython
            # <=3.13 and _fromtarfile in 3.14; in both it runs before reading
            # any PAX/GNU extension payload or recursively parsing headers.
            nonlocal header_count, metadata_bytes, metadata_chain
            entry = self
            header_count += 1
            if header_count > MAX_ENTRIES:
                raise ArchiveBudgetExceeded("calc_archive_entry_limit")
            if entry.size < 0 or entry.size > MAX_EXPANDED:
                raise ArchiveBudgetExceeded("calc_archive_expansion_limit")
            if entry.type in metadata_types:
                metadata_chain += 1
                metadata_bytes += ((entry.size + 511) // 512) * 512
                if (entry.size > MAX_TAR_METADATA_MEMBER
                        or metadata_bytes > MAX_TAR_METADATA_BYTES
                        or metadata_chain > MAX_TAR_METADATA_CHAIN):
                    raise ArchiveBudgetExceeded("calc_archive_tar_metadata_limit")
            else:
                metadata_chain = 0
                if entry.type == tarfile.GNUTYPE_SPARSE:
                    error("calc_archive_non_regular_member")
            return super()._proc_member(archive)

        # PAX sparse extensions can invoke additional parsers before the
        # ordinary member iterator's issparse() check. Reject before reading
        # sparse maps, not after their processing.
        def _proc_gnusparse_00(self, *args, **kwargs):
            error("calc_archive_non_regular_member")

        def _proc_gnusparse_01(self, *args, **kwargs):
            error("calc_archive_non_regular_member")

        def _proc_gnusparse_10(self, *args, **kwargs):
            error("calc_archive_non_regular_member")

    return BoundedTarInfo


def private_directory(path, create=False):
    if create:
        path.mkdir(mode=0o700, exist_ok=True)
    info = path.lstat()
    if (not stat.S_ISDIR(info.st_mode) or info.st_uid != os.geteuid()
            or info.st_mode & 0o077):
        error("calc_archive_private_workspace_required")
    return path


@contextlib.contextmanager
def archive_file(path):
    if path.is_symlink() or path.resolve().is_relative_to(preview.REPO):
        error("calc_archive_private_input_required")
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, "rb") as stream:
        info = os.fstat(stream.fileno())
        if not stat.S_ISREG(info.st_mode) or not 1 <= info.st_size <= MAX_ARCHIVE:
            error("calc_archive_size_or_type")
        yield stream, info


def stream_hash(stream):
    stream.seek(0)
    digest = hashlib.sha256()
    for block in iter(lambda: stream.read(CHUNK), b""):
        digest.update(block)
    stream.seek(0)
    return digest.hexdigest()


def safe_name(name):
    # Archive names are evidence only, never destination paths.
    if (not isinstance(name, str) or not name or len(name) > 1024
            or "\\" in name or ":" in name or name.startswith("/")
            or any(ord(c) < 32 or ord(c) == 127 for c in name)
            or any(p in (".", "..") for p in name.rstrip("/").split("/"))
            or len(name.rstrip("/").split("/")) > 32
            or any(not p for p in name.rstrip("/").split("/"))):
        error("calc_archive_unsafe_member_name")
    return name.rstrip("/")


def workspace_bytes(root):
    total = 0
    for directory, dirs, files in os.walk(root, followlinks=False):
        for name in dirs:
            private_directory(Path(directory) / name)
        for name in files:
            path = Path(directory) / name
            info = path.lstat()
            if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid()
                    or info.st_mode & 0o077 or info.st_nlink != 1):
                error("calc_archive_unsafe_workspace_file")
            total += info.st_size
    return total


def require_capacity(root, used, additional):
    if used + additional > MAX_WORKSPACE:
        error("calc_archive_workspace_quota")
    if shutil.disk_usage(root).free < additional + FREE_RESERVE:
        error("calc_archive_insufficient_free_space")


def copy_member(stream, destination, expected):
    digest = hashlib.sha256()
    length = 0
    fd = os.open(destination, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(fd, "wb") as target:
        while True:
            block = stream.read(min(CHUNK, expected - length + 1))
            if not block:
                break
            length += len(block)
            if length > expected or length > preview.MAX_SOURCE:
                error("calc_archive_member_size_mismatch")
            digest.update(block)
            target.write(block)
    if length != expected:
        error("calc_archive_member_size_mismatch")
    return digest.hexdigest()


def hash_member(stream, expected, capture=None):
    digest = hashlib.sha256()
    length = 0
    while True:
        block = stream.read(min(CHUNK, expected - length + 1))
        if not block:
            break
        length += len(block)
        if length > expected:
            error("calc_archive_member_size_mismatch")
        digest.update(block)
        if capture is not None:
            capture.extend(block)
    if length != expected:
        error("calc_archive_member_size_mismatch")
    return digest.hexdigest()


def verify_cache(directory, digest):
    """Reuse only an intact, privately stored review of these exact source bytes."""
    private_directory(directory)
    manifest_path = directory / "manifest.json"
    if manifest_path.stat().st_size > 2 * 1024 ** 2:
        error("calc_archive_cached_manifest_invalid")
    manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    if (manifest.get("contract") != "office-calc-access-review-v1"
            or manifest.get("status") != "mapping_review_required"
            or manifest.get("source", {}).get("sha256") != digest
            or manifest.get("canonical_import_performed") is not False
            or manifest.get("totals_reconciled") is not False
            or not isinstance(manifest.get("tables"), list)
            or len(manifest["tables"]) > preview.MAX_TABLES):
        error("calc_archive_cached_manifest_invalid")
    records = [manifest["source"], manifest["schema"], *manifest["tables"]]
    names = set()
    for record in records:
        name = record["file"]
        if (not re.fullmatch(r"source\.calc|schema-review\.txt|table-[0-9]{4}\.raw-csv", name)
                or name in names or not HEX.fullmatch(record["sha256"])):
            error("calc_archive_cached_manifest_invalid")
        names.add(name)
        path = directory / name
        info = path.lstat()
        if (not stat.S_ISREG(info.st_mode) or info.st_mode & 0o077
                or info.st_nlink != 1 or info.st_size != record["bytes"]
                or info.st_size > preview.MAX_SOURCE):
            error("calc_archive_cached_review_changed")
        with path.open("rb") as stream:
            if stream_hash(stream) != record["sha256"]:
                error("calc_archive_cached_review_changed")
    if names != {p.name for p in directory.iterdir()} - {"manifest.json"}:
        error("calc_archive_cached_review_changed")
    return manifest


def atomic_manifest(path, data):
    payload = (json.dumps(data, ensure_ascii=False, indent=2) + "\n").encode()
    fd, temporary = tempfile.mkstemp(prefix=".manifest-", dir=path.parent)
    try:
        with os.fdopen(fd, "wb") as stream:
            stream.write(payload)
            stream.flush()
            os.fsync(stream.fileno())
        os.chmod(temporary, 0o400)
        os.replace(temporary, path)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)


def members(stream):
    """Yield only regular members; do not extract, execute or follow links."""
    if zipfile.is_zipfile(stream):
        stream.seek(0)
        with zipfile.ZipFile(stream, "r") as archive:
            if len(archive.infolist()) > MAX_ENTRIES:
                error("calc_archive_entry_limit")
            for entry in archive.infolist():
                name = safe_name(entry.filename)
                mode = entry.external_attr >> 16
                kind = stat.S_IFMT(mode)
                if kind not in (0, stat.S_IFREG, stat.S_IFDIR):
                    error("calc_archive_non_regular_member")
                if entry.is_dir():
                    if kind == stat.S_IFREG:
                        error("calc_archive_non_regular_member")
                    yield name, 0, None, False
                    continue
                if kind == stat.S_IFDIR:
                    error("calc_archive_non_regular_member")
                yield name, entry.file_size, lambda e=entry: archive.open(e, "r"), True
    else:
        # Decode explicitly so all TAR bytes (headers, metadata, data, padding
        # and trailing bytes), not only yielded file sizes, share the expansion cap.
        with bounded_tar_input(stream) as bounded:
            with tarfile.open(fileobj=bounded, mode="r|", tarinfo=bounded_tar_info()) as archive:
                for entry in archive:
                    name = safe_name(entry.name)
                    if entry.isdir():
                        if entry.size != 0:
                            error("calc_archive_non_regular_member")
                        yield name, 0, None, False
                        continue
                    if not entry.isreg() or entry.issparse():
                        error("calc_archive_non_regular_member")
                    yield name, entry.size, lambda e=entry: archive.extractfile(e), True
            # tarfile stops at the end marker; include any decompressed trailer
            # and force the decoder to finish/check its compressed stream.
            # A selective staging pass may stop early only after a full,
            # source-hash-verified inventory pass has already succeeded.
            while bounded.read(CHUNK):
                pass


def review_archive(source, workspace, reader_factory=preview.MdbReader, *, inventory_only=False, inspect_documents=False):
    if inspect_documents and not inventory_only:
        error("calc_archive_document_analysis_requires_inventory_mode")
    source, workspace = Path(source), Path(workspace)
    if workspace.is_symlink() or workspace.resolve().is_relative_to(preview.REPO):
        error("calc_archive_private_workspace_required")
    root = private_directory(workspace.resolve(strict=True))
    # One writer per authorized scope. Do not mix unrelated customer/project ACL scopes.
    lock_fd = os.open(root / ".archive.lock", os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW, 0o600)
    with os.fdopen(lock_fd, "rb") as lock:
        info = os.fstat(lock.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1 or info.st_mode & 0o077:
            error("calc_archive_invalid_lock")
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            error("calc_archive_workspace_busy")
        cache = private_directory(root / "reviews", create=True)
        batches = private_directory(root / "batches", create=True)
        staging = private_directory(root / "staging", create=True)
        scanner = document_evidence.Scanner(staging) if inspect_documents else None
        used = workspace_bytes(root)
        # Missing reader is a batch blocker, not thousands of false file errors.
        if not inventory_only:
            reader_factory()
        with archive_file(source) as (stream, initial):
            archive_hash = stream_hash(stream)
            records = []
            inventory_entries = []
            seen = set()
            count = calc_count = expanded = 0
            for name, size, opener, regular in members(stream):
                count += 1
                if count > MAX_ENTRIES:
                    error("calc_archive_entry_limit")
                if name in seen:
                    error("calc_archive_duplicate_member_path")
                seen.add(name)
                expanded += size
                if size < 0 or expanded > MAX_EXPANDED:
                    error("calc_archive_expansion_limit")
                inventory_entry = {"member": name, "bytes": size, "kind": "file" if regular else "directory",
                                   "sha256": None, "integrity_status": "not_read"}
                inventory_entries.append(inventory_entry)
                if not regular:
                    inventory_entry["integrity_status"] = "directory"
                    continue
                is_calc = PurePosixPath(name).suffix.lower() == ".calc"
                if is_calc:
                    calc_count += 1
                    if calc_count > MAX_CALC:
                        error("calc_archive_calc_count_limit")
                if inventory_only or not is_calc:
                    plan, capture = scanner.plan(name, size) if scanner else (None, None)
                    try:
                        with opener() as content:
                            inventory_entry["sha256"] = hash_member(content, size, capture)
                        inventory_entry["integrity_status"] = "hashed"
                    except ArchiveStreamError:
                        raise
                    except (preview.ReviewError, zipfile.BadZipFile, RuntimeError,
                            NotImplementedError, EOFError):
                        inventory_entry["integrity_status"] = "unreadable"
                    if scanner:
                        if inventory_entry["integrity_status"] == "hashed":
                            inventory_entry["document_evidence"] = scanner.inspect(
                                name, inventory_entry["sha256"], plan, capture)
                        else:
                            inventory_entry["document_evidence"] = {
                                "state": "archive_member_unreadable", "source_sha256": None,
                                "review_required": True, "coverage": "none", "findings": []}
                    continue
                record = {"member": name, "bytes": size}
                if not 24 <= size <= preview.MAX_SOURCE:
                    inventory_entry['integrity_status'] = 'calc_size_blocked'
                    records.append({**record, "status": "blocked", "reason": "calc_source_size_or_type"})
                    continue
                # Stage at most one source, not a fully extracted archive.
                require_capacity(root, used, size)
                with tempfile.TemporaryDirectory(prefix="member-", dir=staging) as folder:
                    temporary = Path(folder)
                    staged = temporary / "input.calc"
                    try:
                        with opener() as content:
                            digest = copy_member(content, staged, size)
                    except ArchiveStreamError:
                        raise
                    except (preview.ReviewError, zipfile.BadZipFile, RuntimeError,
                            NotImplementedError, EOFError):
                        inventory_entry['integrity_status'] = 'unreadable'
                        records.append({**record, "status": "blocked", "reason": "calc_archive_member_unreadable"})
                        continue
                    inventory_entry['sha256'] = digest
                    inventory_entry['integrity_status'] = 'hashed'
                    record["sha256"] = digest
                    destination = cache / digest
                    if destination.exists() or destination.is_symlink():
                        # Corrupt cache is an operator-level error, not a new successful import.
                        result = verify_cache(destination, digest)
                        records.append({**record, "status": "already_reviewed", "tables": len(result["tables"])})
                        continue
                    require_capacity(root, used + size, preview.MAX_PACKAGE)
                    try:
                        result = preview.review(staged, temporary / "review", reader_factory())
                    except ArchiveStreamError:
                        raise
                    except preview.ReviewError as exc:
                        records.append({**record, "status": "blocked", "reason": str(exc)})
                        continue
                    os.rename(temporary / "review", destination)
                    used += workspace_bytes(destination)
                    records.append({**record, "status": "reviewed", "tables": len(result["tables"])})
            # A change in the input invalidates the batch result. Completed source
            # reviews can still be reused by hash from a clean subsequent archive.
            final = os.fstat(stream.fileno())
            if ((initial.st_dev, initial.st_ino, initial.st_size, initial.st_mtime_ns, initial.st_ctime_ns)
                    != (final.st_dev, final.st_ino, final.st_size, final.st_mtime_ns, final.st_ctime_ns)
                    or stream_hash(stream) != archive_hash):
                error("calc_archive_source_changed")
        counts = {key: sum(record["status"] == key for record in records)
                  for key in ("reviewed", "already_reviewed", "blocked")}
        inventory = dossier.build_inventory(archive_hash, inventory_entries)
        unreadable = sum(row["integrity_status"] == "unreadable" for row in inventory["files"])
        result = {"contract": CONTRACT,
                  "status": ("inventory_review_required" if inventory_only else
                             "review_completed_with_errors" if counts["blocked"] or unreadable else
                             "mapping_review_required"),
                  "mode": "inventory_only" if inventory_only else "calc_review_and_inventory",
                  "dossier_inventory": inventory,
                  "unreadable_dossier_files": unreadable,
                  "archive": {"sha256": archive_hash, "bytes": initial.st_size},
                  "entries": count, "calc_files": calc_count, "expanded_bytes": expanded,
                  "counts": counts, "members": records,
                  "canonical_import_performed": False, "knowledge_approved": False,
                  "totals_reconciled": False}
        manifest_size = len(json.dumps(result, ensure_ascii=False, indent=2).encode()) + 1
        if inventory_only and manifest_size > MAX_INVENTORY_MANIFEST:
            error("calc_archive_inventory_manifest_limit")
        require_capacity(root, used, manifest_size * 2 + 4096)
        suffix = ".inventory.json" if inventory_only else ".json"
        atomic_manifest(batches / (archive_hash + suffix), result)
        return result


def main():
    parser = argparse.ArgumentParser(description="Review native .calc files in a private ZIP/TAR archive.")
    parser.add_argument("archive", type=Path)
    parser.add_argument("--workspace", type=Path, required=True,
                        help="Existing 0700 private directory outside the repository")
    parser.add_argument("--inventory-only", action="store_true",
                        help="Inventory all dossier files and folder hints without a native MDB reader")
    parser.add_argument("--inspect-documents", action="store_true",
                        help="Bounded local text evidence; requires --inventory-only")
    args = parser.parse_args()
    if os.geteuid() == 0:
        print("CALC_ACCESS_ARCHIVE_BLOCKED: nonroot_required", file=sys.stderr)
        return 2
    # Bound central-directory/PAX memory and disable crash dumps for untrusted archives.
    try:
        cli_resource_limits()
        with processing_deadline():
            result = review_archive(args.archive, args.workspace, inventory_only=args.inventory_only,
                                    inspect_documents=args.inspect_documents)
    except preview.ReviewError as exc:
        print("CALC_ACCESS_ARCHIVE_BLOCKED: " + str(exc), file=sys.stderr)
        return 2
    except (OSError, ValueError, KeyError, TypeError, MemoryError, EOFError,
            tarfile.TarError, zipfile.BadZipFile):
        print("CALC_ACCESS_ARCHIVE_BLOCKED: invalid_archive_or_workspace", file=sys.stderr)
        return 2
    counts = result["counts"]
    inventory = result["dossier_inventory"]
    print("OFFICE_DOSSIER_INVENTORY: "
          f"files={len(inventory['files'])} candidates={len(inventory['project_candidates'])} "
          f"unassigned={inventory['unassigned_file_count']} review=REQUIRED")
    if args.inventory_only:
        return 3 if result["unreadable_dossier_files"] else 0
    print("CALC_ACCESS_ARCHIVE_REVIEW: "
          f"files={result['calc_files']} reviewed={counts['reviewed']} "
          f"already_reviewed={counts['already_reviewed']} blocked={counts['blocked']} "
          "mapping=REQUIRED")
    return 3 if counts["blocked"] or result["unreadable_dossier_files"] else 0


if __name__ == "__main__":
    sys.exit(main())
