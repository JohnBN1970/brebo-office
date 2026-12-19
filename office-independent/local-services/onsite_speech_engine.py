#!/usr/bin/env python3
"""Private Unix-socket OnSite Whisper service.

No TCP listener, cloud API, audio persistence, prompt correction or transcript
logging. The PHP worker authenticates each request with a separate HMAC key.
"""
from __future__ import annotations

import argparse
import base64
import binascii
import hashlib
import hmac
import http.server
import json
import logging
import math
import os
import re
import socket
import socketserver
import stat
import struct
import threading
import time
import unicodedata
import uuid
from pathlib import Path

MAX_BODY_BYTES = 1_300_000
MAX_AUDIO_BYTES = 960_044
MAX_AUDIO_FRAMES = 480_000
MIN_AUDIO_FRAMES = 3_200
REQUEST_PATH = "/v1/transcribe"
CONTRACT = "onsite-local-speech-v1"
LANGUAGES = {"nl", "pl", "uk", "cs", "ro", "tr", "en"}
MEASUREMENT_TERMS = re.compile(
    r"(?<!\w)(?:mm|cm|m|kg|m2|m3|millimet\w*|millimetr\w*|milimetr\w*|"
    r"milimet\w*|міліметр\w*|сантиметр\w*|centimet\w*|santimet\w*|"
    r"breedte|hoogte|lengte|maatvoering|width|height|length|"
    r"szerokoś\w*|wysokoś\w*|ширин\w*|висот\w*|šířk\w*|výšk\w*|"
    r"lățim\w*|înălțim\w*|genişli\w*|yüksekli\w*)(?!\w)", re.IGNORECASE
)


class RequestError(ValueError):
    def __init__(self, status: int, code: str):
        super().__init__(code)
        self.status = status
        self.code = code


def decode_pcm_wav(encoded: str) -> bytes:
    if not isinstance(encoded, str) or len(encoded) > 1_280_060 or len(encoded) % 4:
        raise RequestError(422, "invalid_audio")
    if not re.fullmatch(r"[A-Za-z0-9+/]+={0,2}", encoded):
        raise RequestError(422, "invalid_audio")
    try:
        raw = base64.b64decode(encoded, validate=True)
    except (ValueError, binascii.Error):
        raise RequestError(422, "invalid_audio") from None
    if base64.b64encode(raw).decode("ascii") != encoded or not 44 <= len(raw) <= MAX_AUDIO_BYTES:
        raise RequestError(422, "invalid_audio")
    if raw[:4] != b"RIFF" or raw[8:16] != b"WAVEfmt " or raw[36:40] != b"data":
        raise RequestError(422, "invalid_audio_format")
    try:
        riff_size = struct.unpack_from("<I", raw, 4)[0]
        fmt_size, audio_format, channels, rate, byte_rate, align, bits = struct.unpack_from("<IHHIIHH", raw, 16)
        data_size = struct.unpack_from("<I", raw, 40)[0]
    except struct.error:
        raise RequestError(422, "invalid_audio_format") from None
    if (riff_size != len(raw) - 8 or fmt_size != 16 or audio_format != 1 or
            channels != 1 or rate != 16000 or byte_rate != 32000 or
            align != 2 or bits != 16 or data_size != len(raw) - 44 or data_size % 2):
        raise RequestError(422, "invalid_audio_format")
    frames = data_size // 2
    if not MIN_AUDIO_FRAMES <= frames <= MAX_AUDIO_FRAMES:
        raise RequestError(422, "audio_duration_out_of_range")
    return raw[44:]


def transcript_reasons(text: str) -> list[str]:
    reasons = []
    if not text.strip():
        reasons.append("empty_transcript")
    if any(char.isnumeric() for char in text):
        reasons.append("numeric_content")
    if MEASUREMENT_TERMS.search(text):
        reasons.append("construction_or_measurement_term")
    return reasons


def normalized_transcript(text: str) -> str:
    return " ".join(unicodedata.normalize("NFC", text).casefold().split())


