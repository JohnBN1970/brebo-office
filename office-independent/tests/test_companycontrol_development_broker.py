import importlib.util
import json
import os
import socket
import socketserver
import threading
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

    def test_public_deny_by_default(self):
        self.outbox.submit(self.request(1, "private"))
        self.outbox.submit(self.request(2, "public-consent"))
        p = Provider("public")
        self.assertEqual(self.outbox.dispatch_one(p, True), "blocked")
        self.assertEqual(self.outbox.dispatch_one(p, False), "blocked")
        self.assertEqual(p.calls, [])
        self.assertTrue(all(r["state"] == "blocked" for r in self.outbox.listing("19")["requests"]))

    def test_explicit_delivery_and_no_actor_metadata(self):
        self.outbox.submit(self.request(1, "private"))
        self.outbox.submit(self.request(2, "public-consent"))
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
        self.outbox.submit(self.request(2, "private"))
        self.outbox.submit(self.request(3, "private"))
        self.assertIsNotNone(self.outbox.claim())
        self.assertIsNone(self.outbox.claim())
        self.assertEqual(broker.Outbox(self.path).dispatch_one(p), "idle")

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
