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
NUMBER_TOKEN = r"[+\-−]?(?:\d{1,3}(?:[ .,'’\u00a0\u202f]\d{3})+|\d+)(?:[.,]\d+)?"
NUMBER_RE = re.compile(rf"(?<!\d){NUMBER_TOKEN}(?!\d)")
AREA_EXPONENT = re.compile(r"(?i)(?:(?<=\d)|(?<!\w))(?:mm|мм|cm|см|m|м)2(?!\w)")
UNITS = [
    ("mm2", r"mm(?:²|2)|мм(?:²|2)|square\s+millimeters?|square\s+millimetres?|millimeters?\s*(?:square|squared)|millimetres?\s*(?:square|squared)"),
    ("cm2", r"cm(?:²|2)|см(?:²|2)|square\s+centimeters?|square\s+centimetres?|centimeters?\s*(?:square|squared)|centimetres?\s*(?:square|squared)"),
    ("m2", r"m(?:²|2)|м(?:²|2)|square\s+meters?|square\s+metres?|meters?\s*(?:square|squared)|metres?\s*(?:square|squared)"),
    ("mm", r"mm|мм|millimeters?|millimetres?|milimetr(?:y|ů|ów|ow)?|milimetro(?:s)?|milímetros?|milimetri|міліметр\w*|миллиметр\w*"),
    ("cm", r"cm|см|centimeters?|centimetres?|centymetr(?:y|ů|ów|ow)?|centimetro(?:s)?|centímetros?|centimetri|сантиметр\w*"),
    ("m", r"m|м|meters?|metres?|metr(?:y|ů|ów|ow)?|met(?:er|ers|re|res|ro|ros)|метр\w*|метри|metri"),
    ("kg", r"kg|кг|kilograms?|kilogram(?:y|ów|ow)?|кілограми|килограмм\w*"),
    ("g", r"g|г|grams?|gram(?:y|ów|ow)?|gramos?"),
    ("l", r"l|л|lit(?:er|ers|re|res)|litro(?:s)?|litry|літр\w*"),
    ("%", r"%|percent(?:age)?|procent(?:y|ów|ow)?|відсот\w*|процент\w*"),
]
UNIT_RE = re.compile(
    rf"(?<!\d)(?P<number>{NUMBER_TOKEN})\s*(?P<unit>" +
    "|".join(f"(?:{pattern})" for _, pattern in UNITS) + r")(?![\w])", re.I
)


def number_signature(text):
    normalized = AREA_EXPONENT.sub(lambda m: m.group()[:-1], text)
    return [re.sub(r"[ \u00a0\u202f]", "", m.group()) for m in NUMBER_RE.finditer(normalized)]


def measurement_signature(text):
    result = []
    for match in UNIT_RE.finditer(text):
        unit = match.group("unit").casefold()
        for canonical, pattern in UNITS:
            if re.fullmatch(pattern, unit, re.I):
                result.append((re.sub(r"[ \u00a0\u202f]", "", match.group("number")), canonical))
                break
    return result


def read_secret(path):
    info = os.stat(path, follow_symlinks=False)
    if (not stat.S_ISREG(info.st_mode) or info.st_gid != os.getgid()
            or info.st_uid not in (0, os.getuid()) or info.st_mode & 0o027):
        raise RuntimeError("HMAC secret must be root/service-owned, group-readable only by the OnSite language group")
    secret = Path(path).read_bytes().strip()
    if len(secret) < 32:
        raise RuntimeError("HMAC secret must contain at least 32 bytes")
    return secret


# Lexical guard only: it flags missing/changed negation markers; it does not
# establish semantic equivalence, grammatical scope, or construction safety.
NEGATION_WORDS = {
    "en": {"not": "not", "no": "none", "never": "never", "without": "without"},
    "nl": {"niet": "not", "geen": "none", "nooit": "never", "zonder": "without"},
    "pl": {"nie": "not", "żaden": "none", "żadna": "none", "żadne": "none", "nigdy": "never", "bez": "without"},
    "uk": {"не": "not", "ні": "not", "жоден": "none", "жодна": "none", "ніколи": "never", "без": "without"},
    "cs": {"ne": "not", "žádný": "none", "žádná": "none", "nikdy": "never", "bez": "without"},
    "ro": {"nu": "not", "niciun": "none", "nicio": "none", "niciodată": "never", "fără": "without"},
    "tr": {"değil": "not", "yok": "none", "asla": "never", "olmadan": "without"},
}


def negation_signature(text, language):
    words = NEGATION_WORDS[language]
    return [words[word] for word in re.findall(r"\b\w+\b", text.casefold()) if word in words]


def negations_preserved(source, translated, source_language, target_language):
    target = negation_signature(translated, target_language)
    if source_language is None:
        # Without a known source language, possible negation needs review;
        # never infer its meaning solely from an ambiguous multilingual token.
        return not target and not any(negation_signature(source, lang) for lang in NEGATION_WORDS)
    return negation_signature(source, source_language) == target

MAX_INPUT_TOKENS = 512
MAX_OUTPUT_TOKENS = 256


class TranslationLengthError(ValueError):
    pass


def enforce_input_length(tokens):
    if len(tokens) > MAX_INPUT_TOKENS:
        raise TranslationLengthError("input_token_limit")


def enforce_output_length(tokens):
    # The decoder may omit its end token from the returned hypothesis.
    # Near the limit, fail conservatively rather than publish partial text.
    if len(tokens) >= MAX_OUTPUT_TOKENS - 1:
        raise TranslationLengthError("output_token_limit")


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
            numbers_ok = number_signature(source) == number_signature(translated)
            measures_ok = measurement_signature(source) == measurement_signature(translated)
            negations_ok = negations_preserved(source, translated, request.get("source_language"), request["target_language"])
            status = "translated" if numbers_ok and measures_ok and negations_ok else "uncertain"
            self._send(conn, {
                "status": status, "translated_text": translated,
                "source_language": request.get("source_language"),
                "target_language": request["target_language"],
                "numbers_preserved": numbers_ok, "measurements_preserved": measures_ok,
                "negations_preserved": negations_ok,
                "human_review_required": not (numbers_ok and measures_ok and negations_ok),
                "review_reasons": [reason for failed, reason in ((not numbers_ok, "number_mismatch"), (not measures_ok, "measurement_mismatch"), (not negations_ok, "negation_mismatch")) if failed],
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
