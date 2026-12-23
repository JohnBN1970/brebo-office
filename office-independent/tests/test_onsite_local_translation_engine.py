import hashlib
import hmac
import json
import os
import socket
import secrets
import tempfile
import time
import unittest
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "local-services"))

from onsite_translation_engine import (
    RequestServer, measurement_signature, number_signature, negation_signature, negations_preserved, enforce_input_length, enforce_output_length, TranslationLengthError
)


class FakeTranslator:
    model_hash = "a" * 64
    model_source = {"revision": "b" * 40}

    def __init__(self, output="raam 1200 mm"):
        self.output = output

    def translate(self, text, target):
        return self.output


class LocalTranslationServiceTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.secret_path = Path(self.temp.name) / "secret"
        self.secret = secrets.token_hex(32).encode('ascii')
        self.secret_path.write_bytes(self.secret)
        os.chmod(self.secret_path, 0o600)
        self.server = RequestServer(
            str(Path(self.temp.name) / "engine.sock"),
            str(self.secret_path), FakeTranslator()
        )

    def tearDown(self):
        self.temp.cleanup()

    def request(self, text="okno 1200 mm", target="nl", nonce=None, source=None):
        timestamp = int(time.time())
        nonce = nonce or os.urandom(16).hex()
        payload = f"{timestamp}\n{nonce}\n{source or chr(0)}\n{target}\n{text}".encode()
        return {
            "timestamp": timestamp,
            "nonce": nonce,
            "target_language": target,
            "source_language": source,
            "source_text": text,
            "signature": hmac.new(self.secret, payload, hashlib.sha256).hexdigest(),
        }

    def test_auth_accepts_valid_request(self):
        self.server._auth(self.request())

    def test_auth_accepts_explicit_source_language(self):
        self.server._auth(self.request(source="pl"))

    def test_source_language_is_bound_to_signature(self):
        request = self.request(source="pl")
        request["source_language"] = "uk"
        with self.assertRaises(PermissionError):
            self.server._auth(request)

    def test_auth_rejects_replayed_nonce(self):
        request = self.request()
        self.server._auth(request)
        with self.assertRaises(PermissionError):
            self.server._auth(request)

    def test_auth_rejects_modified_text(self):
        request = self.request()
        request["source_text"] = "attacker text"
        with self.assertRaises(PermissionError):
            self.server._auth(request)

    def test_auth_rejects_stale_timestamp(self):
        request = self.request()
        request["timestamp"] -= 600
        with self.assertRaises(ValueError):
            self.server._auth(request)

    def test_auth_rejects_unknown_language(self):
        with self.assertRaises(ValueError):
            self.server._auth(self.request(target="xx"))

    def test_auth_rejects_oversized_text(self):
        with self.assertRaises(ValueError):
            self.server._auth(self.request(text="x" * 12001))

    def test_number_and_unit_signatures_preserve_area_and_dimensions(self):
        self.assertEqual(number_signature("1200 m²"), ["1200"])
        self.assertEqual(number_signature("1200 m2"), ["1200"])
        self.assertEqual(measurement_signature("3 square meters"), [("3", "m2")])
        self.assertNotEqual(
            measurement_signature("1200 mm"),
            measurement_signature("1200 cm")
        )

    def test_runtime_accepts_the_same_spelled_out_measurements_as_benchmark(self):
        for text, expected in (("1200 milimetre", [("1200", "mm")]),
                               ("12 santimetre", [("12", "cm")]),
                               ("3 square meters", [("3", "m2")])):
            self.assertEqual(measurement_signature(text), expected)
        self.assertNotEqual(measurement_signature("1200 milimetre"),
                            measurement_signature("1200 santimetre"))

    def test_translation_length_limits_reject_possible_truncation(self):
        enforce_input_length([0] * 512)
        with self.assertRaisesRegex(TranslationLengthError, "input_token_limit"):
            enforce_input_length([0] * 513)
        enforce_output_length(["x"] * 254)
        for size in (255, 256):
            with self.assertRaisesRegex(TranslationLengthError, "output_token_limit"):
                enforce_output_length(["x"] * size)

    def test_compound_number_words_fail_closed_instead_of_partial_normalization(self):
        self.assertNotEqual(
            number_signature("Install twenty one panels.", "en"),
            number_signature("Monteer 20 panelen.", "nl")
        )
        self.assertTrue(
            negations_preserved(
                "Żadna część nie pasuje. Nie montować.",
                "Geen onderdeel past. Monteren.",
                "pl", "nl"
            ) is False
        )
        self.assertNotEqual(
            number_signature("Install twenty-one panels.", "en"),
            number_signature("Monteer 20 panelen.", "nl")
        )

    def test_number_words_and_decades_are_language_aware(self):
        self.assertEqual(number_signature("tien agenten", "nl"), ["10"])
        self.assertEqual(number_signature("10 agentów", "pl"), ["10"])
        self.assertEqual(number_signature("dziewiętnastu policjantów", "pl"), ["19"])
        self.assertEqual(number_signature("19 agenten", "nl"), ["19"])
        self.assertEqual(number_signature("anilor 1960", "ro"), ["decade:1960s"])
        self.assertEqual(number_signature("jaren 60", "nl"), ["decade:1960s"])
        self.assertEqual(number_signature("během dvacátých let", "cs"), ["decade:1920s"])
        self.assertEqual(number_signature("jaren 20 van de vorige eeuw", "nl"), ["decade:1920s"])

    def test_negation_preservation_is_language_aware(self):
        self.assertEqual(negation_signature("niet plaatsen", "nl"), ["not"])
        self.assertTrue(negations_preserved("niemand kan een leugen herkennen", "nikt nie może rozpoznać kłamstwa", "nl", "pl"))
        self.assertTrue(negations_preserved("niemand kan een leugen herkennen", "ніхто не може розпізнати брехню", "nl", "uk"))
        self.assertTrue(negations_preserved("niemand kan een leugen herkennen", "nimeni nu poate recunoaște o minciună", "nl", "ro"))
        self.assertTrue(negations_preserved("niemand kan een leugen herkennen", "no one can recognize a lie", "nl", "en"))
        self.assertTrue(negations_preserved("do not install", "niet plaatsen", "en", "nl"))
        self.assertTrue(negations_preserved("nie montować", "niet monteren", "pl", "nl"))
        self.assertFalse(negations_preserved("nie montować", "monteren", "pl", "nl"))
        self.assertTrue(negations_preserved("install now", "nu plaatsen", "en", "nl"))
        self.assertFalse(negations_preserved("nu monta", "monteren", "ro", "nl"))
        self.assertFalse(negations_preserved("nie montować", "niet monteren", None, "nl"))

    def test_lexically_valid_but_semantically_wrong_output_never_auto_approves(self):
        # Reproduces the VPS false positive: "ten panels" becomes "10 types".
        self.server.translator = FakeTranslator("Включає 10 видів.")
        client, server_conn = socket.socketpair()
        try:
            request = self.request(
                text="De levering omvat tien panelen.",
                target="uk",
                source="nl",
            )
            client.sendall(json.dumps(request, ensure_ascii=False).encode("utf-8") + b"\n")
            client.shutdown(socket.SHUT_WR)
            self.assertTrue(self.server.capacity.acquire(blocking=False))
            self.server._handle(server_conn)
            response = json.loads(client.recv(8192).decode("utf-8"))
            self.assertEqual(response["translated_text"], "Включає 10 видів.")
            self.assertTrue(response["numbers_preserved"])
            self.assertTrue(response["measurements_preserved"])
            self.assertEqual(response["status"], "uncertain")
            self.assertTrue(response["human_review_required"])
            self.assertIn("semantic_review_required", response["review_reasons"])
        finally:
            client.close()

    def test_runtime_uses_source_and_target_languages_for_number_guard(self):
        client, server_conn = socket.socketpair()
        try:
            request = self.request(text="dziesięć paneli", target="nl", source="pl")
            client.sendall(json.dumps(request).encode("utf-8") + b"\n")
            client.shutdown(socket.SHUT_WR)
            self.assertTrue(self.server.capacity.acquire(blocking=False))
            self.server._handle(server_conn)
            response = json.loads(client.recv(8192).decode("utf-8"))
            self.assertFalse(response["numbers_preserved"])
            self.assertEqual(response["status"], "uncertain")
            self.assertTrue(response["human_review_required"])
        finally:
            client.close()

    def test_private_secret_file_is_required(self):
        os.chmod(self.secret_path, 0o644)
        with self.assertRaises(RuntimeError):
            RequestServer(str(Path(self.temp.name) / "other.sock"),
                          str(self.secret_path), FakeTranslator())


if __name__ == "__main__":
    unittest.main()
