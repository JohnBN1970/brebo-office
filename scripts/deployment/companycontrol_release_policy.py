"""Pure release verification policy. No network, persistence, execution or deployment.

All inputs at this layer MUST come from a trusted verifier: signature/identity
verification, protected release settings and actual runtime observations are
separate prerequisites. The result is a dry-run plan, never authorization.
"""
import hashlib
import json
import re

GATES = ("source_integrity", "integrated_ci", "independent_review",
         "functional_acceptance", "dependencies", "production_compatibility",
         "migration_plan", "backup_verified", "rollback_verified",
         "protected_release_boundary")
COMPONENTS = ("office", "finance-core", "mail-core", "mail-gateway", "archive-worker")


def digest(value):
    return hashlib.sha256(json.dumps(value, ensure_ascii=False, sort_keys=True,
                                     separators=(",", ":"), allow_nan=False).encode("utf-8")).hexdigest()


def match(pattern, value):
    return isinstance(value, str) and re.fullmatch(pattern, value) is not None


def sha(value):
    return match(r"[a-f0-9]{40}", value)


def checksum(value):
    return match(r"[a-f0-9]{64}", value)


def actor(value):
    return match(r"[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}", value)


def blocked(code):
    return {"mode": "dry-run", "result": "blocked", "reason": code,
            "publication_allowed": False, "actions_executed": 0}


def evaluate(manifest, observations, approvals, now):
    """Validate exact scope, verified evidence, separate approvals and replay state.

    The caller is responsible for authenticating these inputs. Never pass browser
    data or unsigned JSON as observations/approvals. No callable production entry
    point exists in this module.
    """
    if not isinstance(manifest, dict) or set(manifest) != {
        "type", "tag", "candidate", "baseline", "scope", "components",
        "artifact_sha256", "acceptance_sha256", "batches", "plans"
    } or manifest["type"] != "companycontrol.release-candidate.v1":
        return blocked("manifest-invalid")
    candidate, baseline = manifest["candidate"], manifest["baseline"]
    if not sha(candidate) or not sha(baseline) or candidate == baseline:
        return blocked("release-identities-invalid")
    if not match(r"release-[A-Za-z0-9][A-Za-z0-9._-]{0,79}", manifest["tag"]):
        return blocked("release-tag-invalid")
    if manifest["scope"] != "office-only":
        return blocked("scope-not-supported")
    if not checksum(manifest["artifact_sha256"]) or not checksum(manifest["acceptance_sha256"]):
        return blocked("artifact-or-acceptance-identity-invalid")
    components = manifest["components"]
    if not isinstance(components, dict) or set(components) != set(COMPONENTS) \
       or any(not checksum(v) for v in components.values()):
        return blocked("component-inventory-incomplete")
    plans = manifest["plans"]
    if not isinstance(plans, dict) or set(plans) != {"migrations", "configuration", "compatibility", "backup", "rollback"} \
       or any(not checksum(v) for v in plans.values()):
        return blocked("plans-incomplete")
    batches = manifest["batches"]
    if not isinstance(batches, list) or not 1 <= len(batches) <= 500:
        return blocked("batch-inventory-invalid")
    seen = set()
    for entry in batches:
        if not isinstance(entry, dict) or set(entry) != {"reference", "commit"} \
           or not match(r"[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}", entry["reference"]) \
           or not sha(entry["commit"]) or entry["reference"] in seen:
            return blocked("batch-inventory-invalid")
        seen.add(entry["reference"])
    manifest_sha = digest(manifest)
    if not isinstance(observations, dict) or set(observations) != {
        "active_sandbox", "active_production", "resolved_tag_commit", "artifact_sha256",
        "acceptance_sha256", "components", "manifest_sha256", "gates", "observed_at",
        "release_already_requested", "another_release_in_progress"
    }:
        return blocked("observations-incomplete")
    observed_at = observations["observed_at"]
    if type(now) is not int or type(observed_at) is not int or not 0 <= now-observed_at <= 300:
        return blocked("runtime-evidence-stale")
    if observations["active_sandbox"] != candidate or observations["resolved_tag_commit"] != candidate:
        return blocked("candidate-not-active-and-tagged")
    if observations["active_production"] != baseline:
        return blocked("production-baseline-changed")
    if observations["manifest_sha256"] != manifest_sha or observations["artifact_sha256"] != manifest["artifact_sha256"] \
       or observations["components"] != components or observations["acceptance_sha256"] != manifest["acceptance_sha256"]:
        return blocked("package-or-evidence-changed")
    gates = observations["gates"]
    if not isinstance(gates, dict) or set(gates) != set(GATES) or any(v is not True for v in gates.values()):
        return blocked("required-evidence-missing")
    if observations["release_already_requested"] is not False:
        return blocked("duplicate-or-unverified-request")
    if observations["another_release_in_progress"] is not False:
        return blocked("release-slot-unavailable")
    if not isinstance(approvals, list) or len(approvals) != 2:
        return blocked("two-approvals-required")
    roles = {}
    for a in approvals:
        if not isinstance(a, dict) or set(a) != {"role", "actor", "manifest_sha256", "approved_at"} \
           or a["role"] not in ("requester", "independent_approver") or a["role"] in roles \
           or not actor(a["actor"]) or a["manifest_sha256"] != manifest_sha \
           or type(a["approved_at"]) is not int or not 0 <= now-a["approved_at"] <= 3600:
            return blocked("approval-invalid-or-stale")
        roles[a["role"]] = a["actor"]
    if set(roles) != {"requester", "independent_approver"} or \
       roles["requester"].casefold() == roles["independent_approver"].casefold():
        return blocked("independent-approval-required")
    return {"mode": "dry-run", "result": "plan-valid", "manifest_sha256": manifest_sha,
            "candidate": candidate, "baseline": baseline, "tag": manifest["tag"],
            "steps": ["revalidate_protected_boundary", "acquire_exclusive_release_slot",
                      "recheck_manifest_and_runtime_evidence", "verify_restore_point",
                      "apply_reviewed_migration_plan", "activate_exact_artifact",
                      "verify_health_and_acceptance"],
            "on_failure": "stop_and_follow_reviewed_rollback_plan",
            "publication_allowed": False, "actions_executed": 0}
