"""Host-side production adapter for the existing release execution coordinator.

The actual reviewed production phase helper and immutable staging are separate
privileged installation prerequisites. Nothing here provisions either one.
The adapter verifies the staged bytes and pinned helper before any operation;
the independently installed helper must itself verify the protected provider
approval, actual runtime/backup/rollback and each phase postcondition.
"""
import hashlib
import json
import os
from pathlib import Path
import stat
import sqlite3
import subprocess
import sys
import tempfile

import companycontrol_release_policy as policy
from companycontrol_release_admission import (
    ReleaseAdmission, STATE_DIR, MAX_ENVELOPE_BYTES, canonical, strict_json,
    load_service_config,
)
from companycontrol_release_execution import ReleaseExecution, PHASES

EXECUTOR_CONFIG = Path("/etc/companycontrol/release-executor.json")
STAGING_ROOT = Path("/var/lib/companycontrol-release-staging")
HELPER = Path("/usr/local/libexec/companycontrol-release-phase")
MAX_HELPER_RESPONSE = 16384
MAX_HELPER_REQUEST = 4 * MAX_ENVELOPE_BYTES


def trusted_directory(path, owner):
    if not path.is_absolute() or path.resolve(strict=True) != path:
        raise ValueError("directory must be canonical")
    info = path.lstat()
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != owner or info.st_mode & 0o022:
        raise ValueError("untrusted directory")


def read_trusted_file(path, owner, *, limit=None, checksum=None, executable=False):
    """Hash/read a non-writable regular inode, not a symlink or device."""
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, "rb") as stream:
        before = os.fstat(stream.fileno())
        if (not stat.S_ISREG(before.st_mode) or before.st_uid != owner
                or before.st_mode & 0o022 or before.st_nlink != 1
                or executable and (not before.st_mode & 0o111 or before.st_mode & 0o6000)):
            raise ValueError("untrusted file")
        if limit is not None:
            data = stream.read(limit + 1)
            if len(data) > limit:
                raise ValueError("file too large")
        else:
            data = None
            digest = hashlib.sha256()
            for block in iter(lambda: stream.read(1024 * 1024), b""):
                digest.update(block)
            if digest.hexdigest() != checksum:
                raise ValueError("file hash mismatch")
        after = os.fstat(stream.fileno())
        if (before.st_dev, before.st_ino, before.st_size, before.st_mtime_ns, before.st_ctime_ns) != (
            after.st_dev, after.st_ino, after.st_size, after.st_mtime_ns, after.st_ctime_ns
        ):
            raise ValueError("file changed while reading")
        return data


