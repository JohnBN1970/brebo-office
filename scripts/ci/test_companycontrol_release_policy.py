#!/usr/bin/env python3
"""Exercise only synthetic release metadata; never connect to any environment."""
import copy
import hashlib
import importlib.util
import os
from pathlib import Path
import sqlite3
import subprocess
import sys
import tempfile
from concurrent.futures import ThreadPoolExecutor
import unittest

spec = importlib.util.spec_from_file_location(
    "policy", Path(__file__).resolve().parents[1] / "deployment/companycontrol_release_policy.py")
policy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(policy)
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "deployment"))
from companycontrol_release_admission import (ReleaseAdmission, TrustedSigner,
                                              canonical, parse_service_config, strict_json, ROLES)
from companycontrol_release_execution import ReleaseExecution, PHASES
from companycontrol_release_adapter import ProductionAdapter


class ReleasePolicyTest(unittest.TestCase):
    def setUp(self):
        self.now = 1800000000
        self.manifest = {
            "type": "companycontrol.release-candidate.v1",
            "tag": "release-fixture-1",
            "candidate": "a" * 40,
            "baseline": "b" * 40,
            "scope": "office-only",
            "components": {name: "c" * 64 for name in policy.COMPONENTS},
            "artifact_sha256": "d" * 64,
            "acceptance_sha256": "e" * 64,
            "batches": [{"reference": "fixture-1", "commit": "f" * 40}],
            "plans": {name: "1" * 64 for name in
                      ("migrations", "configuration", "compatibility", "backup", "rollback")},
        }
        self.observed = {
            "active_sandbox": self.manifest["candidate"],
            "active_production": self.manifest["baseline"],
            "resolved_tag_commit": self.manifest["candidate"],
            "artifact_sha256": self.manifest["artifact_sha256"],
            "acceptance_sha256": self.manifest["acceptance_sha256"],
            "components": copy.deepcopy(self.manifest["components"]),
            "manifest_sha256": policy.digest(self.manifest),
            "gates": dict.fromkeys(policy.GATES, True),
            "observed_at": self.now - 1,
            "release_already_requested": False,
            "another_release_in_progress": False,
        }
        self.approvals = [
            {"role": role, "actor": user, "manifest_sha256": self.observed["manifest_sha256"],
             "approved_at": self.now - 60}
            for role, user in (("requester", "fixture-one"), ("independent_approver", "fixture-two"))
        ]

    def evaluate(self, manifest=None, observed=None, approvals=None):
        result = policy.evaluate(self.manifest if manifest is None else manifest,
                                 self.observed if observed is None else observed,
                                 self.approvals if approvals is None else approvals, self.now)
        self.assertIs(result["publication_allowed"], False)
        self.assertEqual(result["actions_executed"], 0)
        return result

    def deny(self, reason, **kwargs):
        self.assertEqual(self.evaluate(**kwargs)["reason"], reason)

    def test_complete_plan_is_still_nonexecuting(self):
        result = self.evaluate()
        self.assertEqual(result["result"], "plan-valid")
        self.assertEqual(result["mode"], "dry-run")
        self.assertEqual(result["candidate"], self.manifest["candidate"])
        self.assertEqual(result["on_failure"], "stop_and_follow_reviewed_rollback_plan")
        self.assertIn("verify_restore_point", result["steps"])
        self.assertNotIn("copy_database", result["steps"])
        self.assertEqual(policy.digest(self.manifest), policy.digest(dict(reversed(list(self.manifest.items())))))

    def test_any_unverified_gate_blocks(self):
        for gate in policy.GATES:
            for value in (False, None, "true", 1):
                with self.subTest(gate=gate, value=value):
                    obs = copy.deepcopy(self.observed)
                    obs["gates"][gate] = value
                    self.deny("required-evidence-missing", observed=obs)

    def test_runtime_changes_and_replay(self):
        for field, value, reason in (
            ("active_sandbox", "9" * 40, "candidate-not-active-and-tagged"),
            ("resolved_tag_commit", "9" * 40, "candidate-not-active-and-tagged"),
            ("active_production", "9" * 40, "production-baseline-changed"),
            ("artifact_sha256", "9" * 64, "package-or-evidence-changed"),
            ("acceptance_sha256", "9" * 64, "package-or-evidence-changed"),
            ("manifest_sha256", "9" * 64, "package-or-evidence-changed"),
            ("observed_at", self.now - 301, "runtime-evidence-stale"),
            ("observed_at", self.now + 1, "runtime-evidence-stale"),
            ("release_already_requested", True, "duplicate-or-unverified-request"),
            ("release_already_requested", None, "duplicate-or-unverified-request"),
            ("another_release_in_progress", True, "release-slot-unavailable"),
        ):
            with self.subTest(field=field):
                self.deny(reason, observed=self.observed | {field: value})
        obs = copy.deepcopy(self.observed)
        obs["components"]["office"] = "9" * 64
        self.deny("package-or-evidence-changed", observed=obs)

    def test_two_distinct_bound_approvals(self):
        self.deny("two-approvals-required", approvals=self.approvals[:1])
        approvals = copy.deepcopy(self.approvals)
        approvals[1]["actor"] = "FIXTURE-ONE"
        self.deny("independent-approval-required", approvals=approvals)
        approvals = copy.deepcopy(self.approvals)
        approvals[1]["manifest_sha256"] = "2" * 64
        self.deny("approval-invalid-or-stale", approvals=approvals)
        approvals = copy.deepcopy(self.approvals)
        approvals[1]["approved_at"] = self.now - 3601
        self.deny("approval-invalid-or-stale", approvals=approvals)
        approvals = copy.deepcopy(self.approvals)
        approvals[1]["role"] = "requester"
        self.deny("approval-invalid-or-stale", approvals=approvals)

    def test_incomplete_or_expanded_manifest(self):
        self.deny("release-tag-invalid", manifest=self.manifest | {"tag": "develop"})
        self.deny("scope-not-supported", manifest=self.manifest | {"scope": "office-and-website"})
        self.deny("manifest-invalid", manifest=self.manifest | {"execute": "shell"})
        self.deny("component-inventory-incomplete", manifest=self.manifest | {"components": {"office": "a" * 64}})
        self.deny("plans-incomplete", manifest=self.manifest | {"plans": {}})
        self.deny("batch-inventory-invalid", manifest=self.manifest | {"batches": []})
        self.deny("batch-inventory-invalid", manifest=self.manifest | {"batches": self.manifest["batches"] * 2})
        modified = copy.deepcopy(self.manifest)
        modified["plans"]["rollback"] = "2" * 64
        self.deny("package-or-evidence-changed", manifest=modified)


class ReleaseAdmissionTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.keys = tempfile.TemporaryDirectory(prefix="cc-release-fixture-keys-")
        cls.addClassCleanup(cls.keys.cleanup)
        cls.signers = {}
        cls.private_keys = {}
        for role in ROLES:
            path = Path(cls.keys.name) / (role + ".pem")
            subprocess.run(["/usr/bin/openssl", "genpkey", "-algorithm", "ED25519", "-out", str(path)],
                           check=True, capture_output=True)
            der = subprocess.run(["/usr/bin/openssl", "pkey", "-in", str(path),
                                  "-pubout", "-outform", "DER"], check=True, capture_output=True).stdout
            cls.private_keys[role] = path
            cls.signers[role] = TrustedSigner("fixture-" + role, der)

    def setUp(self):
        self.state = tempfile.TemporaryDirectory(prefix="cc-release-fixture-state-")
        self.addCleanup(self.state.cleanup)
        fixture = ReleasePolicyTest()
        fixture.setUp()
        self.now, self.manifest, self.observed = fixture.now, fixture.manifest, fixture.observed
        self.admission = self.open_gate()

    def open_gate(self, signers=None):
        return ReleaseAdmission(Path(self.state.name), self.signers if signers is None else signers,
                                clock=lambda: self.now)

    def signed(self, role, payload, signer_role=None):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "payload"
            path.write_bytes(canonical(payload))
            result = subprocess.run(
                ["/usr/bin/openssl", "pkeyutl", "-sign", "-rawin", "-inkey",
                 str(self.private_keys[signer_role or role]), "-in", str(path)],
                check=True, capture_output=True,
            )
        return {"payload": payload, "signature": result.stdout.hex()}

    def envelope(self, alternate=False):
        manifest, observed = copy.deepcopy(self.manifest), copy.deepcopy(self.observed)
        if alternate:
            manifest.update(tag="release-fixture-2", candidate="9" * 40)
            observed.update(active_sandbox=manifest["candidate"], resolved_tag_commit=manifest["candidate"])
        observed["manifest_sha256"] = policy.digest(manifest)
        envelope = {"manifest": manifest}
        envelope["runtime_verifier"] = self.signed("runtime_verifier", {
            "type": "companycontrol.release-runtime.v1",
            "actor": self.signers["runtime_verifier"].actor,
            "observations": observed,
        })
        for role, confirm in (("requester", "RELEASE-PRODUCTION"),
                              ("independent_approver", "INDEPENDENT-APPROVAL")):
            envelope[role] = self.signed(role, {
                "type": "companycontrol.release-approval.v1", "role": role,
                "actor": self.signers[role].actor, "manifest_sha256": policy.digest(manifest),
                "approved_at": self.now - 60, "confirmation": confirm,
            })
        return envelope

    def assert_blocked(self, result, reason):
        self.assertEqual(result["result"], "blocked")
        self.assertEqual(result["reason"], reason)
        self.assertIs(result["request_enqueued"], False)
        self.assertIs(result["publication_allowed"], False)
        self.assertEqual(result["actions_executed"], 0)

    def row_count(self):
        with sqlite3.connect(Path(self.state.name) / "release-admission.sqlite3") as db:
            return db.execute("SELECT COUNT(*) FROM release_requests").fetchone()[0]

    def test_signed_request_is_durable_and_not_a_release(self):
        envelope = self.envelope()
        result = self.admission.submit(envelope)
        self.assertEqual(result["result"], "queued")
        self.assertIs(result["request_enqueued"], True)
        self.assertIs(result["publication_allowed"], False)
        self.assertEqual(result["actions_executed"], 0)
        self.assertEqual(self.row_count(), 1)
        self.assert_blocked(self.open_gate().submit(envelope), "duplicate-release-request")
        self.assert_blocked(self.open_gate().submit(self.envelope(alternate=True)), "release-slot-unavailable")
        self.assertEqual(self.row_count(), 1)

    def test_tampering_and_missing_or_wrong_signature(self):
        envelope = self.envelope()
        envelope["manifest"]["plans"]["rollback"] = "2" * 64
        self.assert_blocked(self.admission.submit(envelope), "package-or-evidence-changed")
        envelope = self.envelope()
        envelope["requester"]["payload"]["actor"] = "wrong"
        self.assert_blocked(self.admission.submit(envelope), "signature-or-role-invalid")
        envelope = self.envelope()
        envelope["independent_approver"] = self.signed(
            "independent_approver", envelope["independent_approver"]["payload"], "requester")
        self.assert_blocked(self.admission.submit(envelope), "signature-or-role-invalid")
        envelope = self.envelope()
        envelope.pop("runtime_verifier")
        self.assert_blocked(self.admission.submit(envelope), "signature-or-role-invalid")
        self.assertEqual(self.row_count(), 0)

    def test_signed_but_wrong_confirmation_and_stale_runtime(self):
        envelope = self.envelope()
        payload = envelope["requester"]["payload"] | {"confirmation": "YES"}
        envelope["requester"] = self.signed("requester", payload)
        self.assert_blocked(self.admission.submit(envelope), "signature-or-role-invalid")
        envelope = self.envelope()
        self.now += 301
        self.assert_blocked(self.admission.submit(envelope), "runtime-evidence-stale")
        self.assertEqual(self.row_count(), 0)

    def test_real_signature_does_not_override_policy(self):
        envelope = self.envelope()
        payload = envelope["runtime_verifier"]["payload"]
        payload["observations"]["gates"]["protected_release_boundary"] = False
        envelope["runtime_verifier"] = self.signed("runtime_verifier", payload)
        self.assert_blocked(self.admission.submit(envelope), "required-evidence-missing")
        self.assertEqual(self.row_count(), 0)

    def test_same_key_or_actor_cannot_approve_independently(self):
        same_key = self.signers | {"independent_approver": TrustedSigner(
            "another-actor", self.signers["requester"].public_key_der)}
        with self.assertRaises(ValueError):
            self.open_gate(same_key)
        same_actor = self.signers | {"independent_approver": TrustedSigner(
            self.signers["requester"].actor.upper(), self.signers["independent_approver"].public_key_der)}
        with self.assertRaises(ValueError):
            self.open_gate(same_actor)

    def test_service_configuration_binds_uid_and_rejects_duplicate_fields(self):
        config = {"type": "companycontrol.release-admission-config.v1", "service_uid": 1234,
                  "signers": {r: {"actor": self.signers[r].actor,
                                  "public_key_der_hex": self.signers[r].public_key_der.hex()}
                              for r in ROLES}}
        self.assertEqual(parse_service_config(canonical(config), 1234), self.signers)
        with self.assertRaises(ValueError):
            parse_service_config(canonical(config), 1235)
        with self.assertRaises(ValueError):
            parse_service_config(canonical(config | {"service_uid": 0}), 0)
        with self.assertRaises(ValueError):
            strict_json(b'{"actor":"one","actor":"two"}')
        with self.assertRaises(ValueError):
            parse_service_config(canonical(config | {"signers": {}}), 1234)

    def test_concurrent_distinct_requests_only_one_admitted(self):
        gate2 = self.open_gate()
        envelope1, envelope2 = self.envelope(), self.envelope(alternate=True)
        with ThreadPoolExecutor(max_workers=2) as pool:
            first = pool.submit(self.admission.submit, envelope1)
            second = pool.submit(gate2.submit, envelope2)
            results = [first.result(), second.result()]
        self.assertEqual(sorted(r["result"] for r in results), ["blocked", "queued"])
        self.assert_blocked(next(r for r in results if r["result"] == "blocked"), "release-slot-unavailable")
        self.assertEqual(self.row_count(), 1)

    def test_unsafe_ledger_and_directory_are_rejected(self):
        ledger = Path(self.state.name) / "release-admission.sqlite3"
        ledger.chmod(0o644)
        with self.assertRaises(ValueError):
            self.open_gate()
        ledger.chmod(0o600)
        Path(self.state.name).chmod(0o755)
        with self.assertRaises(ValueError):
            self.open_gate()
        Path(self.state.name).chmod(0o700)

    def execution_proof(self, envelope, **changes):
        manifest = envelope["manifest"]
        payload = {
            "type": "companycontrol.release-execution.v1",
            "actor": self.signers["runtime_verifier"].actor,
            "manifest_sha256": policy.digest(manifest),
            "environment": "production",
            "run_id": "123456789",
            "run_commit": manifest["candidate"],
            "ref": "refs/tags/" + manifest["tag"],
            "approval_receipt_sha256": "7" * 64,
            "observations": copy.deepcopy(envelope["runtime_verifier"]["payload"]["observations"]),
        } | changes
        return self.signed("runtime_verifier", payload)

    def execution_rows(self):
        with sqlite3.connect(Path(self.state.name) / "release-admission.sqlite3") as db:
            return db.execute("SELECT state,phase FROM release_executions").fetchall()

    def adapter(self, *, fail_at=None, crash_at=None, on_phase=None):
        test = self
        class FakeAdapter:
            def __init__(self):
                self.calls = []
            def run_phase(self, phase, context):
                # The only adapter in CI is a synthetic no-effects fixture.
                self.calls.append(phase)
                test.assertIn(("running", phase), test.execution_rows())
                if on_phase:
                    on_phase(phase, context)
                if phase == crash_at:
                    raise KeyboardInterrupt("fixture crash")
                return phase != fail_at
        return FakeAdapter()

    def test_execution_requires_queued_request_and_fresh_protected_proof(self):
        env = self.envelope()
        adapter = self.adapter()
        executor = ReleaseExecution(self.admission, adapter)
        self.assertEqual(executor.execute(self.execution_proof(env))["reason"], "no-admitted-request")
        self.assertEqual(self.admission.submit(env)["result"], "queued")
        self.assertEqual(executor.execute(self.execution_proof(env, environment="sandbox"))["reason"],
                         "execution-proof-invalid")
        self.assertEqual(executor.execute(self.execution_proof(env, ref="refs/heads/develop"))["reason"],
                         "release-identity-mismatch")
        proof = self.execution_proof(env)
        proof["payload"]["approval_receipt_sha256"] = "8" * 64
        self.assertEqual(executor.execute(proof)["reason"], "execution-proof-invalid")
        self.now += 301
        self.assertEqual(executor.execute(self.execution_proof(env))["reason"], "runtime-evidence-stale")
        self.assertEqual(adapter.calls, [])
        self.assertEqual(self.execution_rows(), [])

    def test_execution_records_phases_and_releases_slot_only_after_success(self):
        env = self.envelope()
        self.assertEqual(self.admission.submit(env)["result"], "queued")
        proof = self.execution_proof(env)
        adapter = self.adapter()
        executor = ReleaseExecution(self.admission, adapter)
        result = executor.execute(proof)
        self.assertEqual(result["result"], "succeeded")
        self.assertEqual(adapter.calls, list(PHASES))
        self.assertEqual(self.execution_rows(), [("succeeded", "completed")])
        self.assertEqual(ReleaseExecution(self.open_gate(), adapter).execute(proof)["reason"],
                         "execution-already-recorded")
        self.assertEqual(self.open_gate().submit(self.envelope(alternate=True))["result"], "queued")

    def test_execution_failure_blocks_and_does_not_retry_or_activate(self):
        env = self.envelope()
        self.assertEqual(self.admission.submit(env)["result"], "queued")
        proof = self.execution_proof(env)
        adapter = self.adapter(fail_at="apply_reviewed_migration_plan")
        result = ReleaseExecution(self.admission, adapter).execute(proof)
        self.assertEqual(result["result"], "blocked-recovery-required")
        self.assertNotIn("activate_exact_artifact", adapter.calls)
        self.assertEqual(self.execution_rows(), [("blocked-recovery-required", "apply_reviewed_migration_plan")])
        self.assertEqual(ReleaseExecution(self.open_gate(), adapter).execute(proof)["reason"],
                         "execution-already-recorded")
        self.assert_blocked(self.open_gate().submit(self.envelope(alternate=True)), "release-slot-unavailable")

    def test_crash_leaves_durable_in_progress_blocker(self):
        env = self.envelope()
        self.assertEqual(self.admission.submit(env)["result"], "queued")
        proof = self.execution_proof(env)
        adapter = self.adapter(crash_at="activate_exact_artifact")
        with self.assertRaises(KeyboardInterrupt):
            ReleaseExecution(self.admission, adapter).execute(proof)
        self.assertEqual(self.execution_rows(), [("running", "activate_exact_artifact")])
        self.assertEqual(ReleaseExecution(self.open_gate(), adapter).execute(proof)["reason"],
                         "execution-already-recorded")
        self.assert_blocked(self.open_gate().submit(self.envelope(alternate=True)), "release-slot-unavailable")

    def test_expired_evidence_before_migration_blocks(self):
        env = self.envelope()
        self.assertEqual(self.admission.submit(env)["result"], "queued")
        proof = self.execution_proof(env)
        def expire(phase, context):
            if phase == "verify_restore_point":
                self.now += 301
        adapter = self.adapter(on_phase=expire)
        result = ReleaseExecution(self.admission, adapter).execute(proof)
        self.assertEqual(result["result"], "blocked-recovery-required")
        self.assertNotIn("apply_reviewed_migration_plan", adapter.calls)
        self.assertNotIn("activate_exact_artifact", adapter.calls)

    def fixed_adapter_fixture(self, response_valid=True):
        root = Path(self.state.name)
        staging = root / "staging"
        staging.mkdir(mode=0o700)
        helpers = root / "helpers"
        helpers.mkdir(mode=0o700)
        # Fictitious local fixture helper; no deploy commands, network or writes.
        helper = helpers / "fixture-phase-helper"
        code = """#!/usr/bin/python3
import json, sys
r = json.load(sys.stdin)
assert sys.argv[1:] == ["--phase", r["phase"]]
assert r["authorization"]["payload"] == r["execution"]
assert r["admission"]["manifest"] == r["manifest"]
assert len(r["authorization"]["signature"]) == 128
print(json.dumps({"result": %s, "phase":r["phase"], "manifest_sha256":r["execution"]["manifest_sha256"], "run_id":r["execution"]["run_id"]}))
""" % repr("verified" if response_valid else "unverified")
        helper.write_text(code, encoding="utf-8")
        helper.chmod(0o700)
        stage_files = {"artifact.bin": b"synthetic immutable artifact",
                       "acceptance.json": b'{"fixture":true}'}
        stage_files.update({f"components/{name}.bin": name.encode() for name in policy.COMPONENTS})
        stage_files.update({f"plans/{name}.json": name.encode() for name in
                            ("migrations", "configuration", "compatibility", "backup", "rollback")})
        hashes = {p: hashlib.sha256(data).hexdigest() for p, data in stage_files.items()}
        self.manifest["artifact_sha256"] = hashes["artifact.bin"]
        self.manifest["acceptance_sha256"] = hashes["acceptance.json"]
        self.manifest["components"] = {name: hashes[f"components/{name}.bin"] for name in policy.COMPONENTS}
        self.manifest["plans"] = {name: hashes[f"plans/{name}.json"] for name in
                                  ("migrations", "configuration", "compatibility", "backup", "rollback")}
        for key in ("artifact_sha256", "acceptance_sha256", "components"):
            self.observed[key] = copy.deepcopy(self.manifest[key])
        env = self.envelope()
        stage = staging / policy.digest(env["manifest"])
        stage.mkdir(mode=0o700)
        (stage / "components").mkdir(mode=0o700)
        (stage / "plans").mkdir(mode=0o700)
        for name, data in stage_files.items():
            path = stage / name
            path.write_bytes(data)
            path.chmod(0o600)
        adapter = ProductionAdapter(staging, helper, hashlib.sha256(helper.read_bytes()).hexdigest(),
                                    5, owner_uid=os.geteuid())
        return env, adapter, stage, helper

    def test_fixed_adapter_verifies_artifact_and_invokes_only_pinned_fixture_helper(self):
        env, adapter, _, _ = self.fixed_adapter_fixture()
        self.assertEqual(self.admission.submit(env)["result"], "queued")
        result = ReleaseExecution(self.admission, adapter).execute(self.execution_proof(env))
        self.assertEqual(result["result"], "succeeded")
        self.assertEqual(result["completed_phases"], len(PHASES))

    def test_fixed_adapter_rejects_changed_artifact_before_helper(self):
        env, adapter, stage, _ = self.fixed_adapter_fixture()
        (stage / "artifact.bin").write_bytes(b"tampered")
        self.assertEqual(self.admission.submit(env)["result"], "queued")
        result = ReleaseExecution(self.admission, adapter).execute(self.execution_proof(env))
        self.assertEqual(result["result"], "blocked-recovery-required")
        self.assertEqual(result["completed_phases"], 0)

    def test_fixed_adapter_rejects_changed_plan_and_symlink(self):
        env, adapter, stage, _ = self.fixed_adapter_fixture()
        proof = self.execution_proof(env)
        context = {"manifest": env["manifest"], "execution": proof["payload"],
                   "authorization": proof, "admission": env}
        plan = stage / "plans" / "rollback.json"
        original = plan.read_bytes()
        plan.write_bytes(b"changed")
        self.assertIs(adapter.run_phase(PHASES[0], context), False)
        plan.write_bytes(original)
        other = stage / "duplicate-plan.json"
        other.write_bytes(original)
        other.chmod(0o600)
        plan.unlink()
        plan.symlink_to(other)
        self.assertIs(adapter.run_phase(PHASES[0], context), False)

    def test_fixed_adapter_rejects_changed_helper_or_unverified_receipt(self):
        env, adapter, _, helper = self.fixed_adapter_fixture(response_valid=False)
        self.assertEqual(self.admission.submit(env)["result"], "queued")
        result = ReleaseExecution(self.admission, adapter).execute(self.execution_proof(env))
        self.assertEqual(result["result"], "blocked-recovery-required")
        self.assertEqual(result["completed_phases"], 0)
        helper.write_text("#!/usr/bin/python3\nprint('changed')\n", encoding="utf-8")
        proof = self.execution_proof(env)
        self.assertIs(adapter.run_phase(PHASES[0], {"manifest":env["manifest"],
            "execution":proof["payload"], "authorization":proof, "admission":env}), False)


    def test_expired_evidence_before_activation_blocks(self):
        env = self.envelope()
        self.assertEqual(self.admission.submit(env)["result"], "queued")
        proof = self.execution_proof(env)
        def expire(phase, context):
            if phase == "apply_reviewed_migration_plan":
                self.now += 3601
        adapter = self.adapter(on_phase=expire)
        result = ReleaseExecution(self.admission, adapter).execute(proof)
        self.assertEqual(result["result"], "blocked-recovery-required")
        self.assertEqual(result["completed_phases"], 4)
        self.assertFalse(result["release_completed"])
        self.assertIn("apply_reviewed_migration_plan", adapter.calls)
        self.assertNotIn("activate_exact_artifact", adapter.calls)
        self.assertNotIn("verify_health_and_acceptance", adapter.calls)
        self.assertEqual(self.execution_rows(), [("blocked-recovery-required", "activate_exact_artifact")])
        self.assertEqual(ReleaseExecution(self.open_gate(), adapter).execute(proof)["reason"],
                         "execution-already-recorded")
        # A newly signed, fresh request must still be blocked by the durable recovery state.
        self.observed["observed_at"] = self.now - 1
        self.assert_blocked(self.open_gate().submit(self.envelope(alternate=True)), "release-slot-unavailable")

    def test_expired_approval_before_activation_blocks_with_fresh_observations(self):
        env = self.envelope()
        role = "independent_approver"
        payload = env[role]["payload"] | {"approved_at": self.now - 3599}
        env[role] = self.signed(role, payload)
        self.assertEqual(self.admission.submit(env)["result"], "queued")
        proof = self.execution_proof(env)
        def expire(phase, context):
            if phase == "apply_reviewed_migration_plan":
                self.now += 2
        adapter = self.adapter(on_phase=expire)
        result = ReleaseExecution(self.admission, adapter).execute(proof)
        self.assertEqual(result["result"], "blocked-recovery-required")
        self.assertNotIn("activate_exact_artifact", adapter.calls)
        self.assertEqual(self.execution_rows(), [("blocked-recovery-required", "activate_exact_artifact")])


if __name__ == "__main__":
    unittest.main()
