#!/usr/bin/env python3
"""Exercise only synthetic release metadata; never connect to any environment."""
import copy
import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location(
    "policy", Path(__file__).resolve().parents[1] / "deployment/companycontrol_release_policy.py")
policy = importlib.util.module_from_spec(spec)
spec.loader.exec_module(policy)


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


if __name__ == "__main__":
    unittest.main()
