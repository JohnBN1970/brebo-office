#!/usr/bin/env python3
"""Read-only, private native .calc source review; no Office import or SQL execution."""
import argparse
import csv
import hashlib
import io
import json
import os
from pathlib import Path
import re
import resource
import shutil
import stat
import subprocess
import sys
import tempfile
import time

MAX_SOURCE = 64 * 1024 * 1024
MAX_OUTPUT = 32 * 1024 * 1024
MAX_PACKAGE = 256 * 1024 * 1024
MAX_TABLES = 200
MAX_ROWS = 200_000
TOOLS = ("mdb-tables", "mdb-schema", "mdb-count", "mdb-export")
REPO = Path(__file__).resolve().parents[2]


class ReviewError(Exception):
    pass


def sha(data):
    return hashlib.sha256(data).hexdigest()


def read_source(path):
    if path.suffix.lower() != ".calc" or path.is_symlink():
        raise ReviewError("calc_regular_source_required")
    # Open only ordinary files, not a blocking device/FIFO or a symlink.
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, "rb") as file:
        info = os.fstat(file.fileno())
        if not stat.S_ISREG(info.st_mode) or not 24 <= info.st_size <= MAX_SOURCE:
            raise ReviewError("calc_source_size_or_type")
        data = file.read(MAX_SOURCE + 1)
    if len(data) != info.st_size or data[:4] != b"\x00\x01\x00\x00" or data[4:19] != b"Standard Jet DB":
        raise ReviewError("calc_jet_signature_required")
    return data


def write_private(path, data):
    fd = os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
    with os.fdopen(fd, "wb") as file:
        file.write(data)
    path.chmod(0o400)


def decode(raw):
    try:
        return raw.decode("utf-8", errors="strict")
    except UnicodeError:
        raise ReviewError("calc_reader_invalid_utf8") from None


class MdbReader:
    def __init__(self):
        self.tools = {name: shutil.which(name, path="/usr/bin:/bin") for name in TOOLS}
        if not all(self.tools.values()):
            raise ReviewError("calc_reader_missing_mdbtools")
        self.deadline = time.monotonic() + 120

    def run(self, tool, args, directory):
        if tool not in TOOLS:
            raise ReviewError("calc_reader_command_not_allowed")
        remaining = self.deadline - time.monotonic()
        if remaining <= 0:
            raise ReviewError("calc_reader_timeout")
        # No shell and no inherited credentials or MDBOPTS.
        env = {"PATH": "/usr/bin:/bin", "LC_ALL": "C.UTF-8", "TZ": "UTC",
               "HOME": str(directory), "MDBICONV": "UTF-8"}

        def limits():
            resource.setrlimit(resource.RLIMIT_FSIZE, (MAX_OUTPUT,) * 2)
            resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
            resource.setrlimit(resource.RLIMIT_CPU, (15, 15))
            resource.setrlimit(resource.RLIMIT_AS, (512 * 1024 * 1024,) * 2)

        with tempfile.TemporaryFile(dir=directory) as out, tempfile.TemporaryFile(dir=directory) as err:
            try:
                result = subprocess.run([self.tools[tool], *args], cwd=directory, env=env,
                                        stdin=subprocess.DEVNULL, stdout=out, stderr=err,
                                        timeout=min(20, remaining), preexec_fn=limits, check=False)
            except (OSError, subprocess.SubprocessError):
                raise ReviewError("calc_reader_execution_failed") from None
            if result.returncode != 0 or err.tell() != 0:
                raise ReviewError("calc_reader_warning_or_failure")
            if out.tell() > MAX_OUTPUT:
                raise ReviewError("calc_reader_output_limit")
            out.seek(0)
            return out.read(MAX_OUTPUT + 1)


def names(raw, allow_empty=False):
    # MDB Tools -1 emits newline-separated names.
    values = decode(raw).split("\n")
    if values and values[-1] == "":
        values.pop()
    if (not allow_empty and not values) or len(values) > MAX_TABLES:
        raise ReviewError("calc_table_inventory_invalid")
    if len({v.casefold() for v in values}) != len(values):
        raise ReviewError("calc_duplicate_table")
    for value in values:
        if (not value or value != value.strip() or value.startswith("-")
                or len(value) > 255 or any(ord(c) < 32 or ord(c) == 127 for c in value)):
            raise ReviewError("calc_table_name_requires_review")
    return values


def count_rows(raw, expected):
    if not re.fullmatch(r"[0-9]{1,6}\s*", expected):
        raise ReviewError("calc_row_count_invalid")
    n = int(expected.strip())
    if n > MAX_ROWS:
        raise ReviewError("calc_row_limit")
    try:
        parser = csv.reader(io.StringIO(decode(raw), newline=""), strict=True)
        header = next(parser, None)
        if (not header or len(header) > 512 or any(not h for h in header)
                or len({h.casefold() for h in header}) != len(header)):
            raise ReviewError("calc_csv_header_invalid")
        actual = 0
        for row in parser:
            actual += 1
            if len(row) != len(header) or actual > MAX_ROWS:
                raise ReviewError("calc_csv_shape_invalid")
    except csv.Error:
        raise ReviewError("calc_csv_invalid") from None
    if actual != n:
        raise ReviewError("calc_row_count_mismatch")
    return header, n