class ProductionAdapter:
    """Only trusted host code chooses staging, pinned helper and owner policy.

    The deployed entry point always uses fixed root-owned paths. The constructor
    supports synthetic private fixtures, not remote caller-provided settings.
    """

    def __init__(self, staging, helper, helper_sha256, timeout_seconds, *, owner_uid=0):
        if (not policy.checksum(helper_sha256) or type(timeout_seconds) is not int
                or not 1 <= timeout_seconds <= 900):
            raise ValueError("invalid pinned helper configuration")
        self._staging = Path(staging)
        self._helper = Path(helper)
        self._owner = owner_uid
        self._helper_sha256 = helper_sha256
        self._timeout = timeout_seconds
        trusted_directory(self._staging, self._owner)
        self._verify_helper()

    def _verify_helper(self):
        trusted_directory(self._helper.parent, self._owner)
        read_trusted_file(self._helper, self._owner, checksum=self._helper_sha256, executable=True)

    def _verify_package(self, manifest, identity):
        # Never use a caller-controlled path, tag or arbitrary component name.
        if not policy.checksum(identity) or policy.digest(manifest) != identity:
            raise ValueError("manifest identity mismatch")
        root = self._staging / identity
        trusted_directory(self._staging, self._owner)
        trusted_directory(root, self._owner)
        trusted_directory(root / "components", self._owner)
        trusted_directory(root / "plans", self._owner)
        files = {
            "artifact.bin": manifest["artifact_sha256"],
            "acceptance.json": manifest["acceptance_sha256"],
        }
        files.update({f"components/{name}.bin": manifest["components"][name] for name in policy.COMPONENTS})
        files.update({f"plans/{name}.json": manifest["plans"][name] for name in
                      ("migrations", "configuration", "compatibility", "backup", "rollback")})
        for name, digest in files.items():
            if not policy.checksum(digest):
                raise ValueError("invalid expected content hash")
            read_trusted_file(root / name, self._owner, checksum=digest)

    def run_phase(self, phase, context):
        if phase not in PHASES or not isinstance(context, dict) or set(context) != {
            "manifest", "execution", "authorization", "admission"
        }:
            return False
        try:
            manifest, proof = context["manifest"], context["execution"]
            identity, run_id = proof["manifest_sha256"], proof["run_id"]
            if (context["authorization"]["payload"] != proof
                    or context["admission"]["manifest"] != manifest
                    or proof["environment"] != "production"
                    or proof["run_commit"] != manifest["candidate"]
                    or proof["ref"] != "refs/tags/" + manifest["tag"]
                    or not policy.match(r"[1-9][0-9]{0,19}", run_id)):
                return False
            self._verify_helper()
            self._verify_package(manifest, identity)
            request = canonical({"phase": phase, **context})
            if len(request) > MAX_HELPER_REQUEST:
                return False
            # One fixed local helper, one allowlisted phase; no shell, inherited
            # secrets or request-provided executable/command-line fragments.
            with tempfile.TemporaryFile() as output:
                result = subprocess.run(
                    [str(self._helper), "--phase", phase],
                    input=request, stdout=output, stderr=subprocess.DEVNULL,
                    env={"PATH": "/usr/bin:/bin", "LANG": "C"},
                    cwd=str(self._staging), timeout=self._timeout, check=False,
                )
                if result.returncode != 0:
                    return False
                output.seek(0)
                raw = output.read(MAX_HELPER_RESPONSE + 1)
                if len(raw) > MAX_HELPER_RESPONSE:
                    return False
            # The helper's reviewed contract attests its real verified phase
            # postconditions. A success exit code alone is not sufficient.
            return strict_json(raw) == {
                "result": "verified", "phase": phase, "manifest_sha256": identity, "run_id": run_id,
            }
        except (OSError, ValueError, TypeError, KeyError, RecursionError, subprocess.SubprocessError):
            return False


def load_executor_config():
    for parent in {*EXECUTOR_CONFIG.parents, *HELPER.parents, *STAGING_ROOT.parents}:
        trusted_directory(parent, 0)
    config = strict_json(read_trusted_file(EXECUTOR_CONFIG, 0, limit=16384))
    if (not isinstance(config, dict) or set(config) != {
        "type", "service_uid", "helper_sha256", "timeout_seconds"
    } or config["type"] != "companycontrol.release-executor-config.v1"
        or type(config["service_uid"]) is not int or config["service_uid"] <= 0
        or config["service_uid"] != os.geteuid()):
        raise ValueError("invalid executor configuration")
    return config


def main():
    # This entry point stays fail-closed unless the separate trusted host
    # configuration, fixed helper, staging, admission and signed proof exist.
    if len(sys.argv) != 1 or os.geteuid() == 0:
        result = {"result": "blocked", "reason": "service-identity-required", "release_completed": False}
    else:
        try:
            keys = load_service_config()
            config = load_executor_config()
            adapter = ProductionAdapter(STAGING_ROOT, HELPER, config["helper_sha256"],
                                        config["timeout_seconds"])
            raw = sys.stdin.buffer.read(MAX_ENVELOPE_BYTES + 1)
            if len(raw) > MAX_ENVELOPE_BYTES:
                raise ValueError("proof too large")
            result = ReleaseExecution(ReleaseAdmission(STATE_DIR, keys), adapter).execute(strict_json(raw))
        except (OSError, sqlite3.Error, ValueError, TypeError, RecursionError):
            result = {"result": "blocked", "reason": "executor-configuration-or-proof-invalid",
                      "release_completed": False}
    print(json.dumps(result, sort_keys=True))
    return 0 if result["result"] == "succeeded" else 2


if __name__ == "__main__":
    raise SystemExit(main())
