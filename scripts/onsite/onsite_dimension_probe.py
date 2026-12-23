"""Generate synthetic dimension probes with espeakng-loader 0.2.4 and ffmpeg.
Run with an unused output path. By default, no network requests are made.
For authorized paid tests only, set ONSITE_TEST_PREVIEW_ORIGIN and
BREBO_SHARED_SECRET in the test environment and add --paid-preview N.
Only freshly generated synthetic audio goes to the test endpoint.
The noise variant uses pink noise rather than a real site recording.
Use --only to resume named cases without replaying completed requests.
The reservation cap is in Worker units, not dollars or actual provider cost.
"""
import ctypes as c
import json
import hashlib
import subprocess
import wave
from pathlib import Path
import espeakng_loader as e

import argparse
import base64
import hmac
import http.client
import io
import os
import time
import uuid
from urllib.parse import urlsplit


def preview(data, target, origin, secret):
    path = "/v1/onsite/speech/preview"
    body = json.dumps(dict(contract="onsite-speech-v1", test_mode=True,
                           contains_real_data=False, target_language=target,
                           audio_base64=base64.b64encode(data).decode("ascii"))).encode()
    timestamp, request_id = str(int(time.time())), str(uuid.uuid4())
    canonical = "\n".join(["POST", path, hashlib.sha256(body).hexdigest(),
                           timestamp, request_id])
    signature = hmac.new(secret.encode(), canonical.encode(), "sha256").hexdigest()
    conn = http.client.HTTPSConnection(origin.hostname, timeout=100)
    try:
        conn.request("POST", path, body=body, headers={
            "Content-Type": "application/json", "X-BREBO-Request-Id": request_id,
            "X-BREBO-Timestamp": timestamp, "X-BREBO-Signature": "v1=" + signature})
        response = conn.getresponse()
        if response.status != 200:
            raise RuntimeError(f"Preview HTTP {response.status}, stopped without retry")
        result = json.loads(response.read(65536))
        if (result.get("contract") != "onsite-speech-v1" or result.get("request_id") != request_id
                or result.get("sent") is not False or result.get("stored") is not False
                or result.get("human_review_required") is not True):
            raise RuntimeError("Unexpected preview result")
        return result
    finally:
        conn.close()


parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("output", type=Path)
parser.add_argument("--paid-preview", type=int, default=0, choices=range(15),
                    help="Explicit maximum number of synthetic requests. Default offline.")
parser.add_argument("--only", nargs="+", metavar="WAV",
                    help="Explicit synthetic fixture names; order is preserved.")
parser.add_argument("--max-reserved-units", type=int, default=40000,
                    help="Maximum estimated Worker reservations including output overhead.")
args = parser.parse_args()
if not 1 <= args.max_reserved_units <= 40000:
    parser.error("Reservation cap must be between 1 and 40000 units")
if args.only and (len(set(args.only)) != len(args.only) or
                  any(name not in {f"{lang}-{variant}.wav"
                                  for lang in ("nl", "pl", "uk", "cs", "ro", "tr", "en")
                                  for variant in ("clean", "noise")}
                      for name in args.only)):
    parser.error("Use unique, known synthetic WAV names")
if args.only and args.paid_preview and args.paid_preview != len(args.only):
    parser.error("Paid request count must exactly match the named selection")
origin = urlsplit(os.getenv("ONSITE_TEST_PREVIEW_ORIGIN", ""))
secret = os.getenv("BREBO_SHARED_SECRET", "")
if args.paid_preview and (origin.scheme != "https" or not origin.hostname or
                          origin.netloc != origin.hostname or origin.path not in ("", "/")
                          or origin.query or origin.fragment or len(secret) < 24):
    parser.error("Configure a trusted HTTPS test origin and existing signing secret")