def review(source, output, reader=None):
    source, output = Path(source), Path(output)
    if source.is_symlink() or output.is_symlink():
        raise ReviewError("calc_symlink_not_allowed")
    source = source.resolve(strict=True)
    parent = output.parent.resolve(strict=True)
    output = parent / output.name
    if source.is_relative_to(REPO) or output.is_relative_to(REPO):
        raise ReviewError("calc_private_workspace_required")
    if output.exists():
        raise ReviewError("calc_output_exists")
    if parent.stat().st_mode & 0o077:
        raise ReviewError("calc_private_directory_permissions")
    original = read_source(source)
    source_hash = sha(original)
    reader = reader if reader is not None else MdbReader()
    output.mkdir(mode=0o700)
    try:
        copy = output / "source.calc"
        write_private(copy, original)
        total_bytes = len(original)

        def run(tool, *args):
            data = reader.run(tool, list(args), output)
            if not isinstance(data, bytes) or len(data) > MAX_OUTPUT:
                raise ReviewError("calc_reader_output_limit")
            return data

        def store(name, data):
            nonlocal total_bytes
            total_bytes += len(data)
            if total_bytes > MAX_PACKAGE:
                raise ReviewError("calc_package_limit")
            write_private(output / name, data)
            return {"file": name, "bytes": len(data), "sha256": sha(data)}

        version = decode(run("mdb-tables", "--version")).strip()
        if not version or len(version) > 200:
            raise ReviewError("calc_reader_version_missing")
        inventory = names(run("mdb-tables", "-1", str(copy)))
        linked = names(run("mdb-tables", "-1", "-t", "linkedtable", str(copy)), True)
        queries = names(run("mdb-tables", "-1", "-t", "query", str(copy)), True)
        if any(t.casefold() in {v.casefold() for v in linked} for t in inventory):
            raise ReviewError("calc_linked_table_not_read")
        schema = run("mdb-schema", str(copy), "access")
        if not decode(schema).strip():
            raise ReviewError("calc_schema_empty")
        schema_record = store("schema-review.txt", schema)
        tables = []
        for index, name in enumerate(inventory, 1):
            expected = decode(run("mdb-count", str(copy), name))
            raw = run("mdb-export", "--bin", "hex", "--null", "__OFFICE_NULL_REVIEW__",
                      "--date-format", "%Y-%m-%d", "--datetime-format", "%Y-%m-%dT%H:%M:%S",
                      str(copy), name)
            columns, rows = count_rows(raw, expected)
            tables.append({"table": name, "columns": columns, "rows": rows,
                           **store(f"table-{index:04d}.raw-csv", raw)})
        if sha(read_source(copy)) != source_hash or sha(read_source(source)) != source_hash:
            raise ReviewError("calc_source_changed")
        manifest = {"contract": "office-calc-access-review-v1", "status": "mapping_review_required",
                    "source": {"file": "source.calc", "sha256": source_hash, "bytes": len(original)},
                    "reader_version": version, "schema": schema_record, "tables": tables,
                    "linked_tables_not_read": linked, "queries_not_executed": queries,
                    "null_marker": "__OFFICE_NULL_REVIEW__",
                    "warnings": ["Raw reader output, not a lossless typed import.",
                                 "Do not open raw CSV in spreadsheet software; treat all fields as untrusted text.",
                                 "Null marker collisions, field types, dates, precision, formulas, relationships and totals require mapping review.",
                                 "Linked tables, saved queries and macros were not executed."],
                    "canonical_import_performed": False, "totals_reconciled": False}
        store("manifest.json", (json.dumps(manifest, ensure_ascii=False, indent=2) + "\n").encode())
        return manifest
    except BaseException:
        shutil.rmtree(output)
        raise


def main():
    parser = argparse.ArgumentParser(description="Review native .calc without importing into Office.")
    parser.add_argument("source", type=Path)
    parser.add_argument("--output", type=Path, required=True, help="New directory in a private non-repository directory (0700)")
    args = parser.parse_args()
    if os.geteuid() == 0:
        print("CALC_ACCESS_REVIEW_BLOCKED: nonroot_required", file=sys.stderr)
        return 2
    try:
        result = review(args.source, args.output)
        print(f"CALC_ACCESS_SOURCE_REVIEW=PASS tables={len(result['tables'])} mapping=REQUIRED")
        return 0
    except ReviewError as error:
        print(f"CALC_ACCESS_REVIEW_BLOCKED: {error}", file=sys.stderr)
    except (OSError, ValueError):
        print("CALC_ACCESS_REVIEW_BLOCKED: input_or_output_error", file=sys.stderr)
    return 2


if __name__ == "__main__":
    sys.exit(main())
