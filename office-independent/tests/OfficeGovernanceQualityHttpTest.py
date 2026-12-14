"""Real PHP HTTP quality/defect/photo/marker acceptance on a disposable MariaDB database."""
import base64
import hashlib
import html
import os
import re
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PHP = os.environ.get("GOVERNANCE_PHP", "php")
DSN = "mysql:host=127.0.0.1;port=3306;dbname=governance_quality_ci;charset=utf8mb4"
if (os.environ.get("GOVERNANCE_QUALITY_TEST_DSN"), os.environ.get("GOVERNANCE_QUALITY_TEST_USER"),
        os.environ.get("GOVERNANCE_QUALITY_TEST_PASSWORD")) != (DSN, "quality_ci", "quality_ci_fixture"):
    raise RuntimeError("DISPOSABLE_QUALITY_FIXTURE_REQUIRED")
FIXTURE = ROOT / "office-independent/tests/OfficeGovernanceQualityHttpFixture.php"
PATH = "/office-test/kwaliteit"
CONTEXT = "?project_id=10&building_id=100"
PNG = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0E0AAAAASUVORK5CYII=")
COUNT = 0


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def check(ok, label):
    global COUNT
    if not ok:
        raise AssertionError(label)
    COUNT += 1
    print("PASS " + label, flush=True)


def field(page, name):
    return html.unescape(re.search(r'name="' + re.escape(name) + r'" value="([^"]+)"', page).group(1))


