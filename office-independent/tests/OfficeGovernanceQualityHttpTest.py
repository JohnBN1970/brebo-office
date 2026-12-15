"""Real PHP HTTP quality/defect/photo/marker acceptance on a disposable MariaDB database."""
import base64
import hashlib
import html
import json
import struct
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


def fixture_pdf():
    """Small valid two-page vector PDF with distinct page content; no external data."""
    objects = [
        b"<< /Type /Catalog /Pages 2 0 R >>",
        b"<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >>",
        b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Resources << >> /Contents 5 0 R >>",
        b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Resources << >> /Contents 6 0 R >>",
    ]
    for command in [b"1 0 0 rg 10 10 100 100 re f\n", b"0 0 1 rg 20 20 150 150 re f\n"]:
        objects.append(b"<< /Length %d >>\nstream\n" % len(command) + command + b"endstream")
    pdf = b"%PDF-1.4\n"
    offsets = []
    for i, obj in enumerate(objects, 1):
        offsets.append(len(pdf))
        pdf += b"%d 0 obj\n" % i + obj + b"\nendobj\n"
    xref = len(pdf)
    pdf += b"xref\n0 %d\n" % (len(offsets) + 1) + b"0000000000 65535 f \n"
    pdf += b"".join(b"%010d 00000 n \n" % n for n in offsets)
    pdf += b"trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n" % (len(offsets) + 1, xref)
    return pdf


