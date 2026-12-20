#!/usr/bin/env python3
"""Guard the Office-test-only v25 planboard import boundaries."""
from pathlib import Path

root = Path(__file__).resolve().parents[2]
source = (root / "office-independent/deployment/vps/office-planboard-v25-import.php").read_text()

required = [
    "ROOT_OWNED_REVIEWED_INSTALLER_REQUIRED",
    "CONFIRM-OFFICE-TEST-PLANBOARD-V25",
    "brebo_office_test",
    "source_snapshot_date",
    "source_sha256",
    "project-planning-events-v1",
    "office_crm_external_identities",
    "OfficeNativeProjectWriter::create",
    "OfficeProjectContractRepository",
    "OfficeProjectBreakdownWriter",
    "OfficeProjectPlanningWriter",
    "recordSourceProgress",
    "source_progress_imported",
    "OfficeProjectmanagerRepository",
    "source_actual_progress_percent",
    "completed_evaluation",
    "NO_ACCEPTANCE_NO_TRANSFER_NO_FINANCE_POSTINGS=YES",
    "OVERALL_PLANNING_AUTHORITY=PR_2640",
]
for marker in required:
    assert marker in source, f"Missing planboard import guard: {marker}"

for forbidden in [
    "INSERT INTO office_crm_direct_project_transfers",
    "INSERT INTO office_calc_crm_acceptance_transfers",
    "INSERT INTO office_finance_postings",
    "INSERT INTO office_finance_invoices",
    "INSERT INTO office_inzet_actual_labour_costs",
    "publishBaseline(",
    "recordProgress(",
]:
    assert forbidden not in source, f"Import must not create acceptance, postings or publish actual progress: {forbidden}"

# Both existing-deal validation paths must reject non-prospect or closed deals.
for row in ("$candidate", "$rows[0]"):
    assert f"{row}['stage']!=='prospect'" in source
    assert f"{row}['status']!=='open'" in source
assert "'draft'" in source
assert "office_project_plan_events" in source
assert "PB25-ROOT" in source
assert "pb25-v25" in source
# CLI must explicitly load the planning policy before the writer; no autoloader.
policy_load = "require_once $trustedSource.'/src/Project/OfficeProjectPlanningPolicy.php';"
writer_load = "require_once $trustedSource.'/src/Project/OfficeProjectPlanningWriter.php';"
assert source.count(policy_load) == 1
assert source.index(policy_load) < source.index(writer_load)
# Replay and verification both take the final event in revision order.
assert "ORDER BY revision_after DESC" not in source
assert "ORDER BY revision_after ASC" in source
assert "$matchingSourceIndex!==count($sourceEvents)-1" in source
# Preserve both independently verified Excel totals: exact rounded project rows
# differ from the source-reported aggregate by one cent, not a general tolerance.
assert "'material_budget'=>'254063953'" in source
assert "['source_totals']['material_budget']??null)!=='2540639.52'" in source
assert "PLANBOARD_MATERIAL_ROUNDING_DELTA=0.01" in source
# Qbuild reuses an existing project, so verification must require exactly one
# active memo and match it to this workbook snapshot rather than count archived rows.
qbuild_verify = source.split("if($key==='PB25-0009')", 1)[1].split("$pid=", 1)[0]
for marker in (
    "AND archived_at IS NULL",
    "$memoRows=$q->fetchAll(PDO::FETCH_ASSOC);",
    "count($memoRows)!==1",
    "$memoData['source_sha256']",
    "$memoData['source_key']",
    "$memoData['source_snapshot_date']",
):
    assert marker in qbuild_verify, f"Qbuild verification missing active source-memo guard: {marker}"
# Root execution may never load PHP from the deploy-owned runtime release.
for marker in (
    "$trustedRoot='/root/office-test-planboard-v25-source'",
    "ROOT_PRIVATE_REVIEWED_SOURCE_REQUIRED",
    "REVIEWED_SOURCE_IDENTITY_MISMATCH",
    "ROOT_PRIVATE_SOURCE_TREE_UNSAFE",
    "$entry->isLink()",
    "$entry->getOwner()!==0",
    "$entry->getPerms()&0022",
):
    assert marker in source, f"Missing root-private source guard: {marker}"
assert "require_once $release." not in source
assert source.count("require_once $trustedSource.") == 8
assert source.index("ROOT_PRIVATE_SOURCE_TREE_UNSAFE") < source.index("require_once $trustedSource.")
print("OFFICE_TEST_PLANBOARD_V25_IMPORT_CONTRACT=PASS")
