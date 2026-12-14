"""Bounded private preparation of exact original project files, never canonical import."""
import hashlib
from pathlib import Path, PurePosixPath
import os
import re
import tempfile

import import_access_archive as bulk

MAX_DOCUMENTS = 128
MAX_BYTES = 128 * 1024 ** 2
MAX_FILE = 25 * 1024 ** 2
EXTENSIONS = {".pdf", ".jpg", ".jpeg", ".png", ".txt", ".docx", ".xlsx", ".pptx", ".eml"}
HEX = re.compile(r"[a-f0-9]{64}\Z")


def prepare(directory, archive_hash, rows, referenced):
    stage = bulk.private_directory(directory / "document-stage", create=True)
    # Existing immutable staging is reusable only after full integrity checks.
    cached = {}
    for path in stage.iterdir():
        if not HEX.fullmatch(path.name):
            bulk.error("calc_archive_document_stage_invalid")
        info = path.lstat()
        if path.is_symlink() or not path.is_file() or info.st_uid != os.geteuid() or info.st_mode & 0o077 or info.st_nlink != 1 or info.st_size > MAX_FILE:
            bulk.error("calc_archive_document_stage_invalid")
        with path.open("rb") as stream:
            if bulk.stream_hash(stream) != path.name:
                bulk.error("calc_archive_document_stage_changed")
        cached[path.name] = info.st_size
    used = sum(cached.values())
    if used > MAX_BYTES or len(cached) > MAX_DOCUMENTS:
        bulk.error("calc_archive_document_stage_limit")
    selected = {}
    planned = dict(cached)
    for row in rows:
        digest, size = row.get("sha256"), row["bytes"]
        name = row["member"]
        if (row["candidate_id"] not in referenced or row["integrity_status"] != "hashed"
                or not isinstance(digest, str) or not HEX.fullmatch(digest)
                or PurePosixPath(name).suffix.lower() not in EXTENSIONS
                or len(PurePosixPath(name).name.encode("utf-8")) > 255
                or not 1 <= size <= MAX_FILE):
            continue
        if len(selected) >= MAX_DOCUMENTS:
            break
        if digest in planned and planned[digest] != size:
            bulk.error("calc_archive_document_stage_changed")
        extra = 0 if digest in planned else size
        if sum(planned.values()) + extra > MAX_BYTES or (digest not in planned and len(planned) >= MAX_DOCUMENTS):
            continue
        planned[digest] = size
        selected[name] = {
            "id": hashlib.sha256((archive_hash + "\0" + name).encode("utf-8")).hexdigest(),
            "candidate_id": row["candidate_id"], "source_member": name,
            "filename": PurePosixPath(name).name, "sha256": digest, "bytes": size,
            "suggested_role": row["suggested_role"],
        }

    pending = {name: doc for name, doc in selected.items() if doc["sha256"] not in cached}
    if pending:
        # Never use an archive member path as a destination. Read one selected
        # member at a time; hash and size must match the verified inventory.
        with bulk.archive_file(directory / "archive.bin") as (stream, _):
            for name, size, opener, regular in bulk.members(stream):
                if name not in pending:
                    continue
                doc = pending.pop(name)
                digest = doc["sha256"]
                if not regular or size != doc["bytes"]:
                    bulk.error("calc_archive_document_stage_changed")
                if digest not in cached:
                    with tempfile.TemporaryDirectory(prefix="document-copy-", dir=directory / "inventory-work" / "staging") as temp:
                        path = Path(temp) / "original"
                        with opener() as content:
                            if bulk.copy_member(content, path, size) != digest:
                                bulk.error("calc_archive_document_stage_changed")
                        os.chmod(path, 0o400)
                        os.rename(path, stage / digest)
                    cached[digest] = size
                if not pending:
                    break
        if pending:
            bulk.error("calc_archive_document_stage_changed")
    return list(selected.values())