def model_file_sha256(model_dir: Path) -> str:
    path = model_dir / "model.bin"
    if not path.is_file():
        raise RuntimeError("local_model_file_missing")
    digest = hashlib.sha256()
    with path.open("rb") as stream:
        for chunk in iter(lambda: stream.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


class ModelRegistry:
    def __init__(self, turbo_path: Path, large_path: Path | None,
                 cpu_threads: int = 3, confidence_threshold: float = 0.95,
                 model_loader=None, numpy_module=None):
        if not 1 <= cpu_threads <= 3 or not 0.5 <= confidence_threshold <= 1:
            raise ValueError("invalid_model_runtime_settings")
        self.turbo_path = turbo_path
        self.large_path = large_path
        self.cpu_threads = cpu_threads
        self.confidence_threshold = confidence_threshold
        self.model_loader = model_loader
        self.numpy_module = numpy_module
        self._inference_lock = threading.Lock()
        self._large_load_lock = threading.Lock()
        self._large_model = None
        self._large_hash = None
        self.turbo_hash = model_file_sha256(turbo_path)
        self._turbo_model = self._load(turbo_path, cpu_threads)

    def _load(self, path: Path, threads: int):
        if self.model_loader is not None:
            return self.model_loader(path, threads)
        from faster_whisper import WhisperModel
        for required in ("model.bin", "config.json", "tokenizer.json"):
            if not (path / required).is_file():
                raise RuntimeError("local_model_file_missing")
        return WhisperModel(str(path), device="cpu", compute_type="int8",
                            cpu_threads=threads, num_workers=1, local_files_only=True)

    def _numpy(self):
        if self.numpy_module is None:
            import numpy
            self.numpy_module = numpy
        return self.numpy_module

    def _large(self):
        if (self.large_path is None or not self.large_path.is_dir()
                or not (self.large_path / "model.bin").is_file()):
            return None
        if self._large_model is None:
            with self._large_load_lock:
                if self._large_model is None:
                    self._large_hash = model_file_sha256(self.large_path)
                    self._large_model = self._load(self.large_path, max(1, self.cpu_threads // 2))
        return self._large_model

    def _transcribe(self, model, pcm: bytes, beam_size: int):
        np = self._numpy()
        audio = np.frombuffer(pcm, dtype="<i2").astype("float32") / 32768.0
        segments, info = model.transcribe(
            audio, beam_size=beam_size, temperature=0, language=None,
            task="transcribe", condition_on_previous_text=False
        )
        text = "".join(segment.text for segment in segments).strip()
        language = (getattr(info, "language", None) or "und").split("-", 1)[0].lower()
        probability = getattr(info, "language_probability", 0.0)
        if not isinstance(probability, (int, float)) or not math.isfinite(probability):
            probability = 0.0
        probability = min(1.0, max(0.0, float(probability)))
        return {"text": text[:4000], "language": language if language in LANGUAGES else "und",
                "language_probability": probability}

    def transcribe(self, pcm: bytes) -> dict:
        started = time.monotonic()
        with self._inference_lock:
            primary = self._transcribe(self._turbo_model, pcm, 1)
            reasons = transcript_reasons(primary["text"])
            if primary["language"] not in LANGUAGES:
                reasons.append("unsupported_language")
            need_second = bool(reasons) or primary["language_probability"] < self.confidence_threshold
            secondary = None
            if need_second:
                try:
                    model = self._large()
                    if model is not None:
                        secondary = self._transcribe(model, pcm, 5)
                except Exception:
                    # Keep the primary transcript as a reviewable proposal.
                    # A failed second pass must never promote it to trusted text.
                    secondary = None
                if secondary is None:
                    reasons.append("second_model_unavailable")
                else:
                    if secondary["language"] != primary["language"]:
                        reasons.append("model_language_disagreement")
                    if normalized_transcript(secondary["text"]) != normalized_transcript(primary["text"]):
                        reasons.append("model_transcript_disagreement")
                    if secondary["language_probability"] < self.confidence_threshold:
                        reasons.append("second_model_low_language_confidence")
                    if not any(reason in reasons for reason in (
                        "numeric_content", "empty_transcript", "unsupported_language",
                        "model_language_disagreement", "model_transcript_disagreement",
                        "second_model_low_language_confidence"
                    )):
                        # A construction term without a number can proceed only
                        # when the independent model agrees; it remains a proposal
                        # subject to the existing human-review workflow.
                        reasons = [reason for reason in reasons
                                   if reason != "construction_or_measurement_term"]
            # A second model may expose a disagreement, but it may never
            # silently correct or approve a spoken measurement.
            if transcript_reasons(primary["text"]):
                reasons.extend(x for x in transcript_reasons(primary["text"]) if x not in reasons)
            unresolved = bool(reasons)
            return {
                "status": "uncertain" if unresolved else "transcribed",
                "transcript": primary["text"],
                "detected_language": primary["language"],
                "language_probability": primary["language_probability"],
                "second_read": secondary is not None,
                "secondary_transcript": secondary["text"] if secondary is not None else None,
                "secondary_language": secondary["language"] if secondary is not None else None,
                "secondary_language_probability": secondary["language_probability"] if secondary is not None else None,
                "review_required": unresolved,
                "review_reasons": sorted(set(reasons)),
                "models": {
                    "primary": "whisper-large-v3-turbo",
                    "primary_sha256": self.turbo_hash,
                    "secondary": "whisper-large-v3" if secondary is not None else None,
                    "secondary_sha256": self._large_hash if secondary is not None else None,
                },
                "latency_ms": round((time.monotonic() - started) * 1000),
            }


class ReplayGuard:
    def __init__(self, ttl_seconds: int = 600, maximum: int = 4096):
        self.ttl_seconds = ttl_seconds
        self.maximum = maximum
        self._seen: dict[str, int] = {}
        self._lock = threading.Lock()

    def use_once(self, request_id: str, now: int) -> bool:
        with self._lock:
            self._seen = {key: expiry for key, expiry in self._seen.items() if expiry >= now}
            if request_id in self._seen or len(self._seen) >= self.maximum:
                return False
            self._seen[request_id] = now + self.ttl_seconds
            return True


def valid_signature(secret: bytes, method: str, path: str, body: bytes,
                    timestamp: str, request_id: str, signature: str, now: int) -> bool:
    try:
        parsed = uuid.UUID(request_id)
    except (ValueError, AttributeError):
        return False
    if parsed.version != 4 or str(parsed) != request_id:
        return False
    if not timestamp.isdigit() or not 9 <= len(timestamp) <= 11:
        return False
    if abs(now - int(timestamp)) > 300 or not re.fullmatch(r"[a-f0-9]{64}", signature):
        return False
    canonical = "\n".join((method, path, hashlib.sha256(body).hexdigest(), timestamp, request_id))
    expected = hmac.new(secret, canonical.encode("utf-8"), hashlib.sha256).hexdigest()
    return hmac.compare_digest(expected, signature)


class ThreadingUnixHTTPServer(socketserver.ThreadingMixIn, socketserver.UnixStreamServer):
    address_family = socket.AF_UNIX
    daemon_threads = True
    allow_reuse_address = True


class Handler(http.server.BaseHTTPRequestHandler):
    server_version = "OnSiteLocalSpeech/1"
    sys_version = ""

    def log_message(self, _format, *_args):
        return

    def _respond(self, status: int, payload: dict):
        data = json.dumps(payload, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Cache-Control", "no-store, private")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_POST(self):
        if self.path != REQUEST_PATH:
            self._respond(404, {"status": "error", "code": "not_found"})
            return
        if self.headers.get("Content-Type", "").split(";", 1)[0].strip().lower() != "application/json":
            self._respond(415, {"status": "error", "code": "unsupported_media_type"})
            return
        if self.headers.get("Transfer-Encoding") is not None:
            self._respond(400, {"status": "error", "code": "invalid_content_length"})
            return
        try:
            length = int(self.headers.get("Content-Length", ""))
        except ValueError:
            self._respond(411, {"status": "error", "code": "content_length_required"})
            return
        if not 1 <= length <= MAX_BODY_BYTES:
            self._respond(413, {"status": "error", "code": "payload_too_large"})
            return
        body = self.rfile.read(length)
        if len(body) != length:
            self._respond(400, {"status": "error", "code": "incomplete_body"})
            return

        request_id = self.headers.get("X-BREBO-Request-Id", "")
        timestamp = self.headers.get("X-BREBO-Timestamp", "")
        signature = self.headers.get("X-BREBO-Signature", "")
        if not valid_signature(self.server.secret, "POST", REQUEST_PATH, body,
                               timestamp, request_id, signature, int(time.time())):
            self._respond(401, {"status": "error", "code": "invalid_signature"})
            return
        if not self.server.replay_guard.use_once(request_id, int(time.time())):
            self._respond(409, {"status": "error", "code": "replayed_request"})
            return
        try:
            request = json.loads(body.decode("utf-8"))
            if (not isinstance(request, dict) or set(request) - {"contract", "audio_base64"} or
                    request.get("contract") != CONTRACT or not isinstance(request.get("audio_base64"), str)):
                raise RequestError(422, "invalid_request")
            pcm = decode_pcm_wav(request["audio_base64"])
        except RequestError as error:
            self._respond(error.status, {"status": "error", "code": error.code, "request_id": request_id})
            return
        except (UnicodeDecodeError, json.JSONDecodeError):
            self._respond(400, {"status": "error", "code": "invalid_json", "request_id": request_id})
            return

        if not self.server.capacity.acquire(blocking=False):
            self._respond(429, {"status": "error", "code": "local_queue_full", "request_id": request_id})
            return
        started = time.monotonic()
        try:
            result = self.server.engine.transcribe(pcm)
            result.update({"contract": CONTRACT, "request_id": request_id})
            self._respond(200, result)
            logging.info("request_id=%s status=%s latency_ms=%s",
                         request_id, result["status"], result["latency_ms"])
        except Exception:
            self._respond(503, {"status": "error", "code": "local_inference_unavailable",
                                "request_id": request_id})
            logging.error("request_id=%s status=inference_unavailable elapsed_ms=%s",
                          request_id, round((time.monotonic() - started) * 1000))
        finally:
            self.server.capacity.release()


def serve(socket_path: Path, engine: ModelRegistry, secret: bytes, queue_size: int = 4):
    if not 1 <= queue_size <= 16:
        raise ValueError("invalid_queue_size")
    socket_path.parent.mkdir(parents=True, exist_ok=True)
    if socket_path.exists():
        if not stat.S_ISSOCK(socket_path.stat().st_mode):
            raise RuntimeError("socket_path_exists_and_is_not_socket")
        socket_path.unlink()
    server = ThreadingUnixHTTPServer(str(socket_path), Handler)
    os.chmod(socket_path, 0o660)
    server.secret = secret
    server.engine = engine
    server.replay_guard = ReplayGuard()
    server.capacity = threading.BoundedSemaphore(queue_size)
    try:
        server.serve_forever(poll_interval=0.5)
    finally:
        server.server_close()
        try:
            socket_path.unlink()
        except FileNotFoundError:
            pass


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--socket", type=Path, default=Path("/run/brebo-office-test-onsite-speech/engine.sock"))
    parser.add_argument("--turbo-model", type=Path, default=Path(os.environ.get("ONSITE_LOCAL_SPEECH_TURBO_MODEL", "/var/lib/brebo/office-test-onsite-speech/models/turbo")))
    parser.add_argument("--large-model", type=Path, default=Path(os.environ.get("ONSITE_LOCAL_SPEECH_LARGE_MODEL", "/var/lib/brebo/office-test-onsite-speech/models/large-v3")))
    args = parser.parse_args()
    secret_text = os.environ.get("ONSITE_LOCAL_SPEECH_HMAC_SECRET", "")
    if not re.fullmatch(r"[a-f0-9]{64}", secret_text):
        raise SystemExit("ONSITE_LOCAL_SPEECH_HMAC_SECRET is not configured")
    threads = int(os.environ.get("ONSITE_LOCAL_SPEECH_CPU_THREADS", "3"))
    threshold = float(os.environ.get("ONSITE_LOCAL_SPEECH_LANGUAGE_THRESHOLD", "0.95"))
    queue_size = int(os.environ.get("ONSITE_LOCAL_SPEECH_QUEUE_SIZE", "4"))
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    engine = ModelRegistry(args.turbo_model, args.large_model, threads, threshold)
    serve(args.socket, engine, bytes.fromhex(secret_text), queue_size)


if __name__ == "__main__":
    main()
