"""Authenticated, durable admission of one CompanyControl release request.

This is the admission half of the single production gateway, NOT a deployer.
The eventual protected production worker must independently re-verify the
envelope and fresh runtime evidence before it executes any release operation.
Public keys and state directory are trusted service configuration, never
supplied by an HTTP client. This module has no HTTP, network or deploy hook.
"""
import hashlib
import json
import os
from pathlib import Path
import sqlite3
import stat
import subprocess
import tempfile
import time
import sys
from dataclasses import dataclass
from contextlib import closing

import companycontrol_release_policy as policy

ROLES = ("requester", "independent_approver", "runtime_verifier")
MAX_ENVELOPE_BYTES = 256 * 1024
ED25519_SPKI_PREFIX = bytes.fromhex("302a300506032b6570032100")
OPENSSL = "/usr/bin/openssl"
TRUST_CONFIG = Path("/etc/companycontrol/release-admission.json")
STATE_DIR = Path("/var/lib/companycontrol-release")


def canonical(value):
    return json.dumps(value, ensure_ascii=False, sort_keys=True,
                      separators=(",", ":"), allow_nan=False).encode("utf-8")


def strict_json(raw):
    def unique_pairs(pairs):
        output = {}
        for key, value in pairs:
            if key in output:
                raise ValueError("duplicate JSON field")
            output[key] = value
        return output
    return json.loads(raw, object_pairs_hook=unique_pairs)


@dataclass(frozen=True)
class TrustedSigner:
    actor: str
    public_key_der: bytes

    def __post_init__(self):
        if not policy.actor(self.actor):
            raise ValueError("invalid trusted actor")
        key = self.public_key_der
        if (type(key) is not bytes or len(key) != len(ED25519_SPKI_PREFIX) + 32
                or not key.startswith(ED25519_SPKI_PREFIX)):
            raise ValueError("trusted key must be canonical Ed25519 SPKI DER")


def parse_service_config(raw, uid):
    """Parse only root-provisioned configuration, not request-provided trust."""
    data = strict_json(raw)
    if (not isinstance(data, dict) or set(data) != {"type", "service_uid", "signers"}
            or data["type"] != "companycontrol.release-admission-config.v1"
            or type(data["service_uid"]) is not int or data["service_uid"] <= 0
            or type(uid) is not int or uid != data["service_uid"]
            or not isinstance(data["signers"], dict) or set(data["signers"]) != set(ROLES)):
        raise ValueError("invalid service configuration")
    output = {}
    for role, value in data["signers"].items():
        if (not isinstance(value, dict) or set(value) != {"actor", "public_key_der_hex"}
                or not policy.match(r"[a-f0-9]{88}", value["public_key_der_hex"])):
            raise ValueError("invalid configured signer")
        output[role] = TrustedSigner(value["actor"], bytes.fromhex(value["public_key_der_hex"]))
    return output


def load_service_config():
    # Fixed paths, no caller-selected keys or storage. The separate deployment
    # identity must not be able to modify its trust roots or their ancestors.
    for directory in {*TRUST_CONFIG.parents, *STATE_DIR.parents}:
        info = directory.lstat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022:
            raise ValueError("insecure configuration directory")
    fd = os.open(TRUST_CONFIG, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, "rb") as stream:
        info = os.fstat(stream.fileno())
        if (not stat.S_ISREG(info.st_mode) or info.st_uid != 0
                or info.st_mode & 0o022 or info.st_nlink != 1):
            raise ValueError("insecure trust configuration")
        raw = stream.read(16385)
        if len(raw) > 16384:
            raise ValueError("trust configuration too large")
    return parse_service_config(raw, os.geteuid())


