"""Exercise the actual Office route on loopback with the disposable MySQL fixtures."""
from http.client import HTTPConnection
import json
import os
from pathlib import Path
import socket
import subprocess
import tempfile
import time
from urllib.parse import urlencode

ROUTE = Path("office-independent/public/office-projectmanager.php").resolve()
with socket.socket() as listener:
    listener.bind(("127.0.0.1", 0))
    port = listener.getsockname()[1]

env = dict(os.environ, OFFICE_BASE_PATH="/office-test",
           OFFICE_TEST_PROJECTMANAGER_ENABLED="enabled",
           OFFICE_NATIVE_PROJECTS_ENABLED="enabled",
           OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED="enabled",
           OFFICE_MAIL_OUTBOUND_ENABLED="disabled",
           OFFICE_MAIL_TRANSPORT_ENABLED="disabled",
           OFFICE_PUBLIC_HOST=f"127.0.0.1:{port}",
           OFFICE_INTAKE_PDO_DSN=os.environ["PROJECTMANAGER_TEST_DSN"],
           OFFICE_INTAKE_DB_USER=os.environ["PROJECTMANAGER_TEST_USER"],
           OFFICE_INTAKE_DB_PASSWORD=os.environ["PROJECTMANAGER_TEST_PASSWORD"])

with tempfile.TemporaryDirectory() as temp:
    router = Path(temp, "router.php")
    router.write_text("<?php $_SERVER['HTTPS']='on'; require " + json.dumps(str(ROUTE)) + ";")
    with Path(temp, "server.log").open("w+") as log:
        process = subprocess.Popen(["php", "-S", f"127.0.0.1:{port}", str(router)],
                                   env=env, stdout=log, stderr=log)
        try:
            for _ in range(50):
                try:
                    with socket.create_connection(("127.0.0.1", port), timeout=1):
                        break
                except ConnectionRefusedError:
                    time.sleep(.1)
            else:
                raise RuntimeError("Fixture server did not start")

            def request(operator=None, query=None, data=None, token=None):
                query = query if query is not None else {"api": 1, "type": "memo"}
                headers = {}
                if operator:
                    headers["Cookie"] = f"office_test_session=projectmanager-ci-fictional-session-{operator}"
                if token:
                    headers["Cookie"] += f"; office_pm_csrf={token}"
                    headers["X-CSRF-Token"] = token
                if data is not None:
                    headers["Content-Type"] = "application/json"
                conn = HTTPConnection("127.0.0.1", port, timeout=5)
                conn.request("GET" if data is None else "POST",
                             "/office-test/projecten/projectmanager?" + urlencode({"id": 1, **query}),
                             None if data is None else json.dumps(data), headers)
                response = conn.getresponse()
                body = response.read().decode()
                conn.close()
                return response.status, body

            assert request()[0] == 302, "Anonymous sessions must sign in"
            assert request(4)[0] == 404, "Other projects must not be visible"
            assert request(2, query={"api": 1, "type": "contractor_term"})[0] == 403, "Separate Finance read grant"
            status, body = request(2)
            assert status == 200 and not json.loads(body)["canManage"], "Reader access"
            status, body = request(1)
            assert status == 200, body
            api = json.loads(body)
            assert api["project"]["title"] == "Fictief project 1" and api["canManage"]
            data = {"type": "memo", "key": "http-fixture", "title": "Fictieve memo", "payload": {"value": 1}, "revision": 0}
            assert request(1, data=data)[0] == 403, "CSRF token is required"
            assert request(2, data=data, token=api["csrf"])[0] == 403, "Reader cannot write"
            assert request(1, data=data, token=api["csrf"])[0] == 200, "Manager can write"
            assert request(1, data=data, token=api["csrf"])[0] == 409, "Stale revision"
            assert any(row["record_key"] == "http-fixture" for row in json.loads(request(1)[1])["records"])
            status, body = request(1, query={})
            assert status == 200 and "Fictief project 1" in body and "renderOfficeProjectmanager" in body
        finally:
            process.terminate()
            process.wait(timeout=5)
print("PROJECTMANAGER_HTTP_CONTRACT=PASS")
