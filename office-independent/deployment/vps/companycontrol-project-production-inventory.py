#!/usr/bin/env python3
"""Read-only local MariaDB source inventory for the first Projecten/OnSite release.

Never infers the canonical production database from its name or table contents.
Uses only a local Unix socket and the invoking account's socket authentication.
No credentials, business records, migrations, deployment or release authority.
"""
import argparse
import json
import re
import subprocess
import sys
import unittest

GROUPS = {
    "project_core": ("office_projects", "office_buildings", "office_project_buildings"),
    "identity_and_access": ("office_operator_accounts", "office_operator_sessions",
                            "office_login_attempts", "office_project_memberships",
                            "office_inzet_people", "office_inzet_project_team",
                            "office_account_personnel_links"),
    "preparation": ("office_project_start_dossiers", "office_project_start_approvals",
                    "office_project_start_events", "office_project_start_questions",
                    "office_project_wbs_nodes", "office_project_plan_activities",
                    "office_project_plan_dependencies", "office_project_plan_events"),
    "documents": ("office_documents", "office_document_originals",
                  "office_document_contexts", "office_document_sources"),
    "onsite": ("office_onsite_device_tokens", "office_onsite_activation_invitations",
               "office_onsite_event_inbox", "office_onsite_package_releases",
               "office_onsite_package_recipients", "office_onsite_package_documents",
               "office_onsite_project_reports", "office_onsite_report_documents",
               "office_onsite_office_messages", "office_onsite_office_message_recipients",
               "office_onsite_office_message_documents"),
    "hours_and_budget": ("office_inzet_approved_hours", "office_inzet_actual_labour_costs",
                         "office_calc_work_budget_baselines", "office_calc_work_budget_lines"),
}
LEGACY_MARKERS = ("node_field_data", "users_field_data", "user__field_brebo_employee_number")
TABLES = frozenset(t for group in GROUPS.values() for t in group) | frozenset(LEGACY_MARKERS)
CORE_COLUMNS = {
    "office_projects": ("id", "code", "title", "status"),
    "office_buildings": ("id",),
    "office_project_buildings": ("project_id", "building_id"),
    "office_operator_accounts": ("id", "username", "password_hash", "active"),
    "office_project_memberships": ("project_id", "operator_id", "permission"),
    "office_inzet_people": ("id", "active"),
    "office_inzet_project_team": ("project_id", "person_id"),
    "office_account_personnel_links": ("operator_id", "person_id"),
    "office_documents": ("id", "original_id", "lifecycle_status"),
    "office_document_contexts": ("document_id", "context_type", "context_id"),
    "office_onsite_device_tokens": ("person_id",),
}
# Counts are deliberately bounded to the core records, not all event/log tables.
COUNT_TABLES = frozenset(("office_projects", "office_buildings", "office_project_buildings",
                         "office_operator_accounts", "office_project_memberships",
                         "office_inzet_people", "office_inzet_project_team",
                         "office_account_personnel_links", "office_documents",
                         "office_document_originals", "office_document_contexts",
                         "office_project_wbs_nodes", "office_project_plan_activities",
                         "office_calc_work_budget_baselines"))
IDENT = re.compile(r"[A-Za-z0-9_][A-Za-z0-9_-]{0,63}")
SANDBOX = re.compile(r"(?:^|[_-])(?:test|sandbox|demo|fixture|ci|staging)(?:$|[_-])", re.I)


def identifier(name):
    if not isinstance(name, str) or not IDENT.fullmatch(name):
        raise ValueError("unsupported_identifier")
    return name


def sql_names(names):
    return ",".join("'" + identifier(name) + "'" for name in sorted(names))


def discover_sql():
    return ("SELECT TABLE_SCHEMA,TABLE_NAME FROM information_schema.TABLES "
            "WHERE TABLE_TYPE='BASE TABLE' AND TABLE_NAME IN (" + sql_names(TABLES) + ") "
            "ORDER BY TABLE_SCHEMA,TABLE_NAME;")


