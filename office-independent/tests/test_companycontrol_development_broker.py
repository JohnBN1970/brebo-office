import importlib.util
import json
import os
import socket
import socketserver
import threading
import subprocess
import sqlite3
import pathlib
import tempfile
import unittest

ROOT = pathlib.Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location(
    "development_broker", ROOT / "deployment/vps/companycontrol-development-broker.py")
broker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(broker)


class Provider:
    def __init__(self, visibility="private", fail=False):
        self.target_visibility = visibility
        self.fail = fail
        self.calls = []

    def visibility(self):
        return self.target_visibility

    def create(self, title, body):
        self.calls.append((title, body))
        if self.fail:
            raise TimeoutError("synthetic response lost")
        return 42


class BrokerTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.path = pathlib.Path(self.temp.name) / "requests.sqlite3"
        self.outbox = broker.Outbox(self.path)

    def tearDown(self):
        self.temp.cleanup()

    def request(self, number=1, mode="local", actor="19", **changes):
        request = dict(action="submit", id=f"{number:032x}", actor=actor,
                       release="a" * 40, module="CRM", title="Beter overzicht",
                       description="Toon fictieve dossiers.\nGebruik een overzicht.", delivery=mode)
        return request | changes

    def test_local_registration_idempotent_and_private(self):
        r = self.request()
        receipt = self.outbox.submit(r)
        self.assertEqual(receipt["state"], "local")
        self.assertEqual(self.outbox.submit(r), receipt)
        with self.assertRaises(ValueError):
            self.outbox.submit(r | {"title": "Gewijzigde titel"})
        with self.assertRaises(ValueError):
            self.outbox.submit(r | {"actor": "20"})
        self.assertEqual(len(self.outbox.listing("19")["requests"]), 1)
        self.assertEqual(self.outbox.listing("20")["requests"], [])
        self.assertEqual(broker.Outbox(self.path).listing("19")["requests"][0]["description"], r["description"])
        provider = Provider()
        self.assertEqual(self.outbox.dispatch_one(provider), "idle")
        self.assertEqual(provider.calls, [])

    def test_static_catalog_matches_php(self):
        php = ROOT / "src/Approval/OfficeDevelopmentContext.php"
        code = 'require '+json.dumps(str(php))+'; echo json_encode(\\Brebo\\Office\\Approval\\OfficeDevelopmentContext::PAGES);'
        catalog = json.loads(subprocess.check_output(["php", "-r", code]))
        self.assertEqual({key: tuple(value[:2]) for key, value in catalog.items()}, broker.PAGES)

    def test_page_scoped_requests_and_context_mismatch(self):
        a = self.request(1, page_key="deals", kind="fault")
        b = self.request(2, page_key="lead-detail", kind="feature")
        self.outbox.submit(a)
        self.outbox.submit(b)
        self.assertEqual(self.outbox.submit(a)["state"], "local")
        self.assertEqual([x["id"] for x in self.outbox.listing("19", "deals")["requests"]], [a["id"]])
        self.assertEqual(self.outbox.listing("19", "deals")["requests"][0]["kind"], "fault")
        self.assertEqual(self.outbox.listing("20", "deals")["requests"], [])
        self.assertEqual(len(self.outbox.listing("19")["requests"]), 2)
        for changes in ({"page_key": "calc", "kind": "fault"},
                        {"page_key": "deals?customer_id=123", "kind": "fault"},
                        {"page_key": "deals", "kind": "deploy"}):
            with self.assertRaises(ValueError):
                self.outbox.submit(self.request(3, **changes))
        with self.assertRaises(ValueError):
            self.outbox.submit(a | {"kind": "feature"})
        with self.assertRaises(ValueError):
            self.outbox.listing("19", "../production")
        self.outbox.submit(self.request(3, "private", page_key="deals", kind="fault", allow_duplicate=True))
        p = Provider()
        self.assertEqual(self.outbox.dispatch_one(p), "submitted")
        self.assertIn("Scherm: Deals (deals)", p.calls[0][1])
        self.assertIn("Type: Fout melden", p.calls[0][1])
        self.assertNotIn("/office-test/", p.calls[0][1])

    def test_legacy_receipt_schema_upgrade(self):
        path = pathlib.Path(self.temp.name) / "legacy.sqlite3"
        with sqlite3.connect(path) as db:
            db.execute("""CREATE TABLE requests (
                id TEXT PRIMARY KEY, actor TEXT NOT NULL, release TEXT NOT NULL,
                module TEXT NOT NULL, title TEXT NOT NULL, description TEXT NOT NULL,
                delivery TEXT NOT NULL, state TEXT NOT NULL, created TEXT NOT NULL,
                updated TEXT NOT NULL, external_id INTEGER, detail TEXT NOT NULL DEFAULT ''
            )""")
            r = self.request()
            db.execute("INSERT INTO requests VALUES (?,?,?,?,?,?,?,?,?,?,?,?)",
                       tuple(r[k] for k in ("id","actor","release","module","title","description","delivery")) +
                       ("local","2026-01-01","2026-01-01",None,""))
        upgraded = broker.Outbox(path)
        row = upgraded.listing("19")["requests"][0]
        self.assertEqual(row["page_key"], "")
        self.assertEqual(row["kind"], "improvement")
        self.assertEqual(upgraded.submit(r)["state"], "local")
        self.assertEqual(upgraded.listing("19","deals")["requests"], [])
        self.assertEqual(len(broker.Outbox(path).listing("19")["requests"]),1)

    def test_duplicate_warning_before_storage_and_explicit_confirmation(self):
        first = self.request(1, page_key="deals", kind="fault")
        second = self.request(2, "private", page_key="deals", kind="fault",
                              title="BETER   OVERZICHT", description="Een andere fictieve omschrijving.")
        self.assertEqual(self.outbox.submit(first)["state"], "local")
        receipt = self.outbox.submit(second)
        self.assertTrue(receipt["duplicate"])
        self.assertEqual(receipt["id"], second["id"])
        self.assertEqual(receipt["matches"], [{"id": first["id"], "title": first["title"], "state": "local"}])
        self.assertEqual(len(self.outbox.listing("19")["requests"]), 1)
        p = Provider()
        self.assertEqual(self.outbox.dispatch_one(p), "idle")
        # No cross-owner disclosure or cross-screen false duplicate.
        self.assertEqual(self.outbox.submit(second | {"actor": "20"})["state"], "queued")
        third = self.request(3, page_key="lead-detail", kind="fault")
        self.assertEqual(self.outbox.submit(third)["state"], "local")
        fourth = self.request(4, page_key="deals", kind="fault", title="Nieuwe titel")
        self.assertTrue(self.outbox.submit(fourth)["duplicate"])
        with self.assertRaises(ValueError):
            self.outbox.submit(fourth | {"allow_duplicate": "yes"})
        self.assertEqual(self.outbox.submit(fourth | {"allow_duplicate": True})["state"], "local")
        self.assertEqual(self.outbox.submit(fourth)["state"], "local")
        self.assertEqual(len(self.outbox.listing("19", "deals")["requests"]), 2)

    def test_public_deny_by_default(self):
        self.outbox.submit(self.request(1, "private"))
        self.outbox.submit(self.request(2, "public-consent", title="Andere opdracht", description="Een andere fictieve opdracht."))
        p = Provider("public")
        self.assertEqual(self.outbox.dispatch_one(p, True), "blocked")
        self.assertEqual(self.outbox.dispatch_one(p, False), "blocked")
        self.assertEqual(p.calls, [])
        self.assertTrue(all(r["state"] == "blocked" for r in self.outbox.listing("19")["requests"]))

    def test_explicit_delivery_and_no_actor_metadata(self):
        self.outbox.submit(self.request(1, "private"))
        self.outbox.submit(self.request(2, "public-consent", page_key="", kind="improvement", allow_duplicate=True))
        p = Provider("private")
        self.assertEqual(self.outbox.dispatch_one(p), "submitted")
        q = Provider("public")
        self.assertEqual(self.outbox.dispatch_one(q, True), "submitted")
        for provider in (p, q):
            self.assertEqual(len(provider.calls), 1)
            title, body = provider.calls[0]
            self.assertEqual(title, "[CRM] Beter overzicht")
            self.assertIn("    Toon fictieve dossiers.", body)
            self.assertIn("Transportreferentie: CC-", body)
            self.assertNotIn("actor", body)
            self.assertNotIn("a" * 40, body)
        self.assertEqual(self.outbox.listing("19")["requests"][0]["external_id"], 42)
        self.assertEqual(self.outbox.dispatch_one(q, True), "idle")

    def test_no_retry_after_ambiguous_receipt(self):
        self.outbox.submit(self.request(1, "private"))
        p = Provider(fail=True)
        self.assertEqual(self.outbox.dispatch_one(p), "uncertain")
        self.assertEqual(self.outbox.dispatch_one(p), "idle")
        self.assertEqual(len(p.calls), 1)
        self.outbox.submit(self.request(2, "private", title="Tweede opdracht", description="Tweede fictieve omschrijving."))
        self.outbox.submit(self.request(3, "private", title="Derde opdracht", description="Derde fictieve omschrijving."))
        self.assertIsNotNone(self.outbox.claim())
        self.assertIsNone(self.outbox.claim())
        self.assertEqual(broker.Outbox(self.path).dispatch_one(p), "idle")

    def test_refresh_verified_receipt_only_and_no_new_delivery(self):
        r = self.request(1, "private")
        self.outbox.submit(r)
        p = Provider()
        self.assertEqual(self.outbox.dispatch_one(p), "submitted")
        reads = []
        def read(number, request_id):
            reads.append((number, request_id))
            return "closed_completed"
        p.issue_state = read
        self.assertEqual(self.outbox.refresh_one(p), "closed_completed")
        item = self.outbox.listing("19")["requests"][0]
        self.assertEqual(item["state"], "submitted")
        self.assertEqual(item["tracker_state"], "closed_completed")
        self.assertIsNotNone(item["tracker_observed_at"])
        self.assertEqual(reads, [(42, r["id"])])
        self.assertEqual(self.outbox.listing("20")["requests"], [])
        self.assertEqual(self.outbox.refresh_one(p), "idle")
        self.assertEqual(len(p.calls), 1)
        # When visibility changes or evidence disappears, stale success must not remain confirmed.
        with self.outbox.db() as db:
            db.execute("UPDATE tracker_status SET checked_at='2000-01-01T00:00:00+00:00'")
        p.target_visibility = "public"
        self.assertEqual(self.outbox.refresh_one(p, True), "unverified")
        item = self.outbox.listing("19")["requests"][0]
        self.assertIsNone(item["tracker_observed_at"])
        self.assertEqual(item["tracker_state"], "unverified")
        self.assertEqual(len(reads), 1)

    def test_issue_state_checks_exact_receipt_and_reference(self):
        p = broker.GitHubProvider("test-token")
        rid = "a" * 32
        payload = {"number": 42, "html_url": "https://github.com/" + broker.REPO + "/issues/42",
                   "body": "Example\n\nTransportreferentie: CC-" + rid,
                   "state": "open", "state_reason": None}
        def read(suffix="", payload_unused=None):
            self.assertEqual(suffix, "/issues/42")
            return payload
        p.request = read
        self.assertEqual(p.issue_state(42, rid), "open")
        payload.update(state="closed", state_reason="completed")
        self.assertEqual(p.issue_state(42, rid), "closed_completed")
        payload.update(state_reason="not_planned")
        self.assertEqual(p.issue_state(42, rid), "closed_not_planned")
        payload.update(state_reason=None)
        self.assertEqual(p.issue_state(42, rid), "closed_unknown")
        for change in ({"number": 43}, {"html_url": "https://example.invalid/42"},
                       {"body": "missing reference"}, {"pull_request": {}}, {"state": "unknown"}):
            original = payload.copy()
            payload.update(change)
            with self.assertRaises(ValueError):
                p.issue_state(42, rid)
            payload.clear()
            payload.update(original)
        with self.assertRaises(ValueError):
            p.issue_state("../actions", rid)

    def test_validation(self):
        for changes in ({"actor": "0"}, {"id": "../test"}, {"release": "develop"},
                        {"module": "other"}, {"title": "bad\nline"}, {"delivery": "deploy"},
                        {"description": "abc"}, {"description": "@codex review this"},
                        {"title": "x" * 161}):
            with self.subTest(changes=changes):
                with self.assertRaises(ValueError):
                    self.outbox.submit(self.request(mode="private", **changes))
        self.assertEqual(self.outbox.listing("19")["requests"], [])

    def test_unix_socket_wire_and_peer_boundary(self):
        path = str(pathlib.Path(self.temp.name) / "broker.sock")
        with socketserver.UnixStreamServer(path, broker.Handler) as server:
            server.peer_uid = os.getuid()
            server.outbox = self.outbox
            thread = threading.Thread(target=server.serve_forever, daemon=True)
            thread.start()
            def call(request):
                with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as conn:
                    conn.settimeout(4)
                    conn.connect(path)
                    conn.sendall(json.dumps(request).encode() + b"\n")
                    with conn.makefile("rb") as stream:
                        return stream.readline()
            try:
                self.assertEqual(json.loads(call(self.request()))["state"], "local")
                self.assertEqual(len(json.loads(call({"action": "list", "actor": "19"}))["requests"]), 1)
                self.assertEqual(json.loads(call({"action": "list", "actor": "20"}))["requests"], [])
                idea = self.idea_request()
                self.assertEqual(json.loads(call(idea))["status"], "new")
                self.assertEqual(len(json.loads(call({"action": "idea_list", "actor": "19", "admin": False}))["ideas"]), 1)
                self.assertEqual(json.loads(call({"action": "idea_list", "actor": "20", "admin": False}))["ideas"], [])
                event = self.transition(idea["id"], 30, "screening", 1)
                self.assertEqual(json.loads(call(event))["status"], "screening")
                self.assertFalse(json.loads(call(event | {"event_id": f"{31:032x}", "admin": False}))["ok"])
                self.assertFalse(json.loads(call({"action": "deploy"}))["ok"])
                server.peer_uid = os.getuid() + 1
                # A peer refused before its frame is read may receive EOF or ECONNRESET.
                try:
                    denied = call({"action": "list", "actor": "19"})
                except (ConnectionResetError, BrokenPipeError):
                    denied = b""
                self.assertEqual(denied, b"")
            finally:
                server.shutdown()
                thread.join(timeout=5)

    def test_github_fixed_endpoint_and_receipt(self):
        p = broker.GitHubProvider("test-token")
        with self.assertRaises(ValueError):
            p.request("/actions/workflows/deploy/dispatches")
        p.request = lambda suffix="", payload=None: {
            "full_name": broker.REPO, "private": True, "visibility": "private", "has_issues": True
        } if not suffix else {"number": 123, "html_url": "https://github.com/" + broker.REPO + "/issues/123"}
        self.assertEqual(p.visibility(), "private")
        self.assertEqual(p.create("title", "body"), 123)
        p.request = lambda suffix="", payload=None: {"number": 123, "html_url": "https://example.invalid/123"}
        with self.assertRaises(ValueError):
            p.create("title", "body")


    def idea_request(self, number=1, actor="19", **changes):
        request = dict(action="idea_submit", id=f"{number:032x}", actor=actor,
                       category="material", title="Circulair stelkozijn",
                       problem="Reststromen worden nog niet hoogwaardig toegepast.",
                       proposal="Onderzoek een composietprofiel met gerecyclede vezels.",
                       benefit="Minder primaire grondstoffen en montagehandelingen.")
        return request | changes

    def transition(self, idea_id, event_number, status, revision, actor="19", **changes):
        request = dict(action="idea_transition", idea_id=idea_id, event_id=f"{event_number:032x}",
                       actor=actor, admin=True, status=status, assessment="Eerste beoordeling.",
                       reason="", priority="normal", expected_revision=revision)
        return request | changes

    def test_idea_intake_is_private_idempotent_and_duplicate_checked(self):
        first = self.idea_request()
        receipt = self.outbox.submit_idea(first)
        self.assertEqual(receipt["status"], "new")
        self.assertEqual(self.outbox.submit_idea(first), receipt)
        duplicate = self.idea_request(2, title="Andere titel")
        duplicate_receipt = self.outbox.submit_idea(duplicate)
        self.assertTrue(duplicate_receipt["duplicate"])
        self.assertEqual(duplicate_receipt["matches"][0]["id"], first["id"])
        self.assertEqual(len(self.outbox.list_ideas("19")["ideas"]), 1)
        self.assertEqual(self.outbox.list_ideas("20")["ideas"], [])
        self.assertEqual(len(self.outbox.list_ideas("19", True)["ideas"]), 1)
        approved_duplicate = self.outbox.submit_idea(duplicate | {"allow_duplicate": True})
        self.assertEqual(approved_duplicate["status"], "new")
        self.assertEqual(len(self.outbox.list_ideas("19")["ideas"]), 2)
        self.assertEqual(len(self.outbox.list_ideas("20", True)["ideas"]), 2)

    def test_idea_decision_workflow_audit_and_revision_guard(self):
        idea = self.idea_request()
        self.outbox.submit_idea(idea)
        first = self.transition(idea["id"], 10, "screening", 1, assessment="Eerste screening afgerond.")
        result = self.outbox.transition_idea(first)
        self.assertEqual((result["status"], result["revision"]), ("screening", 2))
        second = self.transition(idea["id"], 11, "feasibility", 2, assessment="Techniek en markt onderzoeken.")
        self.assertEqual(self.outbox.transition_idea(second)["status"], "feasibility")
        third = self.transition(idea["id"], 12, "decision", 3, reason="Onderzoek voldoende onderbouwd.")
        self.assertEqual(self.outbox.transition_idea(third)["status"], "decision")
        fourth = self.transition(idea["id"], 13, "approved", 4, reason="Prototypefase afzonderlijk begroten.")
        final = self.outbox.transition_idea(fourth)
        self.assertEqual((final["status"], final["revision"]), ("approved", 5))
        self.assertTrue(self.outbox.transition_idea(fourth)["idempotent"])
        item = self.outbox.list_ideas("19", True)["ideas"][0]
        self.assertEqual(item["status"], "approved")
        self.assertEqual(item["priority"], "normal")
        self.assertEqual(len(item["events"]), 5)
        with self.assertRaises(ValueError):
            self.outbox.transition_idea(self.transition(idea["id"], 14, "rejected", 4, reason="Verouderde revisie."))
        with self.assertRaises(ValueError):
            self.outbox.transition_idea(self.transition(idea["id"], 15, "new", 5))
        with self.assertRaises(ValueError):
            self.outbox.transition_idea(self.transition(idea["id"], 16, "deferred", 5, admin=False))
        with self.assertRaises(ValueError):
            self.outbox.transition_idea(self.transition(idea["id"], 17, "rejected", 5, reason=""))

    def test_idea_validation_and_owner_scope(self):
        for changes in ({"id": "../bad"}, {"actor": "0"}, {"category": "unknown"},
                        {"title": "x"}, {"problem": "short"}, {"proposal": "short"},
                        {"title": "regel\x01Injectie"}, {"benefit": "x" * 2001},
                        {"allow_duplicate": "yes"}):
            with self.subTest(changes=changes):
                with self.assertRaises(ValueError):
                    self.outbox.submit_idea(self.idea_request(**changes))
        with self.assertRaises(ValueError):
            self.outbox.list_ideas("0")
        with self.assertRaises(ValueError):
            self.outbox.list_ideas("19", "yes")
        self.assertEqual(self.outbox.list_ideas("19")["ideas"], [])


if __name__ == "__main__":
    unittest.main()