def verify_signature(signer, signed):
    """Verify a detached Ed25519 signature on canonical JSON, no shell."""
    if not isinstance(signed, dict) or set(signed) != {"payload", "signature"}:
        return False
    signature = signed["signature"]
    if not policy.match(r"[a-f0-9]{128}", signature):
        return False
    try:
        payload = canonical(signed["payload"])
        if len(payload) > MAX_ENVELOPE_BYTES:
            return False
        with tempfile.TemporaryDirectory(prefix="cc-release-verify-") as directory:
            root = Path(directory)
            (root / "key.der").write_bytes(signer.public_key_der)
            (root / "signature").write_bytes(bytes.fromhex(signature))
            (root / "payload").write_bytes(payload)
            result = subprocess.run(
                [OPENSSL, "pkeyutl", "-verify", "-pubin", "-keyform", "DER",
                 "-inkey", str(root / "key.der"), "-rawin", "-in",
                 str(root / "payload"), "-sigfile", str(root / "signature")],
                stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                stderr=subprocess.DEVNULL, timeout=5, check=False,
                env={"PATH": "/usr/bin:/bin", "LANG": "C"},
            )
            return result.returncode == 0
    except (OSError, ValueError, TypeError, RecursionError, subprocess.SubprocessError):
        return False


def denied(reason):
    return {"result": "blocked", "reason": reason, "request_enqueued": False,
            "publication_allowed": False, "actions_executed": 0}


