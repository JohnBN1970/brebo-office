#!/usr/bin/env python3
"""Private, offline MADLAD translation service for BREBO OnSite.

The model and tokenizer are loaded once at startup. Runtime accepts only a
local Unix socket, requires timestamped HMAC requests, bounds concurrency and
payloads, and never logs source or translated text.
"""
import argparse
import hashlib
import hmac
import json
import os
import re
import secrets
import signal
import socket
import stat
import threading
import time
from collections import OrderedDict
from pathlib import Path
from concurrent.futures import ThreadPoolExecutor

LANGUAGES = {"nl", "pl", "uk", "cs", "ro", "tr", "en"}
MAX_REQUEST = 32768
MAX_RESPONSE = 32768
MAX_TEXT = 12000
MAX_CLOCK_SKEW = 60
NONCE_TTL = 300
MAX_NONCES = 10000
MAX_WORKERS = 2
from onsite_translation_preservation import (
    number_signature, measurement_signature, negation_signature, negations_preserved,
    MAX_INPUT_TOKENS, MAX_OUTPUT_TOKENS, TranslationLengthError,
    enforce_input_length, enforce_output_length,
)


def read_secret(path):
    info = os.stat(path, follow_symlinks=False)
    if (not stat.S_ISREG(info.st_mode) or info.st_gid != os.getgid()
            or info.st_uid not in (0, os.getuid()) or info.st_mode & 0o027):
        raise RuntimeError("HMAC secret must be root/service-owned, group-readable only by the OnSite language group")
    secret = Path(path).read_bytes().strip()
    if len(secret) < 32:
        raise RuntimeError("HMAC secret must contain at least 32 bytes")
    return secret


class LocalTranslator:
    def __init__(self, model_dir, threads):
        model = Path(model_dir).resolve(strict=True)
        for name in ("config.json", "model.bin", "spiece.model", "model-source.json"):
            if not (model / name).is_file():
                raise RuntimeError(f"Local MADLAD model file missing: {name}")
        os.environ["HF_HUB_OFFLINE"] = "1"
        os.environ["TRANSFORMERS_OFFLINE"] = "1"
        os.environ["HF_HUB_DISABLE_TELEMETRY"] = "1"
        from transformers import T5Tokenizer
        import ctranslate2
        self.tokenizer = T5Tokenizer.from_pretrained(str(model), local_files_only=True)
        self.translator = ctranslate2.Translator(
            str(model), device="cpu", compute_type="int8_float32",
            inter_threads=1, intra_threads=threads, max_queued_batches=1)
        self.model_source = json.loads((model / "model-source.json").read_text(encoding="utf-8"))
        self.model_hash = self._hash_model(model)

    @staticmethod
    def _hash_model(model):
        digest = hashlib.sha256()
        for path in sorted(model.glob("*.bin")):
            digest.update(path.name.encode())
            with path.open("rb") as stream:
                for chunk in iter(lambda: stream.read(1024 * 1024), b""):
                    digest.update(chunk)
        return digest.hexdigest()

    def translate(self, text, target):
        prompt = f"<2{target}> {text}"
        ids = self.tokenizer.encode(prompt, add_special_tokens=True)
        enforce_input_length(ids)
        tokens = self.tokenizer.convert_ids_to_tokens(ids)
        result = self.translator.translate_batch(
            [tokens], beam_size=2, max_input_length=MAX_INPUT_TOKENS,
            max_decoding_length=MAX_OUTPUT_TOKENS)[0]
        enforce_output_length(result.hypotheses[0])
        output_ids = self.tokenizer.convert_tokens_to_ids(result.hypotheses[0])
        return self.tokenizer.decode(output_ids, skip_special_tokens=True).strip()


