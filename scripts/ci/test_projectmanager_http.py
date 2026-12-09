"""Exercise the actual Office route on loopback with the disposable MySQL fixtures."""
from base64 import b64decode
from http.client import HTTPConnection
import json
import os
import uuid
import re
import shutil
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
    storage = Path(temp, "storage")
    storage.mkdir()
    env["OFFICE_DOCUMENT_STORAGE_ROOT"] = str(storage)
    browser_checks = Path(temp, "browser.js")
    browser_checks.write_text(r"""window.addEventListener('error', event => { document.querySelector('output').textContent = event.message; }, {once: true});
const checks = [
    ['Planning', 'Projectplanning in Office'],
    ['Offertecheck & advies', 'Offerte inlezen'],
    ['Aannemingsovereenkomst', 'Projectdocumenten openen'],
    ['Vergaderformulier', 'Bouwvergadering'],
    ['Communicatie', 'sjabloon'],
    ['Checklists', 'Checklist'],
    ['Restpunten', 'Restpunten'],
    ['Memo', 'Memo'],
    ['Rapporten', 'Rapporten'],
    ['Managementrapportage', 'GOTIK uit de laatste bouwvergadering'],
    ['Bouwdepot', 'Bouwdepot'],
    ['Oplevering', 'Oplevering'],
];
const buttonNamed = (name, root = document) => {
    const button = [...root.querySelectorAll('button')].find(item => item.textContent === name);
    if (!button) throw Error('Knop ontbreekt · ' + name);
    return button;
};
async function chooseFile(name, text) {
    const input = document.querySelector('#body input[type=file]');
    const selection = new DataTransfer();
    selection.items.add(new File([text], name, {type:'text/csv'}));
    input.files = selection.files;
    await input.onchange();
}
(async () => {
try {
    document.getElementById('openPM').click();
    for (const [tab, title] of checks) {
        const button = [...document.querySelectorAll('#nav button')].find(item => item.textContent === tab);
        if (!button) throw Error('Tab ontbreekt · ' + tab);
        button.click();
        if (!document.getElementById('body').textContent.includes(title)) throw Error('Weergave ontbreekt · ' + tab);
        if (tab === 'Communicatie' && !document.querySelector('#body fieldset')?.textContent.includes('contact@example.invalid')) {
            throw Error('Bestaande CRM-contactpersoon ontbreekt bij ontvangers');
        }
    }
    window.confirm = () => true;
    buttonNamed('Planning', document.getElementById('nav')).click();
    buttonNamed('Planning inladen').click();
    await chooseFile('Planning-FICTIEF.csv', 'Werkzaamheid;Start;Einde;Locatie\nWerk pakket A;01-03-2027;05-03-2027;Vleugel 1');
    buttonNamed('Gecontroleerde regels overnemen').click();
    if (planningState().versions.at(-1)?.tasks[0]?.values[0] !== 'Werk pakket A') throw Error('Planningimport niet opgeslagen');
    buttonNamed('Gantt-planning').click();
    if (!document.getElementById('body').textContent.includes('Werk pakket A')) throw Error('Gantt mist de geïmporteerde activiteit');

    buttonNamed('Offertecheck & advies', document.getElementById('nav')).click();
    await chooseFile('Aannemer-A-FICTIEF.csv', 'Kozijnen;1100,00');
    buttonNamed('Gecontroleerde posten opnemen').click();
    await chooseFile('Aannemer-B-FICTIEF.csv', 'Kozijnen;1250,00');
    buttonNamed('Gecontroleerde posten opnemen').click();
    if (document.querySelectorAll('.quoteMatrix tr:first-child th').length !== 3) throw Error('Offertes ontbreken naast elkaar');
    for (const select of document.querySelectorAll('.quoteMatrix select')) {
        select.value = select.options.length > 4 ? '8' : 'Goedgekeurd';
        select.dispatchEvent(new Event('change'));
    }
    if (!document.getElementById('body').textContent.includes('8,0 / 10')) throw Error('Offertecijfer ontbreekt');

    buttonNamed('Memo', document.getElementById('nav')).click();
    const memo = document.querySelector('#body article');
    buttonNamed('Bewerken', memo).click();
    memo.querySelector('input').value = 'Gewijzigde fictieve memo';
    buttonNamed('Wijzigingen opslaan', memo).click();
    if (!loadDocs().some(item => item.title === 'Gewijzigde fictieve memo')) throw Error('Memo wijziging ontbreekt');
    buttonNamed('Archiveren', document.querySelector('#body article')).click();
    if (loadDocs().some(item => item.title === 'Gewijzigde fictieve memo')) throw Error('Memo archiveren ontbreekt');

    const result = document.querySelector('output');
    if (!result.textContent) result.textContent = 'PROJECTMANAGER_BROWSER_PASS';
} catch (error) {
    document.querySelector('output').textContent = error.message;
}
})();
""")
    router.write_text("""<?php
$_SERVER['HTTPS']='on';
if (isset($_GET['browser_fixture']) && !isset($_GET['api'])) {
    $fixture = 'projectmanager-ci-fictional-session-1';
    $_COOKIE['office_test_session'] = $fixture;
    setcookie('office_test_session', $fixture, ['path'=>'/office-test/', 'secure'=>true, 'httponly'=>true]);
    ob_start(static function (string $html): string {
        if (!preg_match('/<script nonce="([^"]+)">/', $html, $matches)) return $html;
        return str_replace('</html>', '<output></output><script nonce="'.$matches[1].'">'
            .file_get_contents(BROWSER_SCRIPT_PATH).'</script></html>', $html);
    });
}
require ROUTE_PATH;
"""
                      .replace("ROUTE_PATH", json.dumps(str(ROUTE)))
                      .replace("BROWSER_SCRIPT_PATH", json.dumps(str(browser_checks))))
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
            fixture_key = "http-fixture-" + uuid.uuid4().hex
            data = {"type": "memo", "key": fixture_key, "title": "Fictieve memo", "payload": {"value": 1}, "revision": 0}
            assert request(1, data=data)[0] == 403, "CSRF token is required"
            assert request(2, data=data, token=api["csrf"])[0] == 403, "Reader cannot write"
            assert request(1, data=data, token=api["csrf"])[0] == 200, "Manager can write"
            assert request(1, data=data, token=api["csrf"])[0] == 409, "Stale revision"
            assert any(row["record_key"] == fixture_key for row in json.loads(request(1)[1])["records"])
            assert "contact@example.invalid" not in request(2, query={})[1], "CRM contact policy"
            status, body = request(1, query={})
            assert status == 200 and "Fictief project 1" in body and "renderOfficeProjectmanager" in body

            image = b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZcAAAAASUVORK5CYII=")
            boundary = "projectmanager-ci-form"
            payload = (f'--{boundary}\r\nContent-Disposition: form-data; name="photo"; filename="fixture.png"\r\n'
                       f'Content-Type: image/png\r\n\r\n').encode() + image + f"\r\n--{boundary}--\r\n".encode()
            conn = HTTPConnection("127.0.0.1", port, timeout=5)
            route = "/office-test/projecten/projectmanager?id=1"
            cookie = "office_test_session=projectmanager-ci-fictional-session-1; office_pm_csrf=" + api["csrf"]
            conn.request("POST", route + "&api=1&type=photo_upload", payload, {
                "Content-Type": "multipart/form-data; boundary=" + boundary, "Cookie": cookie, "X-CSRF-Token": api["csrf"]})
            response = conn.getresponse()
            body = response.read()
            assert response.status == 200, body
            document = json.loads(body)["documentId"]
            conn.request("GET", route + f"&document={document}&inline=1", headers={"Cookie": cookie})
            response = conn.getresponse()
            assert response.status == 200 and response.getheader("Content-Type") == "image/png" and response.read() == image
            conn.close()
            assert request(4, query={"document": document})[0] == 404, "Project photo scope"
            print("PROJECTMANAGER_DOCUMENT_HTTP=PASS")

            browser = shutil.which("google-chrome") or shutil.which("chromium")
            assert browser, "Central browser test requires Chromium"
            command = [browser, "--headless", "--disable-gpu", "--dump-dom", "--virtual-time-budget=10000", "--user-data-dir=" + temp + "/chrome",
                       f"http://127.0.0.1:{port}/office-test/projecten/projectmanager?id=1&browser_fixture=1"]
            if os.getuid() == 0:
                command.insert(1, "--no-sandbox")
            result = subprocess.run(command, capture_output=True, text=True, timeout=60, check=True)
            match = re.search(r"<output[^>]*>([^<]*)</output>", result.stdout)
            assert match and match[1] == "PROJECTMANAGER_BROWSER_PASS", match[1] if match else result.stderr[-1000:]
            print("PROJECTMANAGER_BROWSER_CONTRACT=PASS")
        finally:
            process.terminate()
            process.wait(timeout=5)
print("PROJECTMANAGER_HTTP_CONTRACT=PASS")
