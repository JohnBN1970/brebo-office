import base64
import hashlib
import hmac
import json
import struct
import tempfile
import unittest
import uuid
import sys
import socket
import threading
import time
import http.client
from pathlib import Path
from types import SimpleNamespace

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'local-services'))

from onsite_speech_engine import (
    CONTRACT, Handler, ModelRegistry, ReplayGuard, ThreadingUnixHTTPServer,
    decode_pcm_wav, normalized_transcript, transcript_reasons, valid_signature,
)


def wav_bytes(frames=3200, rate=16000, channels=1, bits=16):
    pcm = b"\x00\x00" * frames
    fmt = struct.pack("<IHHIIHH", 16, 1, channels, rate,
                      rate * channels * bits // 8, channels * bits // 8, bits)
    header = b"RIFF" + struct.pack("<I", 36 + len(pcm)) + b"WAVEfmt " + fmt
    header += b"data" + struct.pack("<I", len(pcm))
    return header + pcm


class FakeArray:
    def astype(self, _dtype):
        return self

    def __truediv__(self, _value):
        return self


class FakeNumpy:
    @staticmethod
    def frombuffer(_pcm, dtype=None):
        return FakeArray()


class FakeModel:
    def __init__(self, text, language="nl", probability=0.99):
        self.text = text
        self.language = language
        self.probability = probability

    def transcribe(self, _audio, **kwargs):
        self.options = kwargs
        return iter([SimpleNamespace(text=self.text)]), SimpleNamespace(
            language=self.language, language_probability=self.probability)


class LocalSpeechEngineTests(unittest.TestCase):

    def test_signed_unix_socket_request_and_replay_rejection(self):
        with tempfile.TemporaryDirectory() as temp:
            path = str(Path(temp) / "engine.sock")
            secret = b"s" * 32

            class Engine:
                def transcribe(self, _pcm):
                    return {
                        "status": "transcribed", "transcript": "Bună ziua",
                        "detected_language": "ro", "language_probability": 0.99,
                        "second_read": False, "secondary_transcript": None,
                        "secondary_language": None, "secondary_language_probability": None,
                        "review_required": False, "review_reasons": [],
                        "models": {"primary": "whisper-large-v3-turbo", "primary_sha256": "a" * 64,
                                   "secondary": None, "secondary_sha256": None},
                        "latency_ms": 10,
                    }

            server = ThreadingUnixHTTPServer(path, Handler)
            server.secret = secret
            server.engine = Engine()
            server.replay_guard = ReplayGuard()
            server.capacity = threading.BoundedSemaphore(4)
            thread = threading.Thread(target=server.serve_forever, daemon=True)
            thread.start()
            try:
                encoded = base64.b64encode(wav_bytes()).decode("ascii")
                body = json.dumps({"contract": CONTRACT, "audio_base64": encoded},
                                  separators=(",", ":")).encode()
                request_id = str(uuid.uuid4())
                timestamp = str(int(time.time()))
                canonical = "\n".join(("POST", "/v1/transcribe",
                                        hashlib.sha256(body).hexdigest(), timestamp, request_id))
                signature = hmac.new(secret, canonical.encode(), hashlib.sha256).hexdigest()

                def send(sig):
                    sock = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
                    sock.settimeout(3)
                    sock.connect(path)
                    headers = (
                        "POST /v1/transcribe HTTP/1.1\r\nHost: localhost\r\n"
                        "Content-Type: application/json\r\nConnection: close\r\n"
                        f"Content-Length: {len(body)}\r\n"
                        f"X-BREBO-Request-Id: {request_id}\r\n"
                        f"X-BREBO-Timestamp: {timestamp}\r\n"
                        f"X-BREBO-Signature: {sig}\r\n\r\n"
                    ).encode()
                    sock.sendall(headers + body)
                    response = http.client.HTTPResponse(sock)
                    response.begin()
                    payload = response.read()
                    status = response.status
                    response.close()
                    sock.close()
                    return status, json.loads(payload)

                status, result = send(signature)
                self.assertEqual(status, 200)
                self.assertEqual(result["request_id"], request_id)
                self.assertEqual(result["transcript"], "Bună ziua")
                status, result = send(signature)
                self.assertEqual(status, 409)
                self.assertEqual(result["code"], "replayed_request")
            finally:
                server.shutdown()
                server.server_close()
                thread.join(timeout=3)
                if Path(path).exists():
                    Path(path).unlink()

    def test_valid_pcm_wave(self):
        raw = wav_bytes()
        pcm = decode_pcm_wav(base64.b64encode(raw).decode())
        self.assertEqual(len(pcm), 6400)

    def test_rejects_wrong_sample_rate(self):
        encoded = base64.b64encode(wav_bytes(rate=8000)).decode()
        with self.assertRaises(ValueError):
            decode_pcm_wav(encoded)

    def test_rejects_too_short_audio(self):
        encoded = base64.b64encode(wav_bytes(frames=100)).decode()
        with self.assertRaises(ValueError):
            decode_pcm_wav(encoded)

    def test_signature_and_replay_guard(self):
        secret = b"x" * 32
        body = b'{"contract":"onsite-local-speech-v1","audio_base64":"abc"}'
        request_id = str(uuid.uuid4())
        timestamp = "1797667200"
        canonical = "\n".join(("POST", "/v1/transcribe",
                               hashlib.sha256(body).hexdigest(), timestamp, request_id))
        signature = hmac.new(secret, canonical.encode(), hashlib.sha256).hexdigest()
        self.assertTrue(valid_signature(secret, "POST", "/v1/transcribe", body,
                                        timestamp, request_id, signature, 1797667200))
        self.assertFalse(valid_signature(secret, "POST", "/v1/transcribe", body,
                                         timestamp, request_id, signature, 1797667501))
        guard = ReplayGuard(ttl_seconds=60)
        self.assertTrue(guard.use_once(request_id, 1797667200))
        self.assertFalse(guard.use_once(request_id, 1797667200))
        self.assertTrue(guard.use_once(request_id, 1797667261))

    def test_measurement_never_auto_clears(self):
        self.assertIn("numeric_content", transcript_reasons("Kozijn 1200 mm"))
        self.assertIn("construction_or_measurement_term", transcript_reasons("breedte van het kozijn"))
        self.assertEqual(normalized_transcript(" Rama   1200 MM "), "rama 1200 mm")

    def test_confident_general_speech_uses_turbo_only(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            turbo, large = root / "turbo", root / "large"
            turbo.mkdir()
            large.mkdir()
            (turbo / "model.bin").write_bytes(b"turbo")
            (large / "model.bin").write_bytes(b"large")
            loaded = []
            def loader(path, threads):
                loaded.append((path.name, threads))
                return FakeModel("Bună ziua", "ro", 0.99)
            engine = ModelRegistry(turbo, large, cpu_threads=3, model_loader=loader,
                                   numpy_module=FakeNumpy())
            result = engine.transcribe(b"\x00\x00" * 3200)
            self.assertEqual(result["status"], "transcribed")
            self.assertEqual(result["detected_language"], "ro")
            self.assertFalse(result["second_read"])
            self.assertEqual(loaded, [("turbo", 3)])

    def test_low_confidence_uses_large_and_agreement_can_resolve(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            turbo, large = root / "turbo", root / "large"
            turbo.mkdir()
            large.mkdir()
            (turbo / "model.bin").write_bytes(b"turbo")
            (large / "model.bin").write_bytes(b"large")
            def loader(path, _threads):
                return FakeModel("Bună ziua", "ro", 0.99 if path.name == "large" else 0.70)
            engine = ModelRegistry(turbo, large, model_loader=loader, numpy_module=FakeNumpy())
            result = engine.transcribe(b"\x00\x00" * 3200)
            self.assertEqual(result["status"], "transcribed")
            self.assertTrue(result["second_read"])

    def test_model_disagreement_requires_review(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            turbo, large = root / "turbo", root / "large"
            turbo.mkdir()
            large.mkdir()
            (turbo / "model.bin").write_bytes(b"turbo")
            (large / "model.bin").write_bytes(b"large")
            def loader(path, _threads):
                return FakeModel("Bună ziua" if path.name == "turbo" else "Salut", "ro", 0.70 if path.name == "turbo" else 0.99)
            engine = ModelRegistry(turbo, large, model_loader=loader, numpy_module=FakeNumpy())
            result = engine.transcribe(b"\x00\x00" * 3200)
            self.assertEqual(result["status"], "uncertain")
            self.assertIn("model_transcript_disagreement", result["review_reasons"])

    def test_non_numeric_construction_term_requires_second_read(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            turbo, large = root / "turbo", root / "large"
            turbo.mkdir()
            large.mkdir()
            (turbo / "model.bin").write_bytes(b"turbo")
            (large / "model.bin").write_bytes(b"large")
            def loader(path, _threads):
                return FakeModel("breedte van het kozijn", "nl", 0.99)
            engine = ModelRegistry(turbo, large, model_loader=loader, numpy_module=FakeNumpy())
            result = engine.transcribe(b"\x00\x00" * 3200)
            self.assertEqual(result["status"], "transcribed")
            self.assertTrue(result["second_read"])

    def test_measurement_requires_review_even_if_models_agree(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            turbo, large = root / "turbo", root / "large"
            turbo.mkdir()
            large.mkdir()
            (turbo / "model.bin").write_bytes(b"turbo")
            (large / "model.bin").write_bytes(b"large")
            def loader(path, _threads):
                return FakeModel("Lățime 1200 mm", "ro", 0.99)
            engine = ModelRegistry(turbo, large, model_loader=loader, numpy_module=FakeNumpy())
            result = engine.transcribe(b"\x00\x00" * 3200)
            self.assertEqual(result["status"], "uncertain")
            self.assertTrue(result["review_required"])
            self.assertTrue(result["second_read"])


if __name__ == "__main__":
    unittest.main()