class ReleaseAdmission:
    """Only trusted host code may construct this object.

    No argument to submit() controls trust, storage paths, clocks, commands
    or effective roles. The configured service account owns the state directory.
    Request records are never deleted or retried automatically by this component.
    """

    def __init__(self, state_dir, signers, *, clock=time.time):
        if not isinstance(signers, dict) or set(signers) != set(ROLES):
            raise ValueError("three configured signer roles are required")
        if any(not isinstance(signers[r], TrustedSigner) for r in ROLES):
            raise ValueError("invalid configured signer")
        if len({signers[r].actor.casefold() for r in ROLES}) != len(ROLES):
            raise ValueError("signer identities must be independent")
        if len({signers[r].public_key_der for r in ROLES}) != len(ROLES):
            raise ValueError("signer keys must be independent")
        self._signers = dict(signers)
        self._clock = clock
        root = Path(state_dir)
        if not root.is_absolute() or root.resolve(strict=True) != root:
            raise ValueError("state directory must be canonical and absolute")
        info = root.stat()
        if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.geteuid() or stat.S_IMODE(info.st_mode) != 0o700:
            raise ValueError("state directory must be service-owned mode 0700")
        self._ledger = root / "release-admission.sqlite3"
        try:
            fd = os.open(self._ledger, os.O_CREAT | os.O_EXCL | os.O_WRONLY | os.O_NOFOLLOW, 0o600)
        except FileExistsError:
            pass
        else:
            os.close(fd)
        info = self._ledger.lstat()
        if (not stat.S_ISREG(info.st_mode) or info.st_uid != os.geteuid()
                or stat.S_IMODE(info.st_mode) != 0o600 or info.st_nlink != 1):
            raise ValueError("ledger must be private service-owned regular file")
        with closing(self._connect()) as db:
            db.execute("""
                CREATE TABLE IF NOT EXISTS release_requests (
                    manifest_sha256 TEXT PRIMARY KEY,
                    tag TEXT NOT NULL UNIQUE,
                    candidate TEXT NOT NULL UNIQUE,
                    baseline TEXT NOT NULL,
                    envelope_sha256 TEXT NOT NULL,
                    requester TEXT NOT NULL,
                    independent_approver TEXT NOT NULL,
                    runtime_verifier TEXT NOT NULL,
                    received_at INTEGER NOT NULL,
                    state TEXT NOT NULL CHECK(state = 'queued'),
                    envelope TEXT NOT NULL
                )
            """)
            db.execute("""
                CREATE TABLE IF NOT EXISTS release_executions (
                    manifest_sha256 TEXT PRIMARY KEY REFERENCES release_requests(manifest_sha256),
                    run_id TEXT NOT NULL UNIQUE,
                    proof_sha256 TEXT NOT NULL,
                    state TEXT NOT NULL CHECK(state IN ('running','succeeded','blocked-recovery-required')),
                    phase TEXT NOT NULL,
                    started_at INTEGER NOT NULL,
                    updated_at INTEGER NOT NULL
                )
            """)

    def _connect(self):
        # A separate connection for each transaction enables process/thread
        # serialization via SQLite; no in-memory-only lock or timeout takeover.
        db = sqlite3.connect(str(self._ledger), timeout=5, isolation_level=None)
        db.execute("PRAGMA foreign_keys=ON")
        return db

    def _authenticate(self, envelope):
        if not isinstance(envelope, dict) or set(envelope) != {"manifest", *ROLES}:
            return None
        for role in ROLES:
            if not verify_signature(self._signers[role], envelope[role]):
                return None
        proof = envelope["runtime_verifier"]["payload"]
        if (not isinstance(proof, dict) or set(proof) != {"type", "actor", "observations"}
                or proof["type"] != "companycontrol.release-runtime.v1"
                or proof["actor"] != self._signers["runtime_verifier"].actor):
            return None
        approvals = []
        for role, confirmation in (("requester", "RELEASE-PRODUCTION"),
                                   ("independent_approver", "INDEPENDENT-APPROVAL")):
            payload = envelope[role]["payload"]
            if (not isinstance(payload, dict) or set(payload) != {
                "type", "actor", "role", "manifest_sha256", "approved_at", "confirmation"
            } or payload["type"] != "companycontrol.release-approval.v1"
                or payload["actor"] != self._signers[role].actor or payload["role"] != role
                or payload["confirmation"] != confirmation):
                return None
            approvals.append({k: payload[k] for k in ("role", "actor", "manifest_sha256", "approved_at")})
        return proof["observations"], approvals

    def submit(self, envelope):
        """Admit one signed immutable request; never authorize publication."""
        try:
            encoded = canonical(envelope)
            if len(encoded) > MAX_ENVELOPE_BYTES:
                return denied("envelope-too-large")
            # Work on an immutable snapshot, not mutable caller-owned dictionaries.
            envelope = json.loads(encoded)
        except (ValueError, TypeError, RecursionError):
            return denied("envelope-invalid")
        authenticated = self._authenticate(envelope)
        if authenticated is None:
            return denied("signature-or-role-invalid")
        observations, approvals = authenticated
        manifest = envelope["manifest"]
        try:
            with closing(self._connect()) as db:
                db.execute("BEGIN IMMEDIATE")
                now = int(self._clock())
                plan = policy.evaluate(manifest, observations, approvals, now)
                if plan.get("result") != "plan-valid":
                    db.rollback()
                    return denied(plan.get("reason", "policy-denied"))
                identity = plan["manifest_sha256"]
                if db.execute(
                    "SELECT 1 FROM release_requests WHERE manifest_sha256=? OR tag=? OR candidate=?",
                    (identity, manifest["tag"], manifest["candidate"]),
                ).fetchone():
                    db.rollback()
                    return denied("duplicate-release-request")
                if db.execute("""
                    SELECT 1 FROM release_requests r
                    LEFT JOIN release_executions e ON r.manifest_sha256=e.manifest_sha256
                    WHERE e.state IS NULL OR e.state<>'succeeded' LIMIT 1
                """).fetchone():
                    db.rollback()
                    return denied("release-slot-unavailable")
                db.execute("""
                    INSERT INTO release_requests
                    (manifest_sha256, tag, candidate, baseline, envelope_sha256,
                     requester, independent_approver, runtime_verifier, received_at, state, envelope)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'queued', ?)
                """, (identity, manifest["tag"], manifest["candidate"], manifest["baseline"],
                      hashlib.sha256(encoded).hexdigest(),
                      self._signers["requester"].actor, self._signers["independent_approver"].actor,
                      self._signers["runtime_verifier"].actor, now, encoded.decode("utf-8")))
                db.commit()
        except (sqlite3.Error, ValueError, TypeError, OverflowError):
            return denied("ledger-or-policy-unavailable")
        return {"result": "queued", "manifest_sha256": identity,
                "request_enqueued": True, "publication_allowed": False, "actions_executed": 0}


def main():
    """Non-root, host-local admission entry point; accepts one envelope on stdin."""
    if len(sys.argv) != 1 or os.geteuid() == 0:
        result = denied("service-identity-required")
    else:
        try:
            signers = load_service_config()
            raw = sys.stdin.buffer.read(MAX_ENVELOPE_BYTES + 1)
            if len(raw) > MAX_ENVELOPE_BYTES:
                result = denied("envelope-too-large")
            else:
                result = ReleaseAdmission(STATE_DIR, signers).submit(strict_json(raw))
        except (OSError, sqlite3.Error, ValueError, TypeError, RecursionError):
            result = denied("service-configuration-or-envelope-invalid")
    print(json.dumps(result, sort_keys=True))
    return 0 if result["result"] == "queued" else 2


if __name__ == "__main__":
    raise SystemExit(main())