def run_sql(sql):
    # No option files, passwords on the command line, remote connection or reconnect.
    # An authorized local operator may use the existing Unix-socket identity.
    env = {"PATH": "/usr/sbin:/usr/bin:/sbin:/bin", "LC_ALL": "C"}
    proc = subprocess.run(
        ["mariadb", "--no-defaults", "--protocol=socket", "--host=localhost",
         "--connect-timeout=5", "--skip-reconnect", "--batch",
         "--skip-column-names", "--raw"],
        input="START TRANSACTION READ ONLY;\n" + sql + "\nROLLBACK;\n",
        env=env, text=True, capture_output=True, timeout=30, check=False,
    )
    if proc.returncode:
        # Never echo client stderr, connection settings or unexpected output.
        raise RuntimeError("local_socket_query_failed")
    return proc.stdout


def parse_pairs(output, allowed_second):
    result = {}
    for line in output.splitlines():
        fields = line.split("\t")
        if len(fields) != 2 or not IDENT.fullmatch(fields[0]) or fields[1] not in allowed_second:
            raise ValueError("unexpected_metadata")
        values = result.setdefault(fields[0], set())
        if fields[1] in values:
            raise ValueError("duplicate_metadata")
        values.add(fields[1])
    return result


def candidates(output):
    result = parse_pairs(output, TABLES)
    return {name: tables for name, tables in result.items()
            if "office_projects" in tables or
            "office_operator_accounts" in tables or
            set(LEGACY_MARKERS).issubset(tables)}


def describe(name, tables):
    has_native = bool(tables & (TABLES - set(LEGACY_MARKERS)))
    has_legacy = set(LEGACY_MARKERS).issubset(tables)
    classification = ("sandbox_named" if SANDBOX.search(name) else
                      "mixed_candidate_unverified" if has_native and has_legacy else
                      "native_candidate_unverified" if has_native else
                      "legacy_candidate_unverified")
    return {
        "schema": name,
        "classification": classification,
        "native_group_presence": {
            group: {"present": len(set(required) & tables), "expected": len(required),
                    "missing": sorted(set(required) - tables)}
            for group, required in GROUPS.items()
        },
        "legacy_markers_present": len(set(LEGACY_MARKERS) & tables),
    }


def column_sql(schema):
    schema = identifier(schema)
    return ("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.COLUMNS "
            "WHERE TABLE_SCHEMA='" + schema + "' AND TABLE_NAME IN (" +
            sql_names(CORE_COLUMNS) + ") ORDER BY TABLE_NAME,COLUMN_NAME;")


def parse_columns(output, tables):
    present = {}
    for line in output.splitlines():
        fields = line.split("\t")
        if (len(fields) != 2 or fields[0] not in CORE_COLUMNS or
                not IDENT.fullmatch(fields[1])):
            raise ValueError("unexpected_column_metadata")
        if fields[0] not in tables:
            raise ValueError("schema_changed_during_inventory")
        names = present.setdefault(fields[0], set())
        if fields[1] in names:
            raise ValueError("duplicate_column_metadata")
        names.add(fields[1])
    return {table: sorted(set(required) - present.get(table, set()))
            for table, required in CORE_COLUMNS.items()}


def count_sql(schema, tables):
    schema = identifier(schema)
    return "\n".join("SELECT '" + table + "',COUNT(*) FROM \x60" + schema +
                     "\x60.\x60" + table + "\x60;" for table in sorted(tables))


def parse_counts(output, tables):
    result = {}
    for line in output.splitlines():
        fields = line.split("\t")
        if (len(fields) != 2 or fields[0] not in tables or fields[0] in result or
                not re.fullmatch(r"[0-9]{1,20}", fields[1])):
            raise ValueError("unexpected_count_output")
        result[fields[0]] = int(fields[1])
    if set(result) != tables:
        raise ValueError("incomplete_count_output")
    return result


def inventory(query, selected=None):
    observed = candidates(query(discover_sql()))
    report = {
        "contract": "companycontrol-project-source-inventory-v1",
        "mode": "local_socket_read_only",
        "canonical_production_source_verified": False,
        "publication_allowed": False,
        "candidates": [describe(name, observed[name]) for name in sorted(observed)],
    }
    if selected is not None:
        selected = identifier(selected)
        if selected not in observed:
            raise ValueError("selected_schema_not_discovered")
        tables = observed[selected]
        wanted = tables & COUNT_TABLES
        report["selected"] = {
            "schema": selected,
            "missing_core_columns": parse_columns(query(column_sql(selected)), tables),
            "aggregate_counts": parse_counts(query(count_sql(selected, wanted)), wanted) if wanted else {},
        }
        # A concurrent DDL change invalidates this snapshot. This is not a
        # coherent data migration/backup snapshot even when names match.
        if candidates(query(discover_sql())).get(selected) != tables:
            raise ValueError("schema_changed_during_inventory")
    return report


