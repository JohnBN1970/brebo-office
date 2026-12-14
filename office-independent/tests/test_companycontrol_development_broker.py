import contextlib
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

    def test_local_review_is_append_only_owned_and_not_build_authority(self):
        r = self.request()
        self.outbox.submit(r)
        data = dict(action="review",id=r["id"],actor="19",release="b"*40,
                    decision="feasible",notes="Afgebakende wijziging.",expected=0)
        first = self.outbox.review(data)
        self.assertEqual(self.outbox.listing("19")["requests"][0]["review_decision"],"feasible")
        for changed in (data, data | {"actor":"20"}, data | {"expected":first["review_seq"],"decision":"start"},
                        data | {"expected":first["review_seq"],"notes":""}, data | {"authorize_sdk":True}):
            with self.assertRaises(ValueError):
                self.outbox.review(changed)
        second = self.outbox.review(data | {"expected":first["review_seq"],"decision":"information","notes":"Meer uitleg."})
        self.assertGreater(second["review_seq"],first["review_seq"])
        with self.outbox.db() as db:
            self.assertEqual(db.execute("SELECT COUNT(*) FROM request_reviews").fetchone()[0],2)
            self.assertEqual(db.execute("SELECT COUNT(*) FROM builds").fetchone()[0],0)
        self.assertEqual(self.outbox.listing("20")["requests"],[])
        self.assertEqual(self.outbox.dispatch_one(Provider()),"idle")

    def test_explicit_development_release_and_worker(self):
        spec = importlib.util.spec_from_file_location("build", ROOT / "deployment/vps/codex/build.py")
        build = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(build)
        provider = Provider("public")
        provider.issue_state = lambda number, rid: "open"
        r = self.request(mode="public-consent")
        self.outbox.submit(r)
        self.assertEqual(self.outbox.dispatch_one(provider, True), "submitted")
        review = dict(action="review", id=r["id"], actor="19", release="a"*40,
                      decision="feasible", notes="Afgebakende wijziging.", expected=0)
        seq = self.outbox.review(review)["review_seq"]
        data = dict(action="release-for-development", id=r["id"], actor="19", release="a"*40,
                    expected=seq, scope="docs/example.md", instruction="Verbeter fictieve tekst.", authorize_sdk=True)
        with self.assertRaises(ValueError):
            self.outbox.release_for_development(data)
        self.outbox.sdk_release_enabled = True
        for changes in ({"actor":"20"}, {"expected":seq+1}, {"release":"b"*40},
                        {"scope":"office-independent/public/index.php"}, {"scope":"docs/../secret.md"},
                        {"authorize_sdk":False}, {"instruction":"@private"}, {"instruction":" "}):
            with self.assertRaises(ValueError):
                self.outbox.release_for_development(data | changes)
        receipt = self.outbox.release_for_development(data)
        self.assertEqual(receipt["phase"], "release-queued")
        self.assertEqual(self.outbox.release_for_development(data), receipt)
        with self.assertRaises(ValueError):
            self.outbox.release_for_development(data | {"instruction":"Andere opdracht."})
        with self.assertRaises(ValueError):
            self.outbox.review(review | {"expected":seq, "decision":"rejected"})
        self.assertEqual(self.outbox.listing("20")["requests"], [])
        self.assertNotIn("instruction", self.outbox.listing("19")["requests"][0])
        self.assertEqual(build.run_authorized(self.outbox, provider, broker.now, True, None), "idle")
        calls = []
        def synthetic(directory, task, instruction, key, active):
            self.assertTrue(active())
            self.assertEqual(task["base"], "a"*40)
            calls.append((task["scope"], instruction))
            return "b"*40
        build.develop = synthetic
        # Simulate the review finding: many continuously eligible tracker rows,
        # plus a new submission. Neither may suppress the authorized worker.
        for n in range(2, 12):
            other = self.request(n, mode="public-consent", actor="20",
                title="Fictieve aanvraag "+str(n), description="Fictieve beschrijving "+str(n))
            self.outbox.submit(other)
            provider.create = lambda title, body, number=n: 40+number+1
            if n < 11:
                self.assertEqual(self.outbox.dispatch_one(provider, True), "submitted")
        worker = lambda: build.run_authorized(self.outbox, provider, broker.now, True, "test-key")
        # A status refresh is actually due and returns non-idle. The build
        # must nevertheless be consumed exactly once, in the same cycle.
        self.assertEqual(broker.dispatch_cycle(self.outbox, provider, True, False, True, worker),
                         ("open", "build-built"))
        self.assertEqual(broker.dispatch_cycle(self.outbox, provider, True, True, True, worker),
                         ("submitted", "idle"))
        self.assertEqual(broker.dispatch_cycle(self.outbox, provider, True, True, True, worker),
                         ("open", "idle"))
        self.assertEqual(calls, [("docs/example.md", "Verbeter fictieve tekst.")])
        self.assertEqual(self.outbox.listing("19")["requests"][0]["phase"], "built")
        self.assertEqual(self.outbox.release_for_development(data)["phase"], "built")

    def test_dispatch_cycle_never_runs_sdk_without_opt_in(self):
        class BusyOutbox:
            def dispatch_one(self, provider, public):
                return "idle"
            def refresh_one(self, provider, public):
                return "open"
        outbox = BusyOutbox()
        self.assertEqual(broker.dispatch_cycle(outbox, Provider(), True, True, True), ("open", "idle"))
        calls = []
        def worker():
            calls.append(1)
            return "build-built"
        for _ in range(120):
            self.assertEqual(broker.dispatch_cycle(outbox, Provider(), True, True, True, worker),
                             ("open", "build-built"))
        self.assertEqual(len(calls), 120)

    def test_development_release_blocks_local_and_uncertain_worker(self):
        spec = importlib.util.spec_from_file_location("build", ROOT / "deployment/vps/codex/build.py")
        build = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(build)
        self.outbox.sdk_release_enabled = True
        provider = Provider("public")
        provider.issue_state = lambda number, rid: "open"
        for number, mode in ((1,"local"),(2,"public-consent")):
            r = self.request(number, mode=mode, title="Voorbeeld "+str(number), description="Fictieve tekst "+str(number))
            self.outbox.submit(r)
            seq = self.outbox.review(dict(action="review", id=r["id"], actor="19", release="a"*40,
                decision="feasible", notes="Afgebakend.", expected=0))["review_seq"]
            data = dict(action="release-for-development", id=r["id"], actor="19", release="a"*40,
                expected=seq, scope="docs/example.md", instruction="Fictieve opdracht.", authorize_sdk=True)
            with self.assertRaises(ValueError):
                self.outbox.release_for_development(data)
        self.assertEqual(self.outbox.dispatch_one(provider, True), "submitted")
        self.outbox.release_for_development(data)
        self.assertEqual(build.run_authorized(self.outbox, provider, broker.now, False, "test-key"), "build-attention")
        self.assertEqual(build.run_authorized(self.outbox, provider, broker.now, True, "test-key"), "idle")
        self.assertEqual(self.outbox.listing("19")["requests"][0]["phase"], "attention")

    def test_ai_proposal_requires_consent_and_exact_approval(self):
        spec = importlib.util.spec_from_file_location("build", ROOT / "deployment/vps/codex/build.py")
        build = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(build)
        provider = Provider("public")
        provider.issue_state = lambda number, rid: "open"
        r = self.request(mode="public-consent")
        self.outbox.submit(r)
        self.assertEqual(self.outbox.dispatch_one(provider, True), "submitted")
        data = dict(action="request-plan", id=r["id"], actor="19", release="a"*40, authorize_analysis=True,authorize_source_analysis=True)
        with self.assertRaises(ValueError):
            self.outbox.request_plan(data)
        self.outbox.sdk_release_enabled = True
        for changes in ({"actor":"20"}, {"authorize_analysis":False}, {"authorize_source_analysis":False}, {"scope":"docs/example.md"}):
            with self.assertRaises(ValueError):
                self.outbox.request_plan(data | changes)
        receipt = self.outbox.request_plan(data)
        self.assertEqual(self.outbox.request_plan(data), receipt)
        seq = receipt["plan_seq"]
        approval = dict(action="approve-plan",id=r["id"],actor="19",release="a"*40,plan_seq=seq,authorize_sdk=True)
        with self.assertRaises(ValueError):
            self.outbox.approve_plan(approval)
        self.assertEqual(build.run_plan(self.outbox,provider,broker.now,True,None,broker.valid_scope,broker.valid_instruction),"idle")
        calls = []
        def proposal(task, key, active, valid_scope, valid_instruction):
            self.assertTrue(active())
            self.assertEqual(task["description"],r["description"])
            self.assertEqual(task["release"],"a"*40)
            calls.append(task["seq"])
            return "ready","docs/example.md","Verduidelijk fictieve tekst.","Documentatievoorstel."
        build.propose = proposal
        worker = lambda: build.run_plan(self.outbox,provider,broker.now,True,"fixture",broker.valid_scope,broker.valid_instruction)
        self.assertEqual(broker.dispatch_cycle(self.outbox,provider,True,False,True,worker),("open","plan-ready"))
        self.assertEqual(worker(),"idle")
        self.assertEqual(calls,[seq])
        row = self.outbox.listing("19")["requests"][0]
        self.assertEqual((row["plan_state"],row["plan_scope"],row["phase"]),("ready","docs/example.md",None))
        self.assertEqual(self.outbox.listing("20")["requests"],[])
        with self.outbox.db() as db:
            self.assertEqual(db.execute("SELECT COUNT(*) FROM builds").fetchone()[0],0)
            self.assertEqual(db.execute("SELECT COUNT(*) FROM request_reviews").fetchone()[0],0)
        for changes in ({"actor":"20"}, {"plan_seq":seq+1}, {"release":"b"*40},
                        {"authorize_sdk":False}, {"instruction":"Overschrijf voorstel."}):
            with self.assertRaises(ValueError):
                self.outbox.approve_plan(approval | changes)
        result = self.outbox.approve_plan(approval)
        self.assertEqual(result["phase"],"release-queued")
        self.assertEqual(self.outbox.approve_plan(approval),result)
        with self.outbox.db() as db:
            auth = db.execute("SELECT * FROM build_authorizations").fetchone()
            self.assertEqual((auth["scope"],auth["instruction"],auth["release"]),
                             ("docs/example.md","Verduidelijk fictieve tekst.","a"*40))
            self.assertEqual(db.execute("SELECT COUNT(*) FROM builds").fetchone()[0],1)
            self.assertEqual(db.execute("SELECT COUNT(*) FROM request_reviews").fetchone()[0],1)
        build.develop = lambda directory,task,instruction,key,active: "b"*40
        self.assertEqual(build.run_authorized(self.outbox,provider,broker.now,True,"fixture"),"build-built")
        self.assertEqual(self.outbox.approve_plan(approval)["phase"],"built")

    def test_ai_proposal_stale_and_nonpublic_blocked(self):
        spec = importlib.util.spec_from_file_location("build", ROOT / "deployment/vps/codex/build.py")
        build = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(build)
        self.outbox.sdk_release_enabled = True
        provider = Provider("public")
        provider.issue_state = lambda number, rid: "open"
        self.outbox.submit(self.request(1,mode="local"))
        with self.assertRaises(ValueError):
            self.outbox.request_plan(dict(action="request-plan",id=f"{1:032x}",actor="19",release="a"*40,authorize_analysis=True,authorize_source_analysis=True))
        r = self.request(2,mode="public-consent",title="Fictieve tweede aanvraag",description="Fictieve tweede tekst")
        self.outbox.submit(r)
        self.outbox.dispatch_one(provider,True)
        data = dict(action="request-plan",id=r["id"],actor="19",release="a"*40,authorize_analysis=True,authorize_source_analysis=True)
        seq = self.outbox.request_plan(data)["plan_seq"]
        build.propose = lambda *a: ("ready","docs/example.md","Fictieve instructie.","Voorstel.")
        self.assertEqual(build.run_plan(self.outbox,provider,broker.now,False,"fixture",broker.valid_scope,broker.valid_instruction),"plan-attention")
        self.assertEqual(build.run_plan(self.outbox,provider,broker.now,True,"fixture",broker.valid_scope,broker.valid_instruction),"idle")
        with self.assertRaises(ValueError):
            self.outbox.approve_plan(dict(action="approve-plan",id=r["id"],actor="19",release="a"*40,plan_seq=seq,authorize_sdk=True))
        seq = self.outbox.request_plan(data | {"release":"b"*40})["plan_seq"]
        self.assertEqual(build.run_plan(self.outbox,provider,broker.now,True,"fixture",broker.valid_scope,broker.valid_instruction),"plan-ready")
        self.outbox.review(dict(action="review",id=r["id"],actor="19",release="b"*40,decision="rejected",notes="Andere beoordeling.",expected=0))
        with self.assertRaises(ValueError):
            self.outbox.approve_plan(dict(action="approve-plan",id=r["id"],actor="19",release="b"*40,plan_seq=seq,authorize_sdk=True))
        with self.outbox.db() as db:
            self.assertEqual(db.execute("SELECT COUNT(*) FROM builds").fetchone()[0],0)

    def test_ai_proposal_schema_and_exact_catalog(self):
        spec = importlib.util.spec_from_file_location("build", ROOT / "deployment/vps/codex/build.py")
        build = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(build)
        build.git = lambda *a: ("100644 blob a 128\tdocs/example.md\0"
                               "120000 blob b 10\tdocs/link.md\0"
                               "100644 blob c 70000\tdocs/huge.md\0"
                               "100644 blob d 10\toffice-independent/public/index.php\0")
        paths = build.eligible_paths(self.temp.name,broker.valid_scope)
        self.assertEqual(paths,["docs/example.md"])
        validate = lambda p: build.validate_proposal(json.dumps(p),paths,broker.valid_scope,broker.valid_instruction)
        plan = dict(scope=paths[0],instruction="Verbeter tekst.",explanation="Documentatie.")
        self.assertEqual(validate(plan),("ready",paths[0],"Verbeter tekst.","Documentatie."))
        self.assertEqual(validate(dict(scope=None,instruction=None,explanation="Meerdere bestanden."))[0],"needs-review")
        for changed in ({"scope":"docs/nonexistent.md"},{"scope":"docs/link.md"},{"scope":"docs/../secret.md"},
                        {"instruction":"@private"},{"instruction":" "},{"explanation":""},{"extra":"bad"},
                        {"scope":None}):
            with self.assertRaises(ValueError):
                validate(plan | changed)

    def test_bounded_source_search_and_consent(self):
        spec = importlib.util.spec_from_file_location("build", ROOT / "deployment/vps/codex/build.py")
        build = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(build)
        paths = ["docs/welcome.md", "docs/other.md", "office-independent/tests/WelcomeTest.php"]
        texts = {"docs/welcome.md": "Intro\nWelkom bij het portaal.\nEinde",
                 "docs/other.md": "Andere informatie"}
        build.source_excerpt = lambda directory, path, allowed, active: texts[path]
        task = {"title": "Welkom verbeteren", "description": "Welkom bij het portaal"}
        excerpts = build.rank_sources(self.temp.name, paths, task, lambda: True)
        self.assertEqual(excerpts[0]["path"], "docs/welcome.md")
        self.assertEqual(excerpts[0]["line"], 2)
        self.assertIn("Welkom bij het portaal", excerpts[0]["excerpt"])
        texts["docs/welcome.md"] = "x"*5000 + "\n" + "y"*5000 + "payment-balance" + "z"*5000
        result = build.rank_sources(self.temp.name, paths,
                    {"title":"payment-balance","description":""},lambda: True)
        self.assertIn("payment-balance",result[0]["excerpt"])
        self.assertLessEqual(len(result[0]["excerpt"]),1800)
        self.assertEqual(build.rank_sources(self.temp.name, paths,
                         {"title":"Onbekend","description":"Afwezig"},lambda: True), [])
        with self.assertRaises(ValueError):
            build.propose({}, "fixture", lambda: True, broker.valid_scope, broker.valid_instruction)
        with self.assertRaises(ValueError):
            build.rank_sources(self.temp.name, paths, task, lambda: False)

    def test_development_installer_invocation_boundary(self):
        installer = ROOT / "deployment/vps/companycontrol-development-install.sh"
        subprocess.run(["bash", "-n", str(installer)], check=True)
        for args, reason in (
            ([], "INVALID_MODE"),
            (["--apply", "a"*40, "wrong"], "CONFIRMATION_REQUIRED"),
            (["--plan", "not-a-sha"], "INVALID_RELEASE_SHA"),
            (["--verify", "a"*40, "extra"], "INVALID_ARGUMENTS"),
        ):
            result = subprocess.run(["bash", str(installer), *args], capture_output=True, text=True)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("BLOCKED="+reason, result.stderr)
        if os.geteuid() != 0:
            result = subprocess.run(["bash", str(installer), "--plan", "a"*40],
                                    capture_output=True, text=True)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("BLOCKED=ROOT_REQUIRED", result.stderr)

    def test_installer_credential_metadata_from_systemd(self):
        installer = ROOT / "deployment/vps/companycontrol-development-install.sh"
        parser = installer.read_text().split("# BEGIN CREDENTIAL_MAP_PARSER\n", 1)[1].split("# END CREDENTIAL_MAP_PARSER", 1)[0]
        prefix = "/etc/brebo-office-test-development/"
        github = prefix + "github-issues-token"
        sdk = prefix + "codex-api-key"
        def parse(data):
            return subprocess.run(["bash", "-c", parser + '\nparse_credential_map "$1" "$2"', "fixture", github, sdk],
                                  input=json.dumps(data), text=True, capture_output=True)
        for pairs, expected in (([["github-issues-token", github]], "absent"),
                                 ([["github-issues-token", github], ["codex-api-key", sdk]], "present"),
                                 ([["codex-api-key", sdk], ["github-issues-token", github]], "present")):
            result = parse({"type": "a(ss)", "data": pairs})
            self.assertEqual((result.returncode, result.stdout.strip()), (0, expected))
        for data in (
            {"type": "a(ss)", "data": []},
            {"type": "a(ss)", "data": [["other-github-issues-token", github]]},
            {"type": "a(ss)", "data": [["github-issues-token", github+"-wrong"]]},
            {"type": "a(ss)", "data": [["github-issues-token", github], ["codex-api-key", sdk+"-wrong"]]},
            {"type": "a(ss)", "data": [["github-issues-token", github], ["github-issues-token", github]]},
            {"type": "a(ss)", "data": ["github-issues-token:"+github]},
            {"type": "s", "data": "github-issues-token:"+github},
        ):
            result = parse(data)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("BLOCKED=", result.stderr)
            self.assertEqual(result.stdout, "")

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
        with contextlib.closing(sqlite3.connect(path)) as db, db:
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

    def test_controlled_build_chain(self):
        spec = importlib.util.spec_from_file_location("build", ROOT / "deployment/vps/codex/build.py")
        build = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(build)
        request = self.request(mode="public-consent")
        rid = request["id"]
        self.outbox.submit(request)
        self.outbox.dispatch_one(Provider("public"), True)
        provider = broker.GitHubProvider("fixture")
        provider.visibility = lambda: "public"
        head = "b" * 40
        result = {"status": "completed", "conclusion": "success", "head_sha": head}
        branch = {"repo": {"full_name": broker.REPO}, "sha": head, "ref": "feature/cc-" + rid}
        def read(path):
            if path == "/issues/42":
                return {"number": 42, "html_url": "https://github.com/" + broker.REPO + path,
                        "state": "open", "body": "Transportreferentie: CC-" + rid}
            if path == "/pulls/51":
                return dict(number=51, head=branch, base=dict(branch, ref="develop"),
                            merged=False, state="open", draft=False)
            self.assertEqual(path, "/actions/runs?head_sha=" + head + "&per_page=100")
            runs = [dict(result, event=event, head_branch=branch["ref"], head_repository=branch["repo"],
                         path=".github/workflows/" + name + ".yml")
                    for event in ("push", "pull_request") for name in (
                        "office-test-all-modules-auto", "office-test-source-gate", "office-deal-regression",
                        "crm-baseline-workflow", "crm-award-mariadb", "office-mail-provisioning-smoke",
                        "office-project-portfolio-attention-contract")]
            return dict(total_count=len(runs), workflow_runs=runs)
        provider.request = read
        base = "a"*40
        def run(action, key=None, public=True):
            build.operate(self.outbox, provider, broker.now, dict(action=action, id=rid,
                kind="improvement", feasible=True, scope="docs/example.md", base=base,
                instruction="Synthetic edit", authorize_sdk=True, pr=51), public, key)
        def view():
            return self.outbox.listing("19")["requests"][0]
        with self.assertRaises(ValueError):
            run("assess", public=False)
        with self.assertRaises(ValueError):
            run("start")
        run("assess")
        run("start")
        self.assertEqual(view()["phase"], "waiting")
        calls = []
        def synthetic(source, instruction, key, active):
            self.assertTrue(active())
            self.assertEqual(source, "Before")
            calls.append(instruction)
            return "After"
        build.generate = synthetic
        build.ENV = dict(os.environ, GIT_CONFIG_NOSYSTEM="1", GIT_CONFIG_GLOBAL=os.devnull)
        origin = pathlib.Path(self.temp.name).resolve() / "origin"
        (origin / "docs").mkdir(parents=True)
        (origin / "docs/example.md").write_text("Before")
        build.git(origin, "init", "-b", "develop")
        build.git(origin, "add", "docs/example.md")
        build.git(origin, "-c", "user.name=Test", "-c", "user.email=test@example.invalid", "commit", "-m", "fixture")
        build.REMOTE = origin.as_uri()
        base = build.git(origin, "rev-parse", "HEAD")
        with self.outbox.db() as db:
            db.execute("UPDATE builds SET base=?", (base,))
        run("start", "fixture")
        with self.assertRaises(ValueError):
            run("start", "fixture")
        self.assertEqual(calls, ["Synthetic edit"])
        workspace = self.path.parent / ("cc-" + rid)
        self.assertEqual(build.git(workspace, "branch", "--show-current"), branch["ref"])
        self.assertEqual(build.git(origin, "rev-parse", "HEAD"), base)
        self.assertEqual((workspace / "docs/example.md").read_text(), "After")
        head = branch["sha"] = result["head_sha"] = view()["head"]
        run("link")
        self.assertEqual(self.outbox.refresh_one(provider, True), "open")
        self.assertEqual(view()["ci"], "review")
        self.assertEqual(self.outbox.listing("20")["requests"], [])
        result["conclusion"] = "failure"
        self.outbox.refresh_build(provider, rid)
        self.assertEqual(view()["ci"], "failed")
        branch["sha"] = "c"*40
        self.outbox.refresh_build(provider, rid)
        self.assertEqual(view()["ci"], "unknown")
        run("stop")
        self.assertEqual(view()["phase"], "stopped")
        with self.assertRaises(ValueError):
            run("start", "fixture")
        with self.outbox.db() as db:
            db.execute("UPDATE requests SET external_id=2498")
        with self.assertRaises(ValueError):
            run("assess")


    def test_link_provider_does_not_lock_outbox_and_rechecks_state(self):
        spec = importlib.util.spec_from_file_location("build", ROOT / "deployment/vps/codex/build.py")
        build = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(build)
        request = self.request(mode="private")
        rid = request["id"]
        self.outbox.submit(request)
        provider = Provider()
        self.outbox.dispatch_one(provider)
        provider.issue_state = lambda number, request_id: "open"
        base = "a" * 40
        head = "b" * 40
        with self.outbox.db() as db:
            db.execute("INSERT INTO builds(id,issue,phase,scope,base,head,updated) VALUES (?,42,'built',?,?,?,?)",
                       (rid, "docs/example.md", base, head, broker.now()))
        data = dict(action="link", id=rid, pr=51)
        entered = threading.Event()
        release = threading.Event()
        errors = []

        def validate(task):
            self.assertEqual(task["head"], head)
            entered.set()
            if not release.wait(8):
                raise AssertionError("provider fixture timed out")

        provider.check_build = validate

        def link():
            try:
                build.operate(self.outbox, provider, broker.now, data)
            except Exception as exc:
                errors.append(exc)

        worker = threading.Thread(target=link, daemon=True)
        worker.start()
        try:
            self.assertTrue(entered.wait(5))
            # Both operations must complete while the provider remains blocked.
            self.assertEqual(self.outbox.submit(self.request(2, title="Andere opdracht", description="Andere fictieve omschrijving.", page_key="", kind="improvement", allow_duplicate=True))["state"], "local")
            build.operate(self.outbox, None, broker.now, dict(action="stop", id=rid))
        finally:
            release.set()
            worker.join(10)
        self.assertFalse(worker.is_alive())
        self.assertEqual(len(errors), 1)
        self.assertIsInstance(errors[0], ValueError)
        with self.outbox.db() as db:
            task = db.execute("SELECT phase,pr FROM builds WHERE id=?", (rid,)).fetchone()
            self.assertEqual(tuple(task), ("stopped", None))
            db.execute("UPDATE builds SET phase='built' WHERE id=?", (rid,))

        def change_head(task):
            with self.outbox.db() as db:
                db.execute("UPDATE builds SET head=? WHERE id=?", ("c" * 40, rid))

        provider.check_build = change_head
        with self.assertRaises(ValueError):
            build.operate(self.outbox, provider, broker.now, data)
        with self.outbox.db() as db:
            task = db.execute("SELECT phase,pr,head FROM builds WHERE id=?", (rid,)).fetchone()
            self.assertEqual(tuple(task), ("built", None, "c" * 40))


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


if __name__ == "__main__":
    unittest.main()
