#!/usr/bin/env python3
"""One-shot synthetic-only smoke client for the private OnSite speech socket."""
import base64
import hashlib
import hmac
import http.client
import json
import os
import socket
import sys
import time
import uuid
from pathlib import Path

from onsite_speech_engine import CONTRACT, REQUEST_PATH, decode_pcm_wav, valid_signature


def main():
    if len(sys.argv) != 3:
        raise SystemExit("Usage: onsite_speech_socket_smoke.py SYNTHETIC_DATA_DIR WAV_NAME")
    data_dir = Path(sys.argv[1]).resolve(strict=True)
    name = sys.argv[2]
    manifest = json.loads((data_dir / "manifest.json").read_text(encoding="utf-8"))
    rows = [row for row in manifest if row.get("file") == name and row.get("synthetic") is True]
    if len(rows) != 1 or Path(name).name != name or not name.endswith(".wav"):
        raise SystemExit("Only a manifest-listed synthetic WAV is accepted")
    audio_path = (data_dir / name).resolve(strict=True)
    if audio_path.parent != data_dir:
        raise SystemExit("Invalid fixture path")
    raw = audio_path.read_bytes()
    if hashlib.sha256(raw).hexdigest() != rows[0].get("sha256"):
        raise SystemExit("Synthetic fixture checksum mismatch")
    encoded = base64.b64encode(raw).decode("ascii")
    decode_pcm_wav(encoded)

    secret_text = os.environ.get("ONSITE_LOCAL_SPEECH_HMAC_SECRET", "")
    if len(secret_text) != 64 or any(c not in "0123456789abcdef" for c in secret_text):
        raise SystemExit("Local speech HMAC secret is not configured")
    secret = bytes.fromhex(secret_text)
    request_id = str(uuid.uuid4())
    timestamp = str(int(time.time()))
    body = json.dumps({"contract": CONTRACT, "audio_base64": encoded},
                      ensure_ascii=False, separators=(",", ":")).encode("utf-8")
    canonical = "\n".join(("POST", REQUEST_PATH, hashlib.sha256(body).hexdigest(),
                           timestamp, request_id))
    signature = hmac.new(secret, canonical.encode("utf-8"), hashlib.sha256).hexdigest()

    sock = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
    sock.settimeout(90)
    try:
        sock.connect("/run/brebo-office-test-onsite-speech/engine.sock")
        headers = (
            f"POST {REQUEST_PATH} HTTP/1.1\r\n"
            "Host: localhost\r\n"
            "Content-Type: application/json\r\n"
            "Connection: close\r\n"
            f"Content-Length: {len(body)}\r\n"
            f"X-BREBO-Request-Id: {request_id}\r\n"
            f"X-BREBO-Timestamp: {timestamp}\r\n"
            f"X-BREBO-Signature: {signature}\r\n\r\n"
        ).encode("ascii")
        sock.sendall(headers + body)
        response = http.client.HTTPResponse(sock)
        response.begin()
        payload = response.read(65536)
        if response.status != 200:
            raise SystemExit(f"LOCAL_SMOKE_HTTP={response.status} BODY={payload.decode('utf-8', 'replace')}")
        result = json.loads(payload.decode("utf-8"))
        if result.get("request_id") != request_id or result.get("contract") != CONTRACT:
            raise SystemExit("Local speech response contract mismatch")
        # Synthetic transcript is printed for manual quality review; no employee
        # recording is accepted by this utility.
        print(json.dumps(result, ensure_ascii=False, indent=2))
    finally:
        sock.close()


if __name__ == "__main__":
    main()