class RequestServer:
    def __init__(self, socket_path, secret_path, translator):
        self.socket_path = Path(socket_path)
        self.secret = read_secret(secret_path)
        self.translator = translator
        self.nonces = OrderedDict()
        self.nonce_lock = threading.Lock()
        self.capacity = threading.BoundedSemaphore(MAX_WORKERS)
        self.stop = threading.Event()

    def _auth(self, request):
        timestamp = request.get("timestamp")
        nonce = request.get("nonce")
        source = request.get("source_language")
        target = request.get("target_language")
        text = request.get("source_text")
        signature = request.get("signature")
        if (not isinstance(timestamp, int) or abs(int(time.time()) - timestamp) > MAX_CLOCK_SKEW
                or not isinstance(nonce, str) or not re.fullmatch(r"[a-f0-9]{32}", nonce)
                or (source is not None and source not in LANGUAGES)
                or target not in LANGUAGES or not isinstance(text, str)
                or not text.strip() or len(text) > MAX_TEXT
                or not isinstance(signature, str) or not re.fullmatch(r"[a-f0-9]{64}", signature)):
            raise ValueError("invalid_request")
        payload = f"{timestamp}\n{nonce}\n{source or chr(0)}\n{target}\n{text}".encode()
        expected = hmac.new(self.secret, payload, hashlib.sha256).hexdigest()
        if not hmac.compare_digest(signature, expected):
            raise PermissionError("authentication_failed")
        now = int(time.time())
        with self.nonce_lock:
            for old, seen in list(self.nonces.items()):
                if now - seen > NONCE_TTL:
                    self.nonces.pop(old, None)
            if nonce in self.nonces:
                raise PermissionError("replay_rejected")
            if len(self.nonces) >= MAX_NONCES:
                raise RuntimeError("nonce_capacity")
            self.nonces[nonce] = now

    def _handle(self, conn):
        # The accept loop acquires one bounded-capacity slot before submitting.
        slot_acquired = True
        conn.settimeout(35)
        try:
            data = bytearray()
            while b"\n" not in data and len(data) <= MAX_REQUEST:
                part = conn.recv(min(4096, MAX_REQUEST + 1 - len(data)))
                if not part:
                    break
                data.extend(part)
            if len(data) > MAX_REQUEST or b"\n" not in data:
                raise ValueError("request_too_large_or_incomplete")
            request = json.loads(bytes(data).split(b"\n", 1)[0].decode("utf-8"))
            if not isinstance(request, dict):
                raise ValueError("invalid_request")
            self._auth(request)
            translated = self.translator.translate(request["source_text"], request["target_language"])
            source = request["source_text"]
            numbers_ok = number_signature(source, request.get("source_language")) == number_signature(translated, request["target_language"])
            measures_ok = measurement_signature(source) == measurement_signature(translated)
            negations_ok = negations_preserved(source, translated, request.get("source_language"), request["target_language"])
            # Lexical preservation is not semantic equivalence. The live
            # benchmark has demonstrated fluent but materially wrong outputs
            # (e.g. "ten panels" -> "10 types/sections") that pass numeric and
            # unit checks. Fail closed until a separately validated semantic
            # review/approval gate exists. Keep the candidate only in this
            # private socket response; the PHP client will not publish it.
            review_reasons = [
                reason for failed, reason in (
                    (not numbers_ok, "number_mismatch"),
                    (not measures_ok, "measurement_mismatch"),
                    (not negations_ok, "negation_mismatch"),
                ) if failed
            ]
            review_reasons.append("semantic_review_required")
            self._send(conn, {
                "status": "uncertain", "translated_text": translated,
                "source_language": request.get("source_language"),
                "target_language": request["target_language"],
                "numbers_preserved": numbers_ok, "measurements_preserved": measures_ok,
                "negations_preserved": negations_ok,
                "human_review_required": True,
                "review_reasons": review_reasons,
                "model_sha256": self.translator.model_hash,
                "model_revision": self.translator.model_source.get("revision"),
            })
        except PermissionError:
            self._send(conn, {"status": "uncertain", "human_review_required": True, "review_reasons": ["authentication_failed"]})
        except TranslationLengthError as error:
            self._send(conn, {"status": "uncertain", "human_review_required": True, "review_reasons": [str(error)]})
        except (ValueError, KeyError, json.JSONDecodeError, UnicodeDecodeError):
            self._send(conn, {"status": "uncertain", "human_review_required": True, "review_reasons": ["invalid_request"]})
        except Exception:
            # Never log payloads, exception text or model output.
            self._send(conn, {"status": "uncertain", "human_review_required": True, "review_reasons": ["local_translation_unavailable"]})
        finally:
            conn.close()
            if slot_acquired:
                self.capacity.release()

    @staticmethod
    def _send(conn, payload):
        raw = json.dumps(payload, ensure_ascii=False, separators=(",", ":")).encode() + b"\n"
        if len(raw) > MAX_RESPONSE:
            raw = b'{"status":"uncertain","human_review_required":true,"review_reasons":["response_too_large"]}\n'
        try:
            conn.sendall(raw)
        except OSError:
            pass

    def serve(self):
        self.socket_path.parent.mkdir(mode=0o750, parents=True, exist_ok=True)
        try:
            self.socket_path.unlink()
        except FileNotFoundError:
            pass
        server = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        server.bind(str(self.socket_path))
        os.chmod(self.socket_path, 0o660)
        server.listen(MAX_WORKERS)
        server.settimeout(1)
        pool = ThreadPoolExecutor(max_workers=MAX_WORKERS)
        try:
            while not self.stop.is_set():
                try:
                    conn, _ = server.accept()
                except socket.timeout:
                    continue
                if not self.capacity.acquire(blocking=False):
                    self._send(conn, {"status": "busy", "human_review_required": True,
                                      "review_reasons": ["local_translation_queue_full"]})
                    conn.close()
                    continue
                pool.submit(self._handle, conn)
        finally:
            server.close()
            pool.shutdown(wait=True, cancel_futures=True)
            try:
                self.socket_path.unlink()
            except FileNotFoundError:
                pass


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--model", required=True)
    parser.add_argument("--socket", required=True)
    parser.add_argument("--secret-file", required=True)
    parser.add_argument("--threads", type=int, default=2)
    args = parser.parse_args()
    if not 1 <= args.threads <= 4:
        raise SystemExit("threads must be 1..4")
    translator = LocalTranslator(args.model, args.threads)
    RequestServer(args.socket, args.secret_file, translator).serve()


if __name__ == "__main__":
    main()