subprocess.run([PHP, str(FIXTURE), "seed"], check=True)
with tempfile.TemporaryDirectory(prefix="office-quality-http-") as directory:
    tmp = Path(directory)
    storage = tmp / "private"
    storage.mkdir(mode=0o700)
    original_pdf = fixture_pdf()
    (tmp / "fixture.pdf").write_bytes(original_pdf)
    drawings = json.loads(subprocess.check_output([PHP, str(FIXTURE), "seed-drawings", str(tmp)]))
    pdf_sha = hashlib.sha256(original_pdf).hexdigest()
    original_path = storage / "originals" / pdf_sha[:2] / pdf_sha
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
               OFFICE_TEST_RESTPOINT_PDF_ENABLED="enabled",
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
            response = opener.open(req, timeout=25)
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

    def drawing_workflow(restpoint):
        begin = COUNT
        dest = PATH + CONTEXT + "&id=" + restpoint
        content = page(dest, "101")
        check("CI Drawing A" in content and "CI Drawing B" not in content and "CI Restricted Drawing" not in content,
              "only authorized exclusive project PDF listed")
        document = str(drawings["own"])
        drawing_path = dest + "&drawing=" + document
        first = drawing_path + "&page=1"
        second = drawing_path + "&page=2"
        rendered = []
        for url in [first, second]:
            status, body, headers = request(url + "&render=1", "103")
            check(status == 200 and headers.get_content_type() == "image/png" and body.startswith(b"\x89PNG\r\n\x1a\n"),
                  "protected PDF page rendered as PNG")
            width, height = struct.unpack(">II", body[16:24])
            check(0 < width <= 2400 and 0 < height <= 2400, "bounded rendered page dimensions")
            rendered.append(body)
        check(rendered[0] != rendered[1], "two distinct PDF pages")
        check(request(first + "&render=1")[0] == 302, "anonymous drawing blocked")
        check(request(first + "&render=1", "104")[0] == 404, "cross-project drawing blocked")
        for key in ["foreign", "mixed"]:
            denied = dest + "&drawing=" + str(drawings[key]) + "&page=1&render=1"
            check(request(denied, "101")[0] == 404, "inaccessible " + key + " PDF hidden")
        check(request(drawing_path + "&page=3&render=1", "101")[0] == 422, "nonexistent page refused without incident")
        check(request(drawing_path + "&page=1001&render=1", "101")[0] == 404, "page limit enforced")
        marked = page(first, "101")
        data = dict(project_id="10", building_id="100", restpoint_id=restpoint, document_id=document,
                    csrf=field(marked, "csrf"), action="save_drawing_marker", marker_operation="create",
                    page="1", x="120000", y="230000")
        for key in ["foreign", "mixed"]:
            post("101", dict(data, document_id=str(drawings[key])), 403, key + " PDF marker denied")
        post("101", dict(data, page="3"), 422, "nonexistent PDF page marker refused")
        post("101", dict(data, csrf="invalid"), 403, "drawing marker CSRF enforced")
        post("103", data, 403, "read-only user cannot mark drawing")
        post("101", data, 303, "page one marker created")
        first_html = page(first, "101")
        first_marker = re.search(r'<option value="(\d+)" data-revision="1" data-x="120000" data-y="230000"', first_html).group(1)
        check('data-x="120000"' not in page(second, "101"), "page one marker hidden on page two")
        two = dict(data, page="2", x="340000", y="450000")
        post("101", two, 303, "page two marker created")
        second_html = page(second, "101")
        marker = re.search(r'<option value="(\d+)" data-revision="1" data-x="340000" data-y="450000"', second_html).group(1)
        check(marker != first_marker and 'data-x="120000"' not in second_html, "separate page marker identities")
        move = dict(two, marker_operation="move", marker_id=marker, marker_revision="1", x="650000", y="750000")
        post("101", dict(move, page="1"), 403, "marker cannot move across page identity")
        post("101", move, 303, "page two marker moved")
        post("101", move, 403, "stale PDF marker rejected")
        post("101", dict(move, marker_operation="remove", marker_revision="2"), 303, "page two marker removed")
        check('data-x="650000"' not in page(second, "101"), "removed PDF marker no longer listed")
        check('data-x="120000"' in page(first, "101"), "page one marker unchanged")
        check(original_path.read_bytes() == original_pdf, "immutable source PDF unchanged")
        print(f"QUALITY_PDF_MARKER_HTTP_PASS={COUNT-begin}", flush=True)

    def wait_for_server():
        for _ in range(50):
            try:
                with socket.create_connection(("127.0.0.1",port),timeout=.1):
                    return
            except OSError:
                time.sleep(.1)
        raise RuntimeError("quality fixture server failed to start")

    with (tmp/"server.log").open("w") as log:
        process = subprocess.Popen([PHP,"-S",host,"-t",str(webroot),str(router)],env=env,stdout=log,stderr=log)
        try:
            wait_for_server()
            workflow("quality","CI Quality Lifecycle")
            restpoint = workflow("restpunt","CI Restpoint Lifecycle",photos=True)
            print(f"QUALITY_RESTPOINT_HTTP_PASS={COUNT}",flush=True)
            drawing_workflow(restpoint)
        finally:
            process.terminate()
            process.wait(timeout=5)

        # Restart the exact same fixture with the marker feature gates disabled.
        # This is not a request-driven flag override and never affects live Office.
        disabled_env = dict(env, OFFICE_TEST_RESTPOINT_MARKERS_SCHEMA_VERIFIED="disabled",
                            OFFICE_TEST_RESTPOINT_PDF_ENABLED="disabled")
        process = subprocess.Popen([PHP,"-S",host,"-t",str(webroot),str(router)],env=disabled_env,stdout=log,stderr=log)
        try:
            wait_for_server()
            dest = PATH + CONTEXT + "&id=" + restpoint
            content = page(dest, "101")
            check("Projecttekeningen" not in content and "CI Drawing A" not in content and "Fotodossier" in content,
                  "disabled markers hide drawings but retain photo dossier")
            data = dict(project_id="10", building_id="100", restpoint_id=restpoint,
                        csrf=field(content,"csrf"), document_id=str(drawings["own"]),
                        marker_operation="create", page="1", x="120000", y="230000")
            for action in ["save_drawing_marker","save_photo_marker"]:
                post("101", dict(data, action=action), 403, action + " disabled gate enforced")
            subprocess.run([PHP,str(FIXTURE),"verify"],check=True)
            print("QUALITY_MARKER_DISABLED_GATES=PASS",flush=True)
            print(f"QUALITY_FULL_HTTP_PASS={COUNT}",flush=True)
        finally:
            process.terminate()
            process.wait(timeout=5)
