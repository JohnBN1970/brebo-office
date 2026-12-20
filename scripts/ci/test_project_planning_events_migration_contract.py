#!/usr/bin/env python3
"""Contract guard for the explicit Office-test planning-events migration."""
from pathlib import Path

root = Path(__file__).resolve().parents[2]
source = (root / "office-independent/deployment/vps/office-project-planning-events-migrate.php").read_text()
required = [
    "ROOT_OWNED_REVIEWED_INSTALLER_REQUIRED",
    "CONFIRM-OFFICE-TEST-PLAN-EVENTS",
    "OFFICE_TEST_DB_NAME",
    "brebo_office_test",
    "OFFICE_TEST_RELEASE=",
    "08d85f78f7c9cacfea961437281243757897d4db",
    "PRE_MIGRATION_BACKUP=CREATED_VERIFIED",
    "CREATE TABLE IF NOT EXISTS office_project_plan_events",
    "project-planning-events-v1",
    "PROJECT_OR_FINANCE_DATA_CHANGED=NO",
]
for marker in required:
    assert marker in source, f"Missing migration guard: {marker}"
for forbidden in ["production", "office_projects SET", "office_crm_relations SET", "office_crm_opportunities SET"]:
    assert forbidden not in source, f"Unexpected write scope: {forbidden}"
# A previous release lookup must not survive a concurrent symlink switch.
for blocker in ("RELEASE_CHANGED_DURING_OPERATION", "RELEASE_CHANGED_BEFORE_DDL"):
    assert "clearstatcache(true);\n        if (realpath($root.'/current') !== $release) planningEventsDeny('" + blocker + "');" in source
assert "OFFICE_PROJECT_PLANNING_ENABLED" not in source
print("OFFICE_TEST_PROJECT_PLANNING_EVENTS_MIGRATION_CONTRACT=PASS")
