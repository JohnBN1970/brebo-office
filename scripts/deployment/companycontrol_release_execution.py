"""Durable execution coordinator for a previously admitted release.

The host must supply a trusted protected-environment adapter. Neither the
request nor a CLI caller can select commands. No production adapter or
credentials are configured here; CI uses a synthetic adapter with no effects.
"""
import hashlib
import json
import sqlite3
from contextlib import closing

import companycontrol_release_policy as policy
from companycontrol_release_admission import (
    ReleaseAdmission, canonical, verify_signature, MAX_ENVELOPE_BYTES,
)

PHASES = (
    "revalidate_protected_boundary",
    "recheck_manifest_and_runtime_evidence",
    "verify_restore_point",
    "apply_reviewed_migration_plan",
    "activate_exact_artifact",
    "verify_health_and_acceptance",
)


def blocked(reason, *, phase=None, completed=0, recovery=False):
    return {"result": "blocked-recovery-required" if recovery else "blocked",
            "reason": reason, "phase": phase, "completed_phases": completed,
            "release_completed": False}


class ReleaseExecution:
    """Run only a verified queued request with fresh signed execution evidence.

    The adapter is installed by trusted host code, not taken from input.
    Its run_phase implementation must perform actual independently checked
    phase operations, returning literal True only upon verified success.
    It must bind the actual protected approval, immutable artifact, migration
    plan and restoration point; this coordinator cannot attest those facts.
    """

    def __init__(self, admission, adapter):
        if not isinstance(admission, ReleaseAdmission) or not callable(getattr(adapter, "run_phase", None)):
            raise ValueError("trusted admission and execution adapter required")
        self._admission = admission
        self._adapter = adapter

    def _authorize(self, proof):
        try:
            serialized = canonical(proof)
            if len(serialized) > MAX_ENVELOPE_BYTES:
                return None
            proof = json.loads(serialized)
        except (ValueError, TypeError, RecursionError):
            return None
        signer = self._admission._signers["runtime_verifier"]
        if not verify_signature(signer, proof):
            return None
        payload = proof["payload"]
        if (not isinstance(payload, dict) or set(payload) != {
            "type", "actor", "manifest_sha256", "environment", "run_id",
            "run_commit", "ref", "approval_receipt_sha256", "observations"
        } or payload["type"] != "companycontrol.release-execution.v1"
            or payload["actor"] != signer.actor or payload["environment"] != "production"
            or not policy.checksum(payload["manifest_sha256"])
            or not policy.match(r"[1-9][0-9]{0,19}", payload["run_id"])
            or not policy.sha(payload["run_commit"])
            or not policy.checksum(payload["approval_receipt_sha256"])):
            return None
        return payload, hashlib.sha256(serialized).hexdigest(), proof

    def _update(self, identity, run_id, state, phase):
        with closing(self._admission._connect()) as db:
            db.execute("BEGIN IMMEDIATE")
            changed = db.execute("""
                UPDATE release_executions SET state=?,phase=?,updated_at=?
                WHERE manifest_sha256=? AND run_id=? AND state='running'
            """, (state, phase, int(self._admission._clock()), identity, run_id)).rowcount
            if changed != 1:
                raise RuntimeError("execution state unavailable")
            db.commit()

    def execute(self, signed_execution_proof):
        """One execution, never retries a partially completed phase or rolls back blindly."""
        auth = self._authorize(signed_execution_proof)
        if auth is None:
            return blocked("execution-proof-invalid")
        proof, proof_hash, signed_proof = auth
        identity, run_id = proof["manifest_sha256"], proof["run_id"]
        try:
            with closing(self._admission._connect()) as db:
                db.execute("BEGIN IMMEDIATE")
                row = db.execute("""
                    SELECT tag,candidate,baseline,envelope_sha256,envelope
                    FROM release_requests WHERE manifest_sha256=?
                """, (identity,)).fetchone()
                if row is None:
                    return blocked("no-admitted-request")
                if db.execute("""
                    SELECT 1 FROM release_executions WHERE manifest_sha256=? OR run_id=?
                """, (identity, run_id)).fetchone():
                    return blocked("execution-already-recorded")
                if db.execute("""
                    SELECT 1 FROM release_executions WHERE state<>'succeeded' LIMIT 1
                """).fetchone():
                    return blocked("execution-slot-unavailable")
                tag, candidate, baseline, envelope_hash, raw = row
                if hashlib.sha256(raw.encode("utf-8")).hexdigest() != envelope_hash:
                    return blocked("admission-record-integrity-invalid")
                envelope = json.loads(raw)
                authenticated = self._admission._authenticate(envelope)
                if authenticated is None:
                    return blocked("admission-signature-invalid")
                _, approvals = authenticated
                manifest = envelope["manifest"]
                if (policy.digest(manifest) != identity or manifest["tag"] != tag
                    or manifest["candidate"] != candidate or manifest["baseline"] != baseline
                    or proof["run_commit"] != candidate or proof["ref"] != "refs/tags/" + tag):
                    return blocked("release-identity-mismatch")
                now = int(self._admission._clock())
                # The fresh signed observations concern this queued request,
                # with replay and competing execution independently checked
                # against the durable ledger above.
                plan = policy.evaluate(manifest, proof["observations"], approvals, now)
                if plan.get("result") != "plan-valid":
                    return blocked(plan.get("reason", "execution-policy-blocked"))
                db.execute("""
                    INSERT INTO release_executions
                    (manifest_sha256,run_id,proof_sha256,state,phase,started_at,updated_at)
                    VALUES (?,?,?,'running','reserved',?,?)
                """, (identity, run_id, proof_hash, now, now))
                db.commit()
        except (sqlite3.Error, ValueError, TypeError, KeyError, OverflowError):
            return blocked("execution-ledger-or-policy-unavailable")

        completed = 0
        phase = "reserved"
        try:
            for phase in PHASES:
                # Persist the phase before entrusting any side effect to the
                # adapter. A process crash leaves a durable running record.
                self._update(identity, run_id, "running", phase)
                if phase in ("apply_reviewed_migration_plan", "activate_exact_artifact"):
                    # Long preflight or migration may invalidate signed observations
                    # or approvals before the next irreversible operation.
                    # The adapter must independently re-read actual state too.
                    current = policy.evaluate(manifest, proof["observations"], approvals,
                                              int(self._admission._clock()))
                    if current.get("result") != "plan-valid":
                        raise RuntimeError("runtime evidence expired before irreversible operation")
                # Give each phase a separate snapshot so a mutated dictionary
                # cannot change what the next stage sees.
                context = json.loads(canonical({"manifest": manifest, "execution": proof,
                                                "authorization": signed_proof,
                                                "admission": envelope}))
                if self._adapter.run_phase(phase, context) is not True:
                    raise RuntimeError("phase not verified")
                completed += 1
            self._update(identity, run_id, "succeeded", "completed")
        except Exception:
            # Never rerun a stage of uncertain outcome. Even a failed
            # state update leaves the durable running record as a blocker.
            try:
                self._update(identity, run_id, "blocked-recovery-required", phase)
            except Exception:
                pass
            return blocked("phase-or-ledger-failed", phase=phase, completed=completed, recovery=True)
        return {"result": "succeeded", "manifest_sha256": identity,
                "run_id": run_id, "completed_phases": completed,
                "release_completed": True}
