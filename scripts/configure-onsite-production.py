#!/usr/bin/env python3
"""Fail-closed, read-only gate for both existing OnSite production build routes."""
import argparse
import json
import os
from pathlib import Path
import plistlib
import re
import subprocess
from urllib.error import HTTPError, URLError
from urllib.request import HTTPRedirectHandler, Request, build_opener

ROOT = Path(__file__).resolve().parents[1]
PRODUCTION_BASE = "https://office.brebobv.nl"
PLIST = ROOT / "ios/CrewPOC/Resources/Info.plist"


def validate_config(env):
    base = env.get("ONSITE_PRODUCTION_API_BASE_URL")
    sha = env.get("ONSITE_PRODUCTION_RELEASE_SHA", "")
    tag = env.get("ONSITE_PRODUCTION_RELEASE_TAG", "")
    if base != PRODUCTION_BASE:
        raise ValueError("production_base_not_approved")
    if not re.fullmatch(r"[a-f0-9]{40}", sha):
        raise ValueError("release_sha_required")
    if not re.fullmatch(r"release-[A-Za-z0-9][A-Za-z0-9._-]{0,79}", tag):
        raise ValueError("release_tag_required")
    if env.get("ONSITE_PRODUCTION_RUNTIME_VERIFIED") != "RELEASE-PRODUCTION":
        raise ValueError("production_runtime_approval_required")
    return base, sha, tag


def verify_checkout(sha, tag):
    def git(*args):
        return subprocess.check_output(
            ["git", "-C", str(ROOT), *args], text=True, stderr=subprocess.DEVNULL
        ).strip()
    if git("rev-parse", "HEAD") != sha or git("rev-parse", "--verify", "refs/tags/" + tag + "^{commit}") != sha:
        raise ValueError("release_checkout_mismatch")


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def read_response(base, path):
    opener = build_opener(NoRedirect())
    request = Request(base + path, headers={"Accept": "*/*", "User-Agent": "BREBO-OnSite-release-preflight/1"})
    try:
        response = opener.open(request, timeout=15)
    except HTTPError as error:
        response = error
    with response:
        return response.status, response.read(65537)


def verify_http(base):
    # No activation token, device token, cookies, POST, redirect or real data.
    for endpoint in ("bootstrap", "reports", "work-packages"):
        status, body = read_response(base, "/api/onsite/v1/" + endpoint)
        if status != 401 or len(body) > 65536:
            raise ValueError(endpoint + "_not_ready")
        if json.loads(body) != {"ok": False, "error": "device_not_linked"}:
            raise ValueError(endpoint + "_contract_mismatch")
    status, body = read_response(base, "/inzet/onsite/activatie-uitgeven")
    if (status != 200 or len(body) > 65536 or b">OnSite<" not in body and b"BREBO OnSite" not in body
            or b"office-test" in body.lower()):
        raise ValueError("production_invitation_not_ready")
    # These are unauthenticated probes only; the operator's separate runtime
    # approval must cover schema, canonical identity, flags, ACL and pilot.


def configure_ios(path, base):
    if base != PRODUCTION_BASE:
        raise ValueError("production_base_not_approved")
    data = plistlib.loads(path.read_bytes())
    if (data.get("CFBundleDisplayName") != "OnSite"
            or data.get("OnSiteEnvironment") not in (None, "production")
            or data.get("OnSiteAPIBaseURL") not in ("https://sboffice.brebobv.nl", PRODUCTION_BASE)):
        raise ValueError("unexpected_generated_onsite_plist")
    data["OnSiteAPIBaseURL"] = base
    data["OnSiteEnvironment"] = "production"
    path.write_bytes(plistlib.dumps(data))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--ios", action="store_true", help="also configure generated production iOS plist")
    args = parser.parse_args()
    try:
        base, sha, tag = validate_config(os.environ)
        verify_checkout(sha, tag)
        verify_http(base)
        if args.ios:
            configure_ios(PLIST, base)
    except (ValueError, OSError, URLError, subprocess.CalledProcessError) as error:
        # Never print a response body or an environment value.
        code = str(error) if type(error) is ValueError and re.fullmatch(r"[a-z0-9_]+", str(error)) else "preflight_error"
        print("ONSITE_PRODUCTION_PREFLIGHT=BLOCKED:" + code)
        return 2
    print("ONSITE_PRODUCTION_PREFLIGHT=PASS_READ_ONLY")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