class ContractTest(unittest.TestCase):
    def test_discovery_only_no_data_and_no_release_authority(self):
        statements = []
        def query(sql):
            statements.append(sql)
            return ("brebo_office_test\toffice_projects\n"
                    "brebo_office_test\toffice_operator_accounts\n"
                    "office_live_candidate\toffice_projects\n"
                    "other_site\tnode_field_data\n")
        report = inventory(query)
        self.assertEqual(len(statements), 1)
        self.assertIn("information_schema.TABLES", statements[0])
        self.assertEqual([x["classification"] for x in report["candidates"]],
                         ["sandbox_named", "native_candidate_unverified"])
        self.assertFalse(report["canonical_production_source_verified"])
        self.assertFalse(report["publication_allowed"])
        self.assertNotIn("other_site", json.dumps(report))

    def test_selected_aggregate_only_and_missing_columns(self):
        calls = []
        def query(sql):
            calls.append(sql)
            if "information_schema.TABLES" in sql:
                return "office_live_candidate\toffice_projects\n"
            if "information_schema.COLUMNS" in sql:
                return "office_projects\tid\noffice_projects\tcode\n"
            return "office_projects\t42\n"
        report = inventory(query, "office_live_candidate")
        self.assertEqual(report["selected"]["aggregate_counts"], {"office_projects": 42})
        self.assertEqual(report["selected"]["missing_core_columns"]["office_projects"],
                         ["status", "title"])
        self.assertEqual(len(calls), 4)
        self.assertIn("COUNT(*) FROM \x60office_live_candidate\x60.\x60office_projects\x60", calls[2])
        self.assertFalse(report["publication_allowed"])

    def test_reject_injection_duplicates_and_incomplete_counts(self):
        for name in ("bad;DROP TABLE", "x\x60", "a\nb", ""):
            with self.assertRaises(ValueError):
                column_sql(name)
        with self.assertRaises(ValueError):
            inventory(lambda _: "", "unknown")
        with self.assertRaises(ValueError):
            candidates("x\toffice_projects\nx\toffice_projects\n")
        with self.assertRaises(ValueError):
            parse_counts("", {"office_projects"})
        with self.assertRaises(ValueError):
            parse_counts("office_projects\tsecret\n", {"office_projects"})

    def test_legacy_not_native_and_sandbox_never_production(self):
        legacy = set(LEGACY_MARKERS)
        self.assertEqual(describe("legacy", legacy)["classification"], "legacy_candidate_unverified")
        self.assertEqual(describe("prod_test", set(TABLES))["classification"], "sandbox_named")

    def test_schema_drift_blocks(self):
        answers = iter(("office_live_candidate\toffice_projects\n",
                        "office_projects\tid\n", "office_projects\t1\n", ""))
        with self.assertRaisesRegex(ValueError, "schema_changed"):
            inventory(lambda _: next(answers), "office_live_candidate")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--schema", help="explicit candidate for bounded aggregate counts")
    parser.add_argument("--self-test", action="store_true", help="synthetic fixture tests; no DB or network")
    args = parser.parse_args()
    if args.self_test:
        if args.schema is not None:
            parser.error("--self-test does not accept a schema")
        suite = unittest.defaultTestLoader.loadTestsFromTestCase(ContractTest)
        return 0 if unittest.TextTestRunner(verbosity=2).run(suite).wasSuccessful() else 1
    try:
        if args.schema is not None:
            identifier(args.schema)
        print(json.dumps(inventory(run_sql, args.schema), sort_keys=True))
    except (OSError, RuntimeError, ValueError, subprocess.SubprocessError):
        print("PROJECT_PRODUCTION_INVENTORY=BLOCKED", file=sys.stderr)
        return 2
    print("PROJECT_PRODUCTION_INVENTORY=READ_ONLY_OBSERVATION")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