lines = {
    'nl':'Het kozijn is 1200 millimeter breed en 1250 millimeter hoog.',
    'pl':'Rama okienna ma 1200 milimetrów szerokości i 1250 milimetrów wysokości.',
    'uk':'Ширина віконної рами 1200 міліметрів, а висота 1250 міліметрів.',
    'cs':'Okenní rám je široký 1200 milimetrů a vysoký 1250 milimetrů.',
    'ro':'Tocul ferestrei are 1200 de milimetri lățime și 1250 de milimetri înălțime.',
    'tr':'Pencere kasasının genişliği 1200 milimetre, yüksekliği 1250 milimetre.',
    'en':'The window frame is 1200 millimetres wide and 1250 millimetres high.'
}
lib = c.CDLL(e.get_library_path())
rate = lib.espeak_Initialize(2, 0, str(Path(e.get_data_path()).parent).encode(), 0)
if rate <= 0:
    raise RuntimeError('No speech synthesizer')
parts = []


@c.CFUNCTYPE(c.c_int, c.c_void_p, c.c_int, c.c_void_p)
def store(ptr, length, events):
    if ptr and length:
        parts.append(c.string_at(ptr, 2 * length))
    return 0


lib.espeak_SetSynthCallback(store)
out = args.output
out.mkdir(parents=True, exist_ok=False)
probes = []
manifest = []
for lang, text in lines.items():
    if lib.espeak_SetVoiceByName(lang.encode()):
        raise RuntimeError(lang)
    parts.clear()
    raw = text.encode('utf8')
    if lib.espeak_Synth(raw, c.c_size_t(len(raw)+1), 0, 1, 0, 1, None, None):
        raise RuntimeError(lang)
    for variant, effect in [('clean', 'anull'), ('noise', 'anoisesrc=color=pink:amplitude=0.07:seed=17:r=16000[n];[0:a][n]amix=inputs=2:duration=first:normalize=0')]:
        pcm = subprocess.run(['ffmpeg','-v','error','-f','s16le','-ar',str(rate),'-ac','1','-i','pipe:0',
                              '-filter_complex',effect,'-ar','16000','-ac','1','-f','s16le','pipe:1'],
                             input=b''.join(parts), stdout=subprocess.PIPE, check=True).stdout
        name = f'{lang}-{variant}.wav'
        buf = io.BytesIO()
        with wave.open(buf, 'wb') as audio:
            audio.setparams((1,2,16000,0,'NONE','NONE'))
            audio.writeframes(pcm)
        data = buf.getvalue()
        (out/name).write_bytes(data)
        probes.append((name, data, "en" if lang == "nl" else "nl"))
        manifest.append(dict(file=name, language=lang, reference=text, samples=len(pcm)//2,
                             sha256=hashlib.sha256(data).hexdigest(),
                             synthetic=True, variant=variant))
(out/'manifest.json').write_text(json.dumps(manifest,ensure_ascii=False,indent=2))
probes.sort(key=lambda item: "noise" in item[0])
by_name = {item[0]: item for item in probes}
planned = [by_name[name] for name in args.only] if args.only else probes[:args.paid_preview]
selected = planned if args.paid_preview else []
# Current Worker reserves rounded audio seconds * 100 plus 2000 per request.
# This is a conservative test-series gate, not a balance check or currency cap.
reserved = sum(((len(data)-44+31999)//32000)*100 + 2000 for _, data, _ in planned)
if reserved > args.max_reserved_units:
    parser.error(f"Planned reservations {reserved} exceed cap {args.max_reserved_units}; no requests sent")
selected_names = {item[0] for item in planned}
(out / "selected-manifest.json").write_text(json.dumps(
    [item for item in manifest if item["file"] in selected_names],
    ensure_ascii=False, indent=2), encoding="utf-8")
print(f"{len(probes)} fixtures. Planned: {len(planned)}. Paid requests: {len(selected)}. "
      f"Estimated reserved units (including overhead): {reserved}", flush=True)
if selected:
    with (out / "predictions.jsonl").open("x", encoding="utf-8") as file:
        for name, data, target in selected:
            started = time.monotonic()
            result = preview(data, target, origin, secret)
            elapsed_ms = round((time.monotonic() - started) * 1000)
            languages = result.get("detected_languages", [])
            item = dict(file=name, language=languages[0] if len(languages)==1 else None,
                        transcript=result.get("source_text") or "", status=result["status"],
                        target=target, translation=result.get("translated_text"),
                        elapsed_ms=elapsed_ms, request_id=result["request_id"])
            print(json.dumps(item, ensure_ascii=False), file=file, flush=True)
