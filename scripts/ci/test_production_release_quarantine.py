#!/usr/bin/env python3
"""Contract for the intentionally quarantined historical production workflow."""
from pathlib import Path
import yaml

root = Path(__file__).resolve().parents[2]
workflow = yaml.load(
    (root / ".github/workflows/sboffice-deploy-develop.yml").read_text(encoding="utf-8"),
    Loader=yaml.BaseLoader,
)
assert workflow["name"] == "Deploy BREBO Office Production"
assert set(workflow["on"]) == {"workflow_dispatch"}, "No automatic production trigger"
assert set(workflow["permissions"]) == {"contents", "actions"}
assert all(value == "read" for value in workflow["permissions"].values())
jobs = workflow["jobs"]
assert set(jobs) == {"deploy"}, "Unexpected production job"
for name, job in jobs.items():
    assert job.get("if") == "${{ false }}", f"{name}: legacy production job must be unconditionally blocked"
    assert job.get("environment") == "production", "Preserve protected environment"
    assert "uses" not in job, "No alternate reusable production workflow"
print("LEGACY_PRODUCTION_WORKFLOW_QUARANTINE=PASS")
