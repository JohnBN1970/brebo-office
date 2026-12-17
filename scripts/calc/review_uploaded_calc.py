"""Private, read-only extension of the existing Office-test archive worker.

The job retains the exact original bytes and immutable private review package.
Only bounded summary values reach the browser; no canonical database writes.
"""
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import stat

import import_access_archive as archive

import import_access_preview as preview
from import_access_structure_review import read_structure
from import_access_native_candidate import CandidateError

MAX_BYTES = 8 * 1024 ** 2
MAX_PAYLOAD = 8_000_000
MAX_RETAINED_PACKAGE = 128 * 1024 ** 2


def retain_review(directory, private, package, payload, expected_sha):
    """Atomically publish a private package; retry never replaces old evidence."""
    def regular(path, limit):
        fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
        with os.fdopen(fd, "rb") as stream:
            info = os.fstat(stream.fileno())
            if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid()
                    or info.st_mode & 0o077 or info.st_nlink != 1 or info.st_size > limit):
                raise preview.ReviewError("upload_inventory_calc_review_private_file")
            return stream.read(limit + 1)

    size = 0
    for entry in package.iterdir():
        info = entry.lstat()
        if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid()
                or info.st_mode & 0o077 or info.st_nlink != 1):
            raise preview.ReviewError("upload_inventory_calc_review_private_file")
        size += info.st_size
    if size > MAX_RETAINED_PACKAGE:
        raise preview.ReviewError("upload_inventory_calc_review_storage_limit")
    saved = directory / "calc-review"
    if saved.exists() or saved.is_symlink():
        archive.private_directory(saved)
        archive.private_directory(saved / "package")
        # Verify the original raw package and independently derive the exact
        # retained evidence again; changed tools/mapping require a new review.
        prior = regular(saved / "evidence.json", MAX_PAYLOAD)
        before = read_structure(saved / "package")
        if (prior != payload or json.loads(prior) != before
                or before["source_sha256"] != expected_sha):
            raise preview.ReviewError("upload_inventory_calc_retained_review_changed")
    else:
        candidate = private / "retained"
        candidate.mkdir(mode=0o700)
        preview.write_private(candidate / "evidence.json", payload)
        package.rename(candidate / "package")
        # Worker holds the existing per-root inventory lock and verified job.
        # Publish only a complete directory; never replace an existing review.
        candidate.rename(saved)
    return preview.sha(payload)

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
            budget = native.get("work_budget_projection")
            if (not isinstance(budget, dict) or budget.get("execution_row_count") != lines
                    or type(budget.get("financial_line_count")) is not int
                    or not 1 <= budget["financial_line_count"] <= 5 * lines
                    or budget.get("decimal_component_totals_exact") is not True
                    or budget.get("labor_hours_exact") is not True
                    or budget.get("budget_persisted") is not False
                    or budget.get("project_created") is not False):
                raise preview.ReviewError("upload_inventory_calc_budget_projection_required")
            review_sha = retain_review(directory, private, package, payload, expected_sha)
            commercial = report["native_candidate"]["source_commercial_evidence"]
            return {"source_sha256": expected_sha,
                    "review_sha256": review_sha,
                    "source_retained": True,
                    "direct_total": report["native_candidate"]["source_totals"]["direct_total"],
                    "labor_hours": report["native_candidate"]["source_totals"]["labor_hours"],
                    "sale_ex_vat": commercial["sale_ex_vat_display"],
                    "vat_amount": commercial["vat_display"],
                    "sale_incl_vat": commercial["sale_incl_vat_display"],
                    "source_manifest_sha256": report["source_manifest_sha256"],
                    "record_count": count, "line_count": lines,
                    "work_budget_line_count": budget["financial_line_count"], "budget_persisted": False,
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
