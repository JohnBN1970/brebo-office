#!/usr/bin/env python3
"""Exercise the actual invitation HTTP handler without a DB, secrets, or real invitations."""
import base64
import hashlib
import http.client
import re
import socket
import subprocess
import tempfile
import time
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
ENDPOINT = ROOT / "office-independent/public/office-onsite-invitation.php"
PAGE = ROOT / "office-independent/src/Inzet/OnSiteOfficeActivationPage.php"
HOST = "office-test.brebobv.nl"
TOKEN = "A" * 43
ROUTE = "/office-test/inzet/onsite/activatie-uitgeven"

def request(port, method="GET", headers=None, body=None):
    connection = http.client.HTTPConnection("127.0.0.1", port, timeout=5)
    try:
        connection.request(method, ROUTE, body=body, headers={"Host": HOST, **(headers or {})})
        response = connection.getresponse()
        return response.status, {k.lower(): v for k, v in response.getheaders()}, response.read().decode()
    finally:
        connection.close()

def main():
    with tempfile.TemporaryDirectory() as directory:
        fixture = Path(directory) / "router.php"
        fixture.write_text(
            "<?php\n"
            "putenv('OFFICE_BASE_PATH=' . ($_SERVER['HTTP_X_FIXTURE_BASE'] ?? '/office-test'));\n"
            "putenv('OFFICE_PUBLIC_HOST=office-test.brebobv.nl');\n"
            "putenv('OFFICE_ONSITE_ACTIVATION_ENABLED=' . ($_SERVER['HTTP_X_FIXTURE_ACTIVATION'] ?? 'enabled'));\n"
            "putenv('OFFICE_ONSITE_SCHEMA_VERIFIED=enabled');\n"
            "putenv('OFFICE_TEST_ONSITE_INVITATION_ISSUE_ENABLED=enabled');\n"
            "putenv('OFFICE_CRM_SESSION_MODE=enabled');\n"
            "putenv('OFFICE_TEST_ONSITE_INVITATION_CSRF_SECRET');\n"
            "putenv('OFFICE_INTAKE_PDO_DSN');\n"
            "$_SERVER['HTTPS'] = $_SERVER['HTTP_X_FIXTURE_HTTPS'] ?? 'on';\n"
            f"require {str(ENDPOINT)!r};\n"
        )
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        with tempfile.TemporaryFile() as logs:
            server = subprocess.Popen(
                ["php", "-S", f"127.0.0.1:{port}", str(fixture)],
                stdout=logs, stderr=logs,
            )
            try:
                for _ in range(100):
                    try:
                        with socket.create_connection(("127.0.0.1", port), timeout=.2):
                            break
                    except OSError:
                        time.sleep(.05)
                else:
                    raise RuntimeError("PHP fixture did not start")
                status, headers, body = request(port)
                assert status == 200 and 'id="open-onsite"' in body
                assert "window.location.hash" in body and "brebo-onsite://activate?token=" in body
                assert TOKEN not in body
                assert headers["cache-control"] == "no-store, private"
                assert headers["referrer-policy"] == "no-referrer"
                assert headers["x-frame-options"] == "DENY"
                script = re.search(r"<script>(.*?)</script>", body, re.S).group(1)
                digest = base64.b64encode(hashlib.sha256(script.encode()).digest()).decode()
                assert f"'sha256-{digest}'" in headers["content-security-policy"]
                assert "form-action 'self'" in headers["content-security-policy"]
                head_status, head_headers, head_body = request(port, "HEAD")
                assert head_status == 200 and head_body == ""
                assert head_headers["content-security-policy"] == headers["content-security-policy"]
                assert request(port, headers={"Host": "office.brebobv.nl"})[0] == 403
                assert request(port, headers={"X-Fixture-HTTPS": "off"})[0] == 403
                assert request(port, headers={"X-Fixture-Base": "/office"})[0] == 503
                assert request(port, headers={"X-Fixture-Activation": "disabled"})[0] == 503
                status, headers, _ = request(port, "PUT")
                assert status == 405 and headers["allow"] == "GET, HEAD, POST"
                assert request(port, "POST", {"Origin": "https://other.invalid"}, "")[0] == 403
                # A same-origin POST must still fail closed without real Office configuration.
                assert request(port, "POST", {"Origin": "https://" + HOST}, "")[0] == 403
            finally:
                server.terminate()
                server.wait(timeout=5)
    result = subprocess.run(
        ["php", "-r", f"require {str(PAGE)!r}; "
         + r"echo \Brebo\Office\Inzet\OnSiteOfficeActivationPage::issued("
         + f"['activation_token'=>'{TOKEN}','expires_at'=>'2099-01-01 00:00:00'],'{HOST}');"],
        check=True, capture_output=True, text=True,
    ).stdout
    assert f"https://{HOST}{ROUTE}#activation={TOKEN}" in result
    assert f"https://brebobv.nl{ROUTE}#activation=" not in result
    assert "https://wa.me/?text=" in result
    for router in ["office-independent/public/index.php", "office-independent/deployment/hostinger/office-test-index.php"]:
        source = (ROOT / router).read_text()
        assert f"'{ROUTE}' => 'office-onsite-invitation.php'" in source
        decoration = source.split("// Decorate HTML pages with the shared Office navigation", 1)[1]
        assert f"'{ROUTE}'" in decoration.split("OfficeNavigation::register", 1)[0]
    print("ONSITE_WHATSAPP_ACTIVATION_LANDING_HTTP_PASS")

if __name__ == "__main__":
    main()