subprocess.run([PHP, str(FIXTURE), "seed"], check=True)
with tempfile.TemporaryDirectory(prefix="office-quality-http-") as directory:
    tmp = Path(directory)
    storage = tmp / "private"
    storage.mkdir(mode=0o700)
    webroot = tmp / "web"
    webroot.mkdir()
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    host = f"127.0.0.1:{port}"
    env = dict(os.environ, OFFICE_BASE_PATH="/office-test", OFFICE_TEST_GOVERNANCE_ENABLED="enabled",
               OFFICE_TEST_GOVERNANCE_SCHEMA_VERIFIED="enabled", OFFICE_CRM_SESSION_MODE="enabled",
               OFFICE_TEST_GOVERNANCE_CSRF_SECRET="fixture-secret-"*3, OFFICE_PUBLIC_HOST=host,
               OFFICE_INTAKE_PDO_DSN=DSN, OFFICE_INTAKE_DB_USER="quality_ci",
               OFFICE_INTAKE_DB_PASSWORD="quality_ci_fixture", OFFICE_DOCUMENT_STORAGE_ROOT=str(storage),
               OFFICE_TEST_RESTPOINT_PHOTOS_SCHEMA_VERIFIED="enabled",
               OFFICE_TEST_RESTPOINT_MARKERS_SCHEMA_VERIFIED="enabled",
               OFFICE_TEST_RESTPOINT_PDF_ENABLED="disabled",
               OFFICE_TEST_BUILDING_DWELLINGS_SCHEMA_VERIFIED="enabled",
               OFFICE_TEST_BUILDING_DWELLING_ROOMS_SCHEMA_VERIFIED="enabled",
               OFFICE_TEST_STOCK_PROCUREMENT_CONTROL_ENABLED="disabled")
    router = tmp / "router.php"
    target = str(ROOT / "office-independent/public/office-governance.php").replace("'", "\\'")
    router.write_text("<?php $_SERVER['HTTPS']='on'; require '"+target+"';")
    opener = urllib.request.build_opener(NoRedirect())

    def request(path, actor=None, data=None, photo=None, origin=True):
        headers = {}
        if actor:
            headers["Cookie"] = "office_test_session=" + hashlib.sha256(actor.encode()).hexdigest()
        payload = None
        if data is not None:
            if origin:
                headers["Origin"] = "https://" + host
            if photo is None:
                payload = urllib.parse.urlencode(data).encode()
                headers["Content-Type"] = "application/x-www-form-urlencoded"
            else:
                boundary = "quality-fixture-boundary"
                parts = []
                for key, value in data.items():
                    parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode())
                parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="existing_photo"; filename="fixture.png"\r\nContent-Type: image/png\r\n\r\n'.encode() + photo + b"\r\n")
                parts.append(f"--{boundary}--\r\n".encode())
                payload = b"".join(parts)
                headers["Content-Type"] = "multipart/form-data; boundary=" + boundary
        req = urllib.request.Request("http://" + host + path, data=payload, headers=headers)
        try:
            response = opener.open(req, timeout=10)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            return response.status, response.read(), response.headers

    def page(path, actor):
        status, body, _ = request(path, actor)
        check(status == 200, f"authorized GET {path} as {actor}")
        return body.decode()

    def post(actor, data, expected, label, path=PATH, photo=None, origin=True):
        status, body, headers = request(path, actor, data, photo, origin)
        check(status == expected, f"{label} HTTP {status} expected {expected}")
        return headers.get("Location")

    def form(path, actor, **fields):
        content = page(path, actor)
        return dict(project_id="10", building_id="100", id=field(content,"id"),
                    revision=field(content,"revision"), command=field(content,"command"),
                    csrf=field(content,"csrf"), **fields)

    def workflow(kind, title, photos=False):
        values = dict(title=title, owner="101", due_date="2027-01-15", requirement="CI requirement",
                      observation="CI observation", remedy="", evidence="", inspection_finding_id="1",
                      blocks_release="1", status="open", record_kind=kind)
        if photos:
            values.update(dwelling_id="11",room_id="111")
        data = form(PATH+CONTEXT,"101",**values)
        post("101",dict(data,inspection_finding_id="2"),403,"foreign inspection refused")
        if photos:
            post("101",dict(data,dwelling_id="22",room_id="222"),403,"foreign dwelling refused")
        post("101",dict(data,csrf="invalid"),403,"invalid CSRF refused")
        post("101",data,403,"missing origin refused",origin=False)
        dest = post("101",data,303,kind+" created")
        check(dest is not None and dest.startswith(PATH+CONTEXT+"&id="), "canonical redirect")
        post("101",data,303,"exact create replay")
        rid = urllib.parse.parse_qs(urllib.parse.urlsplit(dest).query)["id"][0]
        check(title in page(dest,"103"),"authorized reader sees record")
        check(request(dest,"104")[0]==404,"other project cannot read record")
        check(request(PATH+CONTEXT+"&id="+rid)[0]==302,"anonymous read requires login")
        post("103",data,403,"reader cannot mutate")
        initial = page(dest,"101")
        check("Vrijgave geblokkeerd" in initial,"quality release block visible")
        if photos:
            check("Fotodossier" in initial and "Foto toevoegen" in initial,"photo controls available")
            photo_data = dict(project_id="10",building_id="100",restpoint_id=rid,csrf=field(initial,"csrf"),photo_role="before")
            upload = PATH+"?action=upload_restpoint_photo"
            post("101",photo_data,403,"non-image rejected",path=upload,photo=b"not an image")
            post("101",photo_data,303,"before photo stored",path=upload,photo=PNG)
            content = page(dest,"101")
            document = re.search(r'photo=(\d+)',content).group(1)
            photo_url = dest+"&photo="+document
            status, body, headers = request(photo_url,"103")
            check(status==200 and body==PNG and headers.get_content_type()=="image/png","reader receives exact protected binary")
            check(request(photo_url,"104")[0]==404,"cross-project photo blocked")
            check(request(photo_url)[0]==302,"anonymous photo blocked")
            marker_path=dest+"&mark_photo="+document
            marked=page(marker_path,"101")
            marker_data=dict(project_id="10",building_id="100",restpoint_id=rid,document_id=document,
                             csrf=field(marked,"csrf"),action="save_photo_marker",marker_operation="create",x="200000",y="300000")
            post("101",dict(marker_data,x="1000001"),422,"marker bounds enforced")
            post("101",marker_data,303,"marker created")
            marked=page(marker_path,"101")
            marker_id=re.search(r'<option value="(\d+)" data-revision="1" data-x="200000" data-y="300000"',marked).group(1)
            move=dict(marker_data,marker_operation="move",marker_id=marker_id,marker_revision="1",x="400000",y="500000")
            post("101",move,303,"marker moved")
            post("101",move,403,"stale marker revision rejected")
            post("101",dict(move,marker_operation="remove",marker_revision="2"),303,"marker removed with audit")
        deviation = dict(values,status="deviation",remedy="CI repair")
        edit = form(dest,"101",**deviation)
        post("101",dict(edit,remedy=""),403,"repair measure required")
        post("101",edit,303,kind+" deviation recorded")
        post("101",dict(edit,command="8"*32),403,"stale record revision rejected")
        if photos:
            photo_data.update(photo_role="after",csrf=field(page(dest,"101"),"csrf"))
            post("101",photo_data,303,"after photo stored",path=upload,photo=PNG)
        recheck = dict(deviation,status="recheck")
        post("101",form(dest,"101",**recheck),303,kind+" recheck recorded")
        accepted = dict(recheck,status="accepted",blocks_release="0",evidence="CI evidence")
        post("101",form(dest,"101",**accepted),403,"maker without approval mandate rejected")
        review = form(dest,"102",**accepted)
        post("102",dict(review,evidence=""),403,"approval evidence required")
        post("102",dict(review,blocks_release="1"),403,"active release block prevents approval")
        if photos:
            photo_data.update(photo_role="review",csrf=field(page(dest,"102"),"csrf"))
            post("102",photo_data,303,"review photo stored",path=upload,photo=PNG)
        post("102",review,303,kind+" accepted by authorized reviewer")
        final = page(dest,"103")
        check("CI evidence" in final and "Akkoord" in final and "Vrijgave geblokkeerd" not in final,
              "accepted record visible; release block cleared")
        return rid

    with (tmp/"server.log").open("w") as log:
        process = subprocess.Popen([PHP,"-S",host,"-t",str(webroot),str(router)],env=env,stdout=log,stderr=log)
        try:
            for _ in range(50):
                try:
                    with socket.create_connection(("127.0.0.1",port),timeout=.1):
                        break
                except OSError:
                    time.sleep(.1)
            else:
                raise RuntimeError("quality fixture server failed to start")
            workflow("quality","CI Quality Lifecycle")
            workflow("restpunt","CI Restpoint Lifecycle",photos=True)
            subprocess.run([PHP,str(FIXTURE),"verify"],check=True)
            print(f"QUALITY_RESTPOINT_HTTP_PASS={COUNT}",flush=True)
        finally:
            process.terminate()
            process.wait(timeout=5)
