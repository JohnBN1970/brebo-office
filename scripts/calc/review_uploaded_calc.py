"""Private, read-only extension of the existing Office-test archive worker.

The job retains the exact original bytes; temporary raw review records are
never exposed to the browser or written into the canonical database.
"""
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile

import import_access_preview as preview
from import_access_structure_review import read_structure
from import_access_native_candidate import CandidateError

MAX_BYTES = 8 * 1024 ** 2
MAX_PAYLOAD = 32 * 1024 ** 2


def review_received_calc(directory, expected_sha, size):
    directory = Path(directory)
    if not 24 <= size <= MAX_BYTES or not re.fullmatch(r"[a-f0-9]{64}", expected_sha):
        raise preview.ReviewError("upload_inventory_calc_source_invalid")
    try:
        # Worker admission already verified the committed chunk digest. Read
        # only a bounded regular file; verify original bytes again in this copy.
        fd = os.open(directory / "archive.bin", os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
        with os.fdopen(fd, "rb") as stream:
            raw = stream.read(MAX_BYTES + 1)
        if len(raw) != size or preview.sha(raw) != expected_sha:
            raise preview.ReviewError("upload_inventory_calc_source_changed")
        with tempfile.TemporaryDirectory(prefix="calc-review-", dir=directory) as work:
            private = Path(work)
            source = private / "source.calc"
            preview.write_private(source, raw)
            package = private / "package"
            manifest = preview.review(source, package)
            report = read_structure(package)
            if manifest["source"]["sha256"] != expected_sha or report["source_sha256"] != expected_sha:
                raise preview.ReviewError("upload_inventory_calc_source_changed")
            payload = json.dumps(report, ensure_ascii=False).encode("utf-8")
            if len(payload) > MAX_PAYLOAD:
                raise preview.ReviewError("upload_inventory_calc_payload_limit")
            # No shell, credentials, user-provided program or executable path.
            with tempfile.TemporaryFile(dir=private) as out:
                check = subprocess.run(
                    ["/usr/bin/php", str(Path(__file__).with_name("review_native_calc_candidate.php"))],
                    input=payload, stdout=out, stderr=subprocess.DEVNULL,
                    cwd=private, env={"PATH": "/usr/bin:/bin", "LANG": "C.UTF-8"},
                    timeout=45, check=False,
                )
                if check.returncode != 0 or out.tell() > 65536:
                    raise preview.ReviewError("upload_inventory_calc_native_review_required")
                out.seek(0)
                native = json.load(out)
            if (native.get("contract") != "office-calc-access-native-preflight-v1"
                    or native.get("status") != "direct_costs_hours_reconciled_only"
                    or native.get("source_commercial_trace_attached") is not True
                    or native.get("structure_record_inventory_checked") is not True
                    or native.get("canonical_import_performed") is not False
                    or native.get("import_approved") is not False
                    or native.get("structure_semantics_verified") is not False
                    or native.get("commercial_reconciled") is not False):
                raise preview.ReviewError("upload_inventory_calc_native_review_required")
            count = native["structure_record_inventory"]["record_count"]
            lines = native["line_count"]
            if type(lines) is not int or lines < 1 or lines > count or count != len(report["records"]):
                raise preview.ReviewError("upload_inventory_calc_native_review_required")
            return {"source_sha256": expected_sha,
                    "source_manifest_sha256": report["source_manifest_sha256"],
                    "record_count": count, "line_count": lines,
                    "structure_semantics_verified": False, "commercial_reconciled": False,
                    "import_approved": False}
    except CandidateError as exc:
        # Only fixed diagnostic codes, never original values or paths.
        code = str(exc)
        if not re.fullmatch(r"[a-z0-9_]{1,60}", code):
            code = "mapping_review_required"
        raise preview.ReviewError("upload_inventory_calc_" + code) from None
    except preview.ReviewError as exc:
        code = str(exc)
        if code.startswith("upload_inventory_calc_"):
            raise
        if not re.fullmatch(r"[a-z0-9_]{1,60}", code):
            code = "source_review_required"
        raise preview.ReviewError("upload_inventory_" + code) from None
    except (OSError, ValueError, KeyError, TypeError, subprocess.SubprocessError):
        raise preview.ReviewError("upload_inventory_calc_runtime_or_review_required") from None
