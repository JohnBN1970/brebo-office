"""Exercise the real maintenance endpoint with disposable, authenticated fixtures.

No live database, production credential, email transport or browser auth bypass is
used. The standard Office session provider validates random fixture session tokens.
"""
from datetime import datetime, timedelta, timezone
from base64 import b64decode
from hashlib import sha256
from html.parser import HTMLParser
from http.client import HTTPConnection
import csv
import io
import json
import os
from pathlib import Path
import secrets
import socket
import sqlite3
import subprocess
import tempfile
import time
from urllib.parse import urlencode, urlsplit, parse_qs
import xml.etree.ElementTree as ET
from zipfile import ZipFile


ROOT = Path(__file__).resolve().parents[2]
PUBLIC = ROOT / "office-independent/public"
PHP = os.environ.get("PHP_BINARY", "php")


class FormInputs(HTMLParser):
    def __init__(self):
        super().__init__()
        self.values = {}

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "input" and attrs.get("name") in {"csrf_token", "revision"}:
            self.values.setdefault(attrs["name"], attrs.get("value", ""))


class YearMatrices(HTMLParser):
    """Read the existing report matrix or the wide planning board, excluding print copies."""
    def __init__(self):
        super().__init__()
        self.matrices = []
        self.div_depth = 0
        self.screen_depth = None
        self.table = None
        self.row = None
        self.cell = None

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        classes = attrs.get("class", "").split()
        if tag == "div":
            self.div_depth += 1
            if "mjop-matrix-screen" in classes or "mjop-board-scroll" in classes:
                self.screen_depth = self.div_depth
        if tag == "table" and self.screen_depth is not None and (
            "mjop-year-matrix" in classes or "mjop-board-table" in classes
        ):
            self.table = {"years": [], "rows": []}
        if self.table is None:
            return
        if tag == "tr":
            self.row = {"attrs": attrs, "cells": []}
            self.table["rows"].append(self.row)
        if tag in ("td", "th") and self.row is not None:
            self.cell = {"attrs": attrs, "text": ""}
            self.row["cells"].append(self.cell)
            if tag == "th" and "data-year" in attrs:
                self.table["years"].append(int(attrs["data-year"]))

    def handle_data(self, data):
        if self.cell is not None:
            self.cell["text"] += data

    def handle_endtag(self, tag):
        if tag in ("td", "th"):
            self.cell = None
        if tag == "tr":
            self.row = None
        if tag == "table" and self.table is not None:
            self.matrices.append(self.table)
            self.table = None
            self.row = None
            self.cell = None
        if tag == "div":
            if self.screen_depth == self.div_depth:
                self.screen_depth = None
            self.div_depth -= 1


def form_fields(values, prefix=""):
    output = []
    for key, value in values.items() if isinstance(values, dict) else enumerate(values):
        name = f"{prefix}[{key}]" if prefix else str(key)
        if isinstance(value, (dict, list)):
            output.extend(form_fields(value, name))
        elif value is not None:
            output.append((name, "1" if value is True else "0" if value is False else str(value)))
    return output


def demand(condition, message):
    if not condition:
        raise AssertionError(message)


def assert_year_matrix(html, measure_id, expected_cents, label, start=2027, end=2036, display_amount=None):
    parser = YearMatrices()
    parser.feed(html.decode())
    demand(len(parser.matrices) == 1, f"{label}: continuous horizontal year matrix is missing or duplicated")
    matrix = parser.matrices[0]
    years = list(range(start, end + 1))
    demand(matrix["years"] == years, f"{label}: matrix does not show every year horizontally, including zero-cost years")
    rows = [row for row in matrix["rows"] if row["attrs"].get("data-measure-id") == measure_id]
    demand(len(rows) == 1, f"{label}: maintenance activity is not a single horizontal row")
    row = rows[0]
    demand(any("Fictief gevelherstel" in cell["text"] for cell in row["cells"]), f"{label}: activity label is missing")
    cells = [cell for cell in row["cells"] if "data-year" in cell["attrs"]]
    demand([int(cell["attrs"]["data-year"]) for cell in cells] == years,
           f"{label}: activity cells do not follow the complete year header")
    demand([int(cell["attrs"]["data-cents"]) for cell in cells] == [expected_cents if year == 2027 else 0 for year in years],
           f"{label}: activity costs or empty years changed in the matrix")
    if display_amount is not None:
        demand(next(cell["text"] for cell in cells if cell["attrs"]["data-year"] == "2027") == display_amount,
               f"{label}: estimate display does not follow its selected whole-euro rounding step")


with tempfile.TemporaryDirectory(prefix="office-maintenance-http-") as temporary:
    temp = Path(temporary)
    photo_bytes = (ROOT / "office-independent/tests/fixtures/office-maintenance-photo.jpg").read_bytes()
    photo_sha = sha256(photo_bytes).hexdigest()
    photo_key = "originals/" + photo_sha[:2] + "/" + photo_sha
    photo_root = temp / "private-documents"
    photo_path = photo_root / photo_key
    photo_path.parent.mkdir(parents=True)
    photo_path.write_bytes(photo_bytes)
    # Entirely fictitious XLSX reference catalogues in the private storage fixture.
    library_root = photo_root / "mjop-reference"
    library_root.mkdir()
    def reference_xlsx(filename, rows):
        ns = "http://schemas.openxmlformats.org/spreadsheetml/2006/main"
        ET.register_namespace("", ns)
        root = ET.Element(f"{{{ns}}}worksheet")
        sheet = ET.SubElement(root, f"{{{ns}}}sheetData")
        for nr, values in enumerate(rows, 1):
            row = ET.SubElement(sheet, f"{{{ns}}}row", r=str(nr))
            for col, value in values.items():
                cell = ET.SubElement(row, f"{{{ns}}}c", r=f"{col}{nr}", t="inlineStr")
                inline = ET.SubElement(cell, f"{{{ns}}}is")
                ET.SubElement(inline, f"{{{ns}}}t").text = value
        with ZipFile(library_root / filename, "w") as archive:
            archive.writestr("xl/worksheets/sheet1.xml", ET.tostring(root, encoding="utf-8"))
    reference_xlsx("building-parts.xlsx", [
        {"A": "BuildingPartCodeLibraryItem"},
        {"A": "Code", "B": "Description:nl", "F": "DefectLibraryCategoryCodes"},
        {"A": "21", "B": "CI bronbouwdeel <script>", "F": '["CI.1"]'},
        {"A": "47", "B": "CI ander bronbouwdeel", "F": '["CI.2"]'}])
    reference_xlsx("defects.xlsx", [
        {"A": "Category", "F": "Defect"},
        {"A": "Code", "B": "Description:nl", "F": "Code", "G": "Description:nl", "O": "Severity", "P": "Intensity", "Q": "ExtentPercentage"},
        {"A": "CI.1", "B": "CI categorie", "F": "CI-BRON-D", "G": "CI brongebrek", "O": "2"},
        {"A": "CI.2", "B": "CI andere categorie", "F": "CI-VERKEERD-D", "G": "CI ander brongebrek", "O": "3"}])
    reference_xlsx("activities.xlsx", [
        {"A": "Activity"},
        {"A": "BuildingPartCode", "B": "Code", "C": "Description:nl", "G": "Cycle", "H": "Unit", "I": "Rate", "J": "VATRate"},
        {"A": "21", "B": "CI-BRON-M", "C": "CI bronactiviteit", "G": "8", "H": "m2", "I": "12.34", "J": "3"},
        {"A": "00.21", "B": "CI-LOS-M", "C": "CI afwijkende bronactiviteit", "I": "20", "J": "2"}])
    database = temp / "fixture.sqlite"
    db = sqlite3.connect(database)
    db.executescript("""
        CREATE TABLE office_operator_accounts (id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER);
        CREATE TABLE office_operator_sessions (token_hash TEXT PRIMARY KEY,operator_id INTEGER,expires_at TEXT,revoked_at TEXT);
        CREATE TABLE office_projects (id INTEGER PRIMARY KEY,code TEXT,title TEXT,status TEXT);
        CREATE TABLE office_project_memberships (project_id INTEGER,operator_id INTEGER,permission TEXT);
        CREATE TABLE office_module_permissions (operator_id INTEGER,module TEXT,permission TEXT);
        CREATE TABLE office_ai_knowledge_revisions (knowledge_id TEXT,revision INTEGER,scope_type TEXT,scope_id TEXT,domain_code TEXT,title TEXT,content TEXT,source_reference TEXT,content_sha256 TEXT,authored_by TEXT,status TEXT DEFAULT 'draft',approved_by TEXT,approved_at TEXT,PRIMARY KEY(knowledge_id,revision));
        CREATE TABLE brebo_supplier (id INTEGER PRIMARY KEY,name TEXT,active INTEGER);
        CREATE TABLE brebo_article (id INTEGER PRIMARY KEY,description TEXT,active INTEGER);
        CREATE TABLE brebo_supplier_article (id INTEGER PRIMARY KEY,supplier_id INTEGER,article_id INTEGER,supplier_article_no TEXT,use_unit TEXT,active INTEGER);
        CREATE TABLE brebo_catalog_import (id INTEGER PRIMARY KEY,status TEXT);
        CREATE TABLE brebo_material_import_reviews (catalog_import_id INTEGER PRIMARY KEY,source_sha256 TEXT,reviewed_at TEXT,actor_id TEXT,reviewed_rows_json TEXT);
        CREATE TABLE brebo_article_price (id INTEGER PRIMARY KEY,supplier_article_id INTEGER,catalog_import_id INTEGER,net_price TEXT,currency TEXT,quantity_from INTEGER,valid_from TEXT,valid_until TEXT);
        INSERT INTO office_module_permissions VALUES (1,'ai_knowledge','read');
        CREATE TABLE office_buildings (id INTEGER PRIMARY KEY,building_name TEXT,street_address TEXT,postal_code TEXT,city TEXT,active INTEGER);
        CREATE TABLE office_project_buildings (project_id INTEGER,building_id INTEGER);
        CREATE TABLE office_building_register_grants (building_id INTEGER,operator_id INTEGER);
        CREATE TABLE office_building_elements (id INTEGER PRIMARY KEY,building_id INTEGER,element_code TEXT,description TEXT,classification_code TEXT,quantity REAL,unit TEXT);
        CREATE TABLE office_building_zones (id INTEGER PRIMARY KEY,building_id INTEGER,zone_name TEXT,active INTEGER);
        CREATE TABLE office_documents (id INTEGER PRIMARY KEY,mime_type TEXT,lifecycle_status TEXT,original_id INTEGER);
        CREATE TABLE office_document_originals (id INTEGER PRIMARY KEY,sha256 TEXT,storage_provider TEXT,storage_key TEXT,byte_size INTEGER);
        CREATE TABLE office_document_contexts (document_id INTEGER,context_type TEXT,context_id TEXT);
        INSERT INTO office_operator_accounts VALUES (1,1,0),(2,1,0),(3,1,1),(4,0,1),(5,1,1),(6,1,0);
        INSERT INTO office_projects VALUES (1,'MJOP-CI-1','Fictief onderhoudsproject','active'),(2,'MJOP-CI-2','Afgeschermd project','active');
        INSERT INTO office_project_memberships VALUES (1,1,'manage'),(1,2,'read'),(2,3,'manage'),(1,4,'manage');
        INSERT INTO office_buildings VALUES (10,'Fictief gebouw MJOP','Voorbeeldstraat 10','1234 AB','Teststad',1),(20,'Ander gebouw','Andere straat 20','2345 BC','Teststad',1),(30,'Fictief registergebouw','Registerstraat 30','3456 CD','Teststad',1);
        INSERT INTO office_project_buildings VALUES (1,10),(2,20);
        INSERT INTO office_building_register_grants VALUES (30,5),(30,6);
        INSERT INTO office_building_elements VALUES (101,10,'GEVEL','Gevel','21',100,'m2'),(201,20,'DAK','Dak','47',80,'m2');
        INSERT INTO office_building_zones VALUES (1001,10,'Voorgevel',1),(2001,20,'Ander dak',1);
        INSERT INTO office_documents VALUES (100,'image/jpeg','active',1),(200,'image/jpeg','active',1);
        INSERT INTO office_document_contexts VALUES (100,'building','10'),(200,'building','20');
    """)
    db.execute("INSERT INTO office_document_originals VALUES (1,?,'office_private',?,?)", (photo_sha, photo_key, len(photo_bytes)))
    material_hash = "b" * 64
    db.execute("INSERT INTO brebo_supplier VALUES (1,'CI Leverancier',1)")
    db.execute("INSERT INTO brebo_article VALUES (1,'CI EPDM-materiaal',1)")
    db.execute("INSERT INTO brebo_supplier_article VALUES (1,1,1,'EPDM-1','m2',1)")
    db.execute("INSERT INTO brebo_catalog_import VALUES (1,'actief')")
    db.execute("INSERT INTO brebo_material_import_reviews VALUES (1,?,?,?,?)",
               (material_hash, "2026-12-19 00:00:00", "9", json.dumps([{"supplier":"CI Leverancier","article_code":"EPDM-1","price_date":"2026-01-01","currency":"EUR","unit":"m2","net_price":"12.34"}])))
    db.execute("INSERT INTO brebo_article_price VALUES (1,1,1,'12.34','EUR',1,'2026-01-01',NULL)")
    material_hash = "b" * 64
    db.execute("INSERT INTO brebo_supplier VALUES (1,'CI Leverancier',1)")
    db.execute("INSERT INTO brebo_article VALUES (1,'CI EPDM-materiaal',1)")
    db.execute("INSERT INTO brebo_supplier_article VALUES (1,1,1,'EPDM-1','m2',1)")
    db.execute("INSERT INTO brebo_catalog_import VALUES (1,'actief')")
    db.execute("INSERT INTO brebo_material_import_reviews VALUES (1,?,?,?,?)", (material_hash, "2026-12-19 00:00:00", "9", json.dumps([{"supplier":"CI Leverancier","article_code":"EPDM-1","price_date":"2026-01-01","currency":"EUR","unit":"m2","net_price":"12.34"}])))
    db.execute("INSERT INTO brebo_article_price VALUES (1,1,1,'12.34','EUR',1,'2026-01-01',NULL)")
    knowledge_id = "a" * 32
    knowledge_content = "<script>CI onderhoudsbron</script>"
    knowledge_hash = sha256(knowledge_content.encode()).hexdigest()
    db.execute("INSERT INTO office_ai_knowledge_revisions VALUES (?,1,'project','1','inspection','CI goedgekeurd',?,'CI referentie',?,'8','approved','9','2026-12-10')",
               (knowledge_id, knowledge_content, knowledge_hash))
    tokens = {actor: secrets.token_hex(32) for actor in range(1, 7)}
    expires = (datetime.now(timezone.utc) + timedelta(hours=1)).strftime("%Y-%m-%d %H:%M:%S")
    db.executemany("INSERT INTO office_operator_sessions VALUES (?,?,?,NULL)",
                   [(sha256(token.encode()).hexdigest(), actor, expires) for actor, token in tokens.items()])
    db.commit()
    fixture_env = dict(os.environ, OFFICE_MAINTENANCE_FIXTURE_DSN=f"sqlite:{database}")
    schema_file = ROOT / "office-independent/src/Maintenance/OfficeMaintenanceSchema.php"
    subprocess.run([PHP, "-r", "require " + json.dumps(str(schema_file)) + ";"
                    "$db=new PDO(getenv('OFFICE_MAINTENANCE_FIXTURE_DSN'));"
                    "$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);"
                    "\\Brebo\\Office\\Maintenance\\OfficeMaintenanceSchema::migrate($db);"
                    "\\Brebo\\Office\\Maintenance\\OfficeMaintenanceSchema::migrate($db);"],
                   env=fixture_env, check=True, capture_output=True)
    with socket.socket() as listener:
        listener.bind(("127.0.0.1", 0))
        port = listener.getsockname()[1]
    host = f"127.0.0.1:{port}"
    env = dict(os.environ, OFFICE_BASE_PATH="/office-test", OFFICE_PUBLIC_HOST=host,
               OFFICE_NATIVE_PROJECTS_ENABLED="enabled", OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED="enabled",
               OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED="enabled",
               OFFICE_CRM_AUTH_MODE="session_only", OFFICE_CRM_SESSION_MODE="enabled",
               OFFICE_LOGIN_ENABLED="enabled", OFFICE_CL204_CSRF_SECRET=secrets.token_hex(32),
               OFFICE_DOCUMENT_STORAGE_ROOT=str(photo_root), OFFICE_TEST_MJOP_REFERENCE_ENABLED="enabled",
               OFFICE_INTAKE_PDO_DSN=f"sqlite:{database}", OFFICE_INTAKE_DB_USER="", OFFICE_INTAKE_DB_PASSWORD="",
               OFFICE_TEST_AI_MAINTENANCE_PHOTO_ENABLED="disabled",
               OFFICE_TEST_AI_KNOWLEDGE_ENABLED="enabled", OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED="enabled",
               OFFICE_TEST_MATERIAL_CATALOG_PDO="enabled",
               OFFICE_MAIL_OUTBOUND_ENABLED="disabled", OFFICE_MAIL_TRANSPORT_ENABLED="disabled")
    router = temp / "router.php"
    # TLS terminates outside PHP in production; emulate only that transport fact.
    # All account, cookie, CSRF, building and write checks execute unchanged.
    router.write_text("<?php $_SERVER['HTTPS']='on'; require " + json.dumps(str(PUBLIC / "office-maintenance.php")) + ";")
    with (temp / "server.log").open("w+") as log:
        process = subprocess.Popen([PHP, "-S", host, str(router)], env=env, stdout=log, stderr=log)
        try:
            for attempt in range(60):
                try:
                    with socket.create_connection(("127.0.0.1", port), timeout=.2):
                        break
                except OSError:
                    time.sleep(.05)
            else:
                raise RuntimeError("Maintenance HTTP fixture did not start")

            def request(actor=1, building=10, query=None, data=None, accept="application/json", method=None, host_header=None, complete=True):
                headers = {"Accept": accept, "Host": host_header or host}
                if actor is not None:
                    headers["Cookie"] = "office_test_session=" + tokens[actor]
                body = None
                if data is not None:
                    headers["Content-Type"] = "application/x-www-form-urlencoded"
                    if complete and str(data.get("action", "")).startswith("save_"):
                        data = {**data, "form_complete": "1"}
                    body = urlencode(form_fields(data))
                params = {**({"building_id": building} if building is not None else {}), **(query or {})}
                connection = HTTPConnection("127.0.0.1", port, timeout=10)
                connection.request(method or ("POST" if data is not None else "GET"),
                                   "/office-test/onderhoud?" + urlencode(params), body, headers)
                response = connection.getresponse()
                result = response.status, dict(response.getheaders()), response.read()
                connection.close()
                return result

            def data_state(actor=1, building=10):
                status, _, body = request(actor, building, {"view": "data"})
                demand(status == 200, f"Data read failed: {status} {body[:500]!r}")
                return json.loads(body)

            def controls(actor=1, building=10):
                status, _, body = request(actor, building, accept="text/html")
                demand(status == 200, f"HTML page failed: {status} {body[:500]!r}")
                parser = FormInputs()
                parser.feed(body.decode())
                demand(len(parser.values.get("csrf_token", "")) >= 32, "Write form has no CSRF token")
                demand("revision" in parser.values, "Write form has no revision")
                return parser.values

            def save(action, entity, actor=1, building=10):
                fields = controls(actor, building)
                if action == "save_scenario":
                    fields["expected_override_count"] = str(len(data_state(actor, building)["dossier"]["measures"]))
                status, _, body = request(actor, building, data={**fields, "action": action, "entity": entity})
                demand(status in (200, 201, 303), f"{action} failed: {status} {body[:800]!r}")
                return data_state(actor, building)

            # Authentication, authorization and transport checks on the real controller.
            for actor in (None, 4):
                status, headers, _ = request(actor, accept="text/html")
                demand(status == 302 and headers.get("Location", "").endswith("/inloggen"), "Anonymous/inactive session accepted")
            demand(request(3)[0] in (403, 404), "Other project's operator can read the building")
            demand(request(1, 20)[0] in (403, 404), "Writer can read a different building")
            demand(request(1, host_header="wrong.example.invalid")[0] == 403, "Unexpected host accepted")
            demand(request(1, method="DELETE")[0] == 405, "Unsupported method accepted")
            demand(request(2, query={"view": "data"})[0] == 200, "Project reader cannot read")
            demand(request(5, 30, {"view": "data"})[0] == 200, "Building register grant cannot read")
            demand(request(6, 30, data={"action": "save_settings", "revision": 0})[0] == 403, "Read-only register grant can write")
            fields = controls()
            demand(request(1, data={"action": "save_settings", "revision": 0, "csrf_token": "wrong"})[0] == 403, "Invalid CSRF accepted")
            demand(request(2, data={**fields, "action": "save_settings"})[0] == 403, "Reader can write with another session's token")
            demand(request(data={**fields, "action": "save_settings", "entity": {"title": "Afgebroken formulier"}}, complete=False)[0] == 422,
                   "Truncated form without its final completion marker was accepted")
            demand(db.execute("SELECT COUNT(*) FROM office_maintenance_dossiers").fetchone()[0] == 0, "Rejected writes created a dossier")

            # Existing knowledge permissions, explicit project selection and exact source revisions.
            knowledge_query = {"tab": "inspection", "knowledge_project": "1", "knowledge_domain": "inspection"}
            status, _, body = request(query=knowledge_query, accept="text/html")
            demand(status == 200 and b"CI goedgekeurd" in body and b"CI onderhoudsbron" not in body, "Catalogue leaks content or misses approved source")
            demand(b"Kennisregel als concept opslaan" not in body, "Reader sees creation form without grant")
            demand(b'/office-test/beheer/ai-kennis?project_id=1&amp;domain=inspection&amp;status=all' in body and b'Kennis beoordelen en beheren' in body, "Authorized review link missing or wrong context")
            status, _, created_body = request(query={**knowledge_query,"knowledge_created":"1"},accept="text/html")
            demand(status==200 and b'/office-test/beheer/ai-kennis?project_id=1&amp;domain=inspection&amp;status=draft' in created_body, "New draft review link must open draft selection")
            rule = {"title":"CI nieuw concept","source":"CI bron","classification":"31","material":"CI hout",
                    "description":"CI schilderwerk","unit":"m2","kind":"preventief","defect_code":"",
                    "cycle_years":"6","cycle_basis":"maintenance","building_year_fallback":"0",
                    "unit_cost_euros":"123,45","price_year":"2026","price_kind":"estimate"}
            post = {**controls(), "action":"save_knowledge_rule","knowledge_project":"1",
                    "knowledge_domain":"inspection","knowledge_rule":rule}
            demand(request(query={"tab":"inspection"},data=post)[0]==403,"Creation without knowledge grant")
            db.execute("INSERT INTO office_module_permissions VALUES (1,'ai_knowledge','create')")
            db.execute("INSERT INTO office_module_permissions VALUES (1,'materials','read')")
            db.commit()
            material_query = {"tab":"inspection","knowledge_project":"1","knowledge_domain":"construction",
                              "material_browse":"1","material_search":"EPDM"}
            status, _, page = request(query=material_query, accept="text/html")
            demand(status==200 and b"Beoordeelde materiaalprijs als prijsbewijs toevoegen" in page
                   and b"CI Leverancier" in page and b"EPDM-1" in page and b"12.34" in page,
                   "Reviewed material price source picker missing or unauthorized")
            material_token = "1:1:1:" + material_hash
            selected_material_query = {**material_query,"material_source":material_token}
            status, _, page = request(query=selected_material_query, accept="text/html")
            demand(status==200 and b"Geselecteerd prijsbewijs" in page and b"Prijsbewijs als concept opslaan" in page
                   and b"niet rechtstreeks in de MJOP-raming" in page,
                   "Selected material price evidence is not clearly distinguished from an estimate")
            material_post = {**controls(),"action":"save_material_price_evidence","knowledge_project":"1",
                             "knowledge_domain":"construction","material_source_token":material_token}
            status, _, body = request(query={"tab":"inspection"},data=material_post)
            demand(status==200,"Material price evidence creation failed: "+repr(body[:200]))
            material_evidence_id = json.loads(body)["knowledge_id"]
            material_evidence = db.execute("SELECT status,content,source_reference,content_sha256 FROM office_ai_knowledge_revisions WHERE knowledge_id=?",
                                           (material_evidence_id,)).fetchone()
            material_content = json.loads(material_evidence[1])
            demand(material_evidence[0]=="draft" and material_content["schema"]=="mjop_price_evidence_v1"
                   and material_content["price_kind"]=="cost" and material_content["net_price"]=="12.34"
                   and material_content["source_sha256"]==material_hash and material_content["price_id"]==1
                   and material_evidence[2].endswith(material_hash)
                   and material_evidence[3]==sha256(material_evidence[1].encode()).hexdigest(),
                   "Material price source hash, revision, or cost classification not persisted")
            db.execute("UPDATE office_ai_knowledge_revisions SET status='approved',approved_by='9',approved_at='2026-12-19' WHERE knowledge_id=?",
                       (material_evidence_id,))
            db.commit()
            status, _, page = request(query=material_query, accept="text/html")
            demand(status==200 and b"Materiaalprijs" in page and b"Voorstel bekijken" not in page,
                   "Approved material cost evidence was exposed as an MJOP advice rule")
            db.execute("INSERT INTO brebo_article_price VALUES (2,1,1,'13.00','EUR',1,'2026-12-19',NULL)")
            db.commit()
            status, _, body = request(query={"tab":"inspection"},data=material_post)
            demand(status==422,"Replaced material price ID was accepted as current evidence")
            db.execute("DELETE FROM office_module_permissions WHERE operator_id=1 AND module='materials' AND permission='read'")
            db.commit()
            status, _, body = request(query={"tab":"inspection"},data={**material_post,"material_source_token":"1:2:1:"+material_hash})
            demand(status!=200,"Material evidence write bypassed materials.read")

            db.commit()
            status, _, body = request(query=knowledge_query, accept="text/html")
            demand(status==200 and b"Kennisregel als concept opslaan" in body, "Authorized creation form absent")
            status, _, body = request(query={"tab":"inspection"},data=post)
            demand(status==200, "Knowledge draft creation failed: "+repr(body[:200]))
            draft_id = json.loads(body)["knowledge_id"]
            draft_row = db.execute("SELECT status,content,approved_by FROM office_ai_knowledge_revisions WHERE knowledge_id=?",(draft_id,)).fetchone()
            demand(draft_row[0]=="draft" and draft_row[2] is None and json.loads(draft_row[1])["unit_cost_cents"]==12345,"Draft or exact price not preserved")
            status, _, body = request(query=knowledge_query, accept="text/html")
            demand(status==200 and b"CI nieuw concept" not in body,"Unapproved draft exposed as advice source")
            demand(request(query={"tab":"inspection"},data={**post,"knowledge_rule":{**rule,"price_year":""}})[0]==422,"Incomplete price accepted")
            demand(request(query={"tab":"inspection"},data={**post,"knowledge_rule":{k:v for k,v in rule.items() if k!="price_kind"}})[0]==422,"Price without source kind accepted")
            retry_rule = {**rule, "title": 'CI retry "<script>"', "description": "CI <maatregel>", "price_year": ""}
            before_retry = db.execute("SELECT COUNT(*) FROM office_ai_knowledge_revisions").fetchone()[0]
            status, _, body = request(query={"tab":"inspection"},data={**post,"knowledge_rule":retry_rule},accept="text/html")
            demand(status==422 and b"Kennisregel als concept opslaan" in body and b'<details class="mjop-editor" open><summary>Nieuwe onderhoudskennis' in body,"Validation loses authoring workspace")
            demand(b'CI retry &quot;&lt;script&gt;&quot;' in body and b'CI &lt;maatregel&gt;</textarea>' in body and b'CI retry "<script>"' not in body,"Retry loses or fails to escape author input")
            for marker in (b'name="knowledge_project" value="1"', b'name="knowledge_domain" value="inspection"',
                           b'name="knowledge_rule[material]" maxlength="180" value="CI hout"',
                           b'name="knowledge_rule[unit_cost_euros]" inputmode="decimal" maxlength="14" value="123,45"',
                           b'name="knowledge_rule[cycle_years]" value="6"', b'<option value="preventief" selected>',
                           b'<option value="maintenance" selected>', b'<option value="0" selected>'):
                demand(marker in body, "Retry lost field: "+repr(marker))
            demand(db.execute("SELECT COUNT(*) FROM office_ai_knowledge_revisions").fetchone()[0]==before_retry,"Failed authoring created knowledge")
            status, _, body = request(query={"tab":"inspection"},data={**post,"knowledge_rule":{**retry_rule,"price_year":"2026"}},accept="text/html")
            demand(status==303, "Corrected authoring form cannot be saved")
            demand(db.execute("SELECT COUNT(*) FROM office_ai_knowledge_revisions").fetchone()[0]==before_retry+1,"Corrected authoring did not create exactly one draft")
            demand(request(query={"tab":"inspection"},data={**post,"revision":"999"})[0]==409,"Stale authoring revision accepted")
            demand(request(query={"tab":"inspection"},data=post,complete=False)[0]==422,"Incomplete authoring form accepted")
            print("MAINTENANCE_KNOWLEDGE_AUTHORING_HTTP=PASS")
            selected_query = {**knowledge_query, "knowledge_source": knowledge_id + ":1:" + knowledge_hash}
            status, _, body = request(query=selected_query, accept="text/html")
            demand(status == 200 and b"&lt;script&gt;CI onderhoudsbron&lt;/script&gt;" in body and b"<script>CI onderhoudsbron</script>" not in body, "Source absent or not escaped")
            demand(request(2, query=selected_query)[0] == 404, "Building reader without knowledge permission can open source")
            demand(request(query={**selected_query, "knowledge_project": "2"})[0] == 404, "Unlinked knowledge project accepted")
            db.execute("UPDATE office_ai_knowledge_revisions SET status='withdrawn' WHERE knowledge_id=?", (knowledge_id,))
            db.commit()
            status, _, body = request(query=selected_query, accept="text/html")
            demand(status == 200 and b"CI onderhoudsbron" not in body and b"Kennisbron niet meer beschikbaar" in body, "Withdrawn knowledge still visible")
            demand(db.execute("SELECT COUNT(*) FROM office_maintenance_dossiers").fetchone()[0] == 0, "Knowledge read created dossier")
            print("MAINTENANCE_KNOWLEDGE_WORKSPACE_HTTP=PASS")

            # Photo inspection uses the private document source before any dossier or defect exists.
            photo_query = {"view": "inspection_photo", "photo_id": "100"}
            status, headers, body = request(query=photo_query, accept="image/jpeg")
            demand(status == 200 and headers.get("Content-Type") == "image/jpeg" and body == photo_bytes,
                   "Authorized inspection photo differs from its verified source")
            demand("no-store" in headers.get("Cache-Control", ""), "Private photo is cacheable")
            demand(request(2, query=photo_query)[0] == 200, "Reader cannot see authorized inspection photo")
            demand(request(3, query=photo_query)[0] in (403, 404), "Foreign actor can view photo")
            demand(request(query={"view": "inspection_photo", "photo_id": "200"})[0] == 404, "Cross-building photo leaked")
            demand(request(query={"view": "inspection_photo", "photo_id": "0100"})[0] == 400, "Noncanonical photo id accepted")
            demand(request(None, query=photo_query)[0] == 302, "Anonymous photo access accepted")
            demand(request(query=photo_query, method="POST")[0] == 405, "Photo endpoint accepts POST")
            demand(db.execute("SELECT COUNT(*) FROM office_maintenance_dossiers").fetchone()[0] == 0,
                   "Photo read created a dossier")

            # Disabled AI must not transmit or mutate, even with a valid form.
            ai_fields = {**fields, "action": "suggest_photo", "photo_id": "100", "photo_ai_confirm": "1"}
            demand(request(query={"tab": "inspection"}, data=ai_fields)[0] == 404, "Disabled AI photo action accepted")
            demand(request(2, query={"tab": "inspection"}, data=ai_fields)[0] == 403, "Read-only actor may submit AI photo action")
            demand(request(query={"tab": "inspection"}, data={**ai_fields, "csrf_token": "wrong"})[0] == 403, "AI photo action bypasses CSRF")
            demand(db.execute("SELECT COUNT(*) FROM office_maintenance_dossiers").fetchone()[0] == 0,
                   "Denied AI photo action created a dossier")

            # Fill the actual maintenance workbench through its POST forms.
            save("save_settings", {"title": "Fictieve MJOP HTTP-proef", "start_year": 2027, "price_year": 2027,
                                  "horizon": 10, "opening_balance_cents": 0, "annual_contribution_cents": 0,
                                  "area_m2": 100, "unit_count": 2, "include_vat": True})
            stale = fields
            demand(request(data={**stale, "action": "save_settings", "entity": {"title": "Verouderde wijziging"}})[0] == 409,
                   "Stale revision overwrote an already saved dossier")

            status, headers, body = request(query={"tab": "inspection"}, accept="text/html",
                data={**controls(), "action": "save_element", "next_step": "defects",
                      "entity": {"code": "GEVEL-01", "name": "Fictieve gevel", "classification": "21", "source_element_id": 101,
                                 "zone_id": 1001, "zone": "Voorgevel", "discipline": "Bouwkundig",
                                 "quantity": 100, "unit": "m2", "inspection_coverage": "inspected",
                                 "condition_score": 4, "condition_verified": True, "inspection_date": "2026-12-09",
                                 "inspector": "Fictieve inspecteur", "norm_reference": "Eigen inspectiebeoordeling; normbron geregistreerd"}})
            demand(status == 303, "Save and continue inventory failed")
            inventory_next = urlsplit(headers["Location"])
            inventory_query = {key: values[0] for key, values in parse_qs(inventory_next.query).items()}

            def persisted():
                return json.loads(db.execute("SELECT payload FROM office_maintenance_dossiers WHERE building_id=10").fetchone()[0])

            element = persisted()["elements"][0]["id"]
            demand(inventory_next.fragment == "mjop-inspection-workspace" and inventory_query["part"] == element
                   and inventory_query["tab"] == "inspection" and inventory_query["edit"] == "new-defect:" + element,
                   "Inventory continuation did not use the saved physical part")
            status, _, page = request(query=inventory_query, accept="text/html")
            demand(status == 200 and b'data-mjop-step="defects" open' in page
                   and b'name="next_step" value="measures"' in page and b"CI brongebrek" in page,
                   "Saved inventory cannot open contextual defect editor and library")
            fields = controls()
            before_revision = int(fields["revision"])
            status, _, _ = request(data={**fields, "action": "save_element", "entity": {
                "code": "CROSS-BUILDING", "name": "Verkeerd gekoppeld", "source_element_id": 201}})
            demand(status in (400, 403, 422), "Foreign building's source element accepted")
            demand(int(controls()["revision"]) == before_revision, "Rejected reference incremented revision")
            status, headers, body = request(query={"tab": "inspection", "part": element}, accept="text/html",
                data={**controls(), "action": "save_defect", "next_step": "measures",
                      "entity": {"element_id": element, "code": "CI-SCHEUR", "description": "Fictieve scheurvorming", "severity": "serieus",
                                "intensity": "gevorderd", "extent_percent": 12, "observed_quantity": 12,
                                "reference_quantity": 100, "risk": "high", "latest_year": 2027, "photo_document_id": 100,
                                "photo_caption": "Fictieve foto voor de technische controle"}})
            demand(status == 303, "Save and continue defect failed")
            defect = persisted()["defects"][0]["id"]
            defect_next = urlsplit(headers["Location"])
            defect_query = {key: values[0] for key, values in parse_qs(defect_next.query).items()}
            demand(defect_next.fragment == "mjop-inspection-workspace" and defect_query["part"] == element
                   and defect_query["edit"] == "new-measure-for-defect:" + defect,
                   "Defect continuation did not retain the saved defect")
            status, _, page = request(query=defect_query, accept="text/html")
            demand(status == 200 and b'data-mjop-step="measures" open' in page and b"CI bronactiviteit" in page
                   and ('value="' + defect + '" selected').encode() in page,
                   "Saved defect cannot open linked measure editor and library")

            # Source choices are read-only previews using real building/defect context.
            saved_before_reference = persisted()
            revision_before_reference = controls()["revision"]
            status, _, body = request(query={"tab": "inspection", "reference_pick": "21"}, accept="text/html")
            demand(status == 200 and b"data-mjop-catalogue-search" in body and body.count(b"data-mjop-step=") == 3
                   and b"Bouwdelenbibliotheek" in body and b'CI bronbouwdeel &lt;script&gt;' in body
                   and b'name="entity[classification]" value="21"' in body and b'name="entity[code]" value=""' in body
                   and b'CI bronbouwdeel <script>' not in body, "Building part source preview is missing or unsafe")
            status, _, body = request(query={"tab": "defects", "reference_element": element, "reference_pick": "CI-BRON-D"}, accept="text/html")
            demand(status == 200 and b'data-mjop-step="defects" open' in body and b"data-mjop-catalogue-search" in body
                   and b"CI brongebrek" in body and b"CI-VERKEERD-D" not in body
                   and b'name="entity[code]" value="CI-BRON-D"' in body
                   and b'name="entity[extent_percent]" value=""' in body, "Defect category filter or unassessed fields incorrect")
            status, _, body = request(query={"tab": "defects", "reference_element": element, "reference_pick": "CI-VERKEERD-D"}, accept="text/html")
            demand(status == 200 and b"Bronbibliotheek of selectie niet beschikbaar" in body
                   and b'name="entity[code]" value="CI-VERKEERD-D"' not in body, "Unrelated defect copied")
            measure_query = {"tab": "measures", "reference_element": element, "reference_defect": defect, "reference_pick": "CI-BRON-M"}
            status, _, body = request(query=measure_query, accept="text/html")
            demand(status == 200 and b'data-mjop-step="measures" open' in body and b"data-mjop-catalogue-search" in body
                   and b"CI bronactiviteit" in body and b"CI-LOS-M" not in body
                   and b'name="entity[unit_cost_euros]" value=""' in body and b'name="entity[vat_percent]" value=""' in body
                   and b'name="entity[first_year]" value=""' in body and b'name="entity[cycle_years]" value="8"' in body
                   and ('value="' + defect + '" selected').encode() in body, "Activity source preview invents values or drops defect")
            status, _, body = request(2, query=measure_query, accept="text/html")
            demand(status == 200 and b"Activiteitenbibliotheek" not in body and b"CI bronactiviteit" not in body, "Read-only operator receives source selection")
            status, _, body = request(query={"tab": "inspection", "edit": "new-measure-for-defect:" + defect}, accept="text/html")
            demand(status == 200 and b"Kies uit de bronbibliotheek" in body and ("reference_defect=" + defect).encode() in body,
                   "Existing matrix editor cannot open contextual library")
            demand(b"Conditie, risico en prioriteit" in body and b"Prioriteitenlijst op geregistreerd risico" in body,
                   "Condition-risk overview missing")
            status, _, _ = request(data={**controls(), "action": "save_measure", "entity": {"element_id": element, "defect_id": defect,
                "description": "CI lege raming", "kind": "herstel", "quantity": 1, "unit": "m2", "unit_cost_euros": "",
                "vat_percent": "", "first_year": 2027, "cycle_years": 8}})
            demand(status == 422, "Blank measure cost or VAT accepted as zero")
            demand(persisted() == saved_before_reference and controls()["revision"] == revision_before_reference,
                   "Reference previews or rejected blank cost modified dossier")
            print("OFFICE_MJOP_REFERENCE_HTTP_PASS")

            # Source-backed advice is a preview only, through the real authenticated inspection endpoint.
            rule_id = "b" * 32
            rule_content = json.dumps({"schema": "mjop_advice_v1", "classification": "21", "defect_code": "CI-SCHEUR",
                "material": "Fictief metselwerk", "description": "CI bronmaatregel", "kind": "herstel",
                "cycle_years": 10, "cycle_basis": "maintenance", "building_year_fallback": False,
                "unit": "m2", "unit_cost_cents": 12345, "price_year": 2027, "price_kind": "estimate"})
            rule_hash = sha256(rule_content.encode()).hexdigest()
            db.execute("INSERT INTO office_ai_knowledge_revisions VALUES (?,1,'project','1','inspection','CI onderhoudsregel',?,'Fictieve bron',?,'8','approved','9','2026-12-10')",
                       (rule_id, rule_content, rule_hash))
            db.commit()
            advice_query = {"tab": "inspection", "edit": "new-measure-for-defect:" + defect,
                            "knowledge_project": "1", "knowledge_domain": "inspection",
                            "knowledge_source": rule_id + ":1:" + rule_hash}
            preview_query = {**advice_query, "advice_preview": "1", "advice_material_confirm": "1",
                             "advice_basis": "maintenance", "advice_year": "2020"}
            before_advice = persisted()
            revision_before_advice = controls()["revision"]
            matches = {k: v for k, v in advice_query.items() if k != "knowledge_source"}
            status, _, page = request(query=matches, accept="text/html")
            demand(status == 200 and page.count(b"Voorstel bekijken") == 1
                   and b"CI bronmaatregel" in page and b"Elke 10 jaar" in page and b"Onderhoudsraming" in page and b"2027" in page
                   and (rule_hash + "#mjop-advice").encode() in page
                   and b"unit_cost_cents" not in page and b"123,45" not in page, "Suggestion missing or unconfirmed cost exposed")
            status, _, page = request(query={**matches, "edit": "new-measure:" + element}, accept="text/html")
            demand(status == 200 and b"Voorstel bekijken" not in page and b"CI bronmaatregel" not in page,
                   "Defect rule suggested without a defect")
            import re
            activity = re.search(rb'knowledge_activity=([a-f0-9]{64}-[0-9]+)#mjop-rule', page)
            demand(activity and b"CI-LOS-M" not in page, "Missing or unrelated knowledge activity")
            token = activity.group(1).decode()
            count_before = db.execute("SELECT COUNT(*) FROM office_ai_knowledge_revisions").fetchone()[0]
            status, _, page = request(query={**matches, "knowledge_activity": token}, accept="text/html")
            demand(status == 200 and b'MY REV activiteit CI-BRON-M' in page
                   and b'name="knowledge_rule[classification]" maxlength="100" value="21"' in page
                   and b'name="knowledge_rule[unit]" maxlength="30" value="m2"' in page
                   and b'name="knowledge_rule[cycle_years]" value="8"' in page
                   and b'name="knowledge_rule[material]" maxlength="180" value=""' in page
                   and b'name="knowledge_rule[defect_code]" maxlength="100" value=""' in page
                   and b'name="knowledge_rule[unit_cost_euros]" inputmode="decimal" maxlength="14" value=""' in page,
                   "Activity lost source values or inferred unsupported fields")
            status, _, page = request(query={**matches, "knowledge_activity": "bad-" + token}, accept="text/html")
            demand(status == 200 and b"Activiteit gewijzigd" in page and b'MY REV activiteit CI-BRON-M' not in page,
                   "Stale activity accepted")
            demand(db.execute("SELECT COUNT(*) FROM office_ai_knowledge_revisions").fetchone()[0] == count_before,
                   "Preview wrote knowledge")
            demand(persisted() == before_advice, "Suggestion modified dossier")
            status, _, body = request(query=advice_query)
            demand(status == 200 and json.loads(body)["maintenance_advice"]["calculated"] is False,
                   "Unconfirmed source produced advice")
            status, _, body = request(query=preview_query)
            demand(status == 200, "Advice route failed")
            advice = json.loads(body)["maintenance_advice"]
            demand(advice["recommended_year"] == 2027 and advice["cycle_due"] == 2030
                   and advice["unit_cost_cents"] == 12345 and advice["source"]["sha256"] == rule_hash,
                   "Actual advice endpoint loses technical deadline, cycle or exact source price")
            status, _, body = request(query=preview_query, accept="text/html")
            demand(status == 200 and b"Concept" in body and b"Voorgesteld uitvoeringsjaar" in body
                   and b"123 euro / m2" in body and b'name="action" value="save_measure"' in body,
                   "Advice not rendered beside existing measure form")
            # Transfer only into the existing unsaved editor, with exact source and current revision.
            takeover_query = {**preview_query, "advice_takeover": "1", "advice_revision": str(revision_before_advice)}
            status, _, body = request(query=takeover_query)
            draft = json.loads(body)["advice_draft_fields"]
            demand(status == 200 and draft["description"] == "CI bronmaatregel" and draft["first_year"] == 2027
                   and draft["unit_cost_euros"] == "123.45" and draft["quantity"] == "" and draft["vat_percent"] == ""
                   and rule_hash in draft["source"], "Transfer invents values or loses exact source cents")
            status, _, body = request(query=takeover_query, accept="text/html")
            demand(status == 200 and b"Conceptadvies overgenomen" in body and b"CI bronmaatregel</textarea>" in body
                   and b'name="entity[unit_cost_euros]" value="123.45"' in body
                   and b'name="entity[quantity]" value=""' in body and b'name="entity[vat_percent]" value=""' in body,
                   "Existing measure editor does not receive editable draft fields")
            status, _, body = request(query={**takeover_query, "advice_revision": "0"})
            demand(status == 200 and "advice_draft_fields" not in json.loads(body), "Stale advice revision accepted")
            status, _, body = request(query={**takeover_query, "advice_material_confirm": "0"})
            demand(status == 200 and "advice_draft_fields" not in json.loads(body), "Unconfirmed advice transferred")
            demand(request(2, query=takeover_query)[0] == 404, "Unauthorized actor can transfer advice")
            status, _, body = request(query={**preview_query, "advice_material_confirm": "0"})
            demand(status == 200 and not json.loads(body)["maintenance_advice"]["available"],
                   "Applicability confirmation bypassed")
            demand(request(2, query=preview_query)[0] == 404, "Unauthorized knowledge reader can see advice")
            # Legacy untyped prices remain readable as source evidence but cannot populate MJOP estimates.
            legacy_rule_id = "c" * 32
            legacy_rule = json.loads(rule_content)
            legacy_rule.pop("price_kind")
            legacy_content = json.dumps(legacy_rule)
            legacy_hash = sha256(legacy_content.encode()).hexdigest()
            db.execute("INSERT INTO office_ai_knowledge_revisions VALUES (?,1,'project','1','inspection','CI legacy prijsbron',?,'Fictieve legacy bron',?,'8','approved','9','2026-12-10')",
                       (legacy_rule_id, legacy_content, legacy_hash))
            db.commit()
            legacy_matches = {**matches, "knowledge_source": legacy_rule_id + ":1:" + legacy_hash}
            status, _, page = request(query=legacy_matches, accept="text/html")
            demand(status == 200 and b"Oude bronprijs niet geclassificeerd" in page,
                   "Legacy price is not clearly labelled as unclassified")
            legacy_preview = {**preview_query, "knowledge_source": legacy_rule_id + ":1:" + legacy_hash}
            status, _, body = request(query=legacy_preview)
            demand(status == 200, "Legacy advice preview failed")
            legacy_advice = json.loads(body)["maintenance_advice"]
            demand(legacy_advice["unit_cost_cents"] is None and legacy_advice["price_kind"] is None,
                   "Legacy untyped price was used as a maintenance estimate")
            legacy_takeover = {**legacy_preview, "advice_takeover": "1", "advice_revision": str(revision_before_advice)}
            status, _, body = request(query=legacy_takeover)
            legacy_draft = json.loads(body)["advice_draft_fields"]
            demand(status == 200 and legacy_draft["unit_cost_euros"] == "" and legacy_draft["source"] == "",
                   "Legacy untyped price was transferred into a maintenance estimate")
            db.execute("UPDATE office_ai_knowledge_revisions SET status='withdrawn' WHERE knowledge_id=?", (rule_id,))
            db.commit()
            status, _, body = request(query=preview_query)
            demand(status == 200 and "maintenance_advice" not in json.loads(body), "Withdrawn rule can generate advice")
            status, _, body = request(query=takeover_query)
            demand(status == 200 and "advice_draft_fields" not in json.loads(body), "Withdrawn rule can populate draft")
            demand(persisted() == before_advice and controls()["revision"] == revision_before_advice,
                   "Advice request changed stored dossier")
            print("MAINTENANCE_SOURCE_BACKED_ADVICE_HTTP=PASS")
            save("save_allocation", {"name": "Fictieve verdeelsleutel", "members": [
                {"id": "woning-a", "name": "Woning A", "weight": 60},
                {"id": "woning-b", "name": "Woning B", "weight": 40}]})
            allocation = persisted()["allocation_keys"][0]["id"]
            save("save_measure", {"element_id": element, "defect_id": defect, "description": "Fictief gevelherstel",
                                 "kind": "herstel", "quantity": 1, "unit": "post", "unit_cost_euros": "1000,00",
                                 "vat_percent": "21,00", "first_year": 2027, "latest_year": 2027, "mandatory": True,
                                 "allocation_key_id": allocation, "source": "Fictieve prijs, uitsluitend test"})
            measure = persisted()["measures"][0]["id"]
            save("save_scenario", {"name": "Fictieve spreidingsproef", "mode": "balanced", "year_shift": 1,
                                  "annual_budget_euros": "500,00", "description": "Urgente maatregel mag niet worden uitgesteld",
                                  "measure_overrides": [{"measure_id": measure, "enabled": True, "cost_factor_percent": "100,00"}]})
            # The Twinq download uses the real session, ACL, CSRF, revision
            # and source measures. It is not a report issuance or DB mutation.
            fields = controls()
            export_data = {**fields, "action": "export_twinq",
                           "twinq_objectcode": "CI-001",
                           "twinq_fund_default": "10 - Verhuurder",
                           "twinq_funds": {measure: "20 - Huurder"}}
            status, headers, xml_bytes = request(data=export_data, accept="application/xml")
            demand(status == 200 and "application/xml" in headers.get("Content-Type", "")
                   and headers.get("Content-Disposition", "").endswith('.xml"'),
                   f"Twinq download is not an XML attachment: {status} {xml_bytes[:450]!r}")
            root = ET.fromstring(xml_bytes)
            rows = root.findall("TTWinq")
            demand(root.tag == "NewDataSet" and len(rows) == 1
                   and rows[0].findtext("objectcode") == "CI-001"
                   and rows[0].findtext("groepscode") == "21"
                   and rows[0].findtext("prijs") == "1210.0000"
                   and rows[0].findtext("han_prijs") == "1000.00"
                   and rows[0].findtext("han_btwtarief") == "H"
                   and rows[0].findtext("han_fonds") == "20 - Huurder",
                   "Real authenticated Twinq XML download loses field mapping, VAT or fund")
            demand(controls()["revision"] == fields["revision"],
                   "A Twinq download must never change MJOP revision")
            demand(request(actor=2, data=export_data, accept="application/xml")[0] == 403,
                   "Read-only operator can export Twinq data through another session")
            demand(request(data={**export_data, "csrf_token": "invalid"}, accept="application/xml")[0] == 403,
                   "Twinq download bypasses CSRF")
            demand(request(data={**export_data, "revision": "-1"}, accept="application/xml")[0] == 422,
                   "Twinq download accepts an invalid revision")
            demand(request(data={**export_data, "revision": "0"}, accept="application/xml")[0] == 409,
                   "Twinq export ignores stale dossier revision")
            demand(request(data={**export_data, "twinq_objectcode": ""}, accept="application/xml")[0] == 422,
                   "Twinq export accepts a missing external objectcode")
            status, _, export_page = request(query={"tab": "reports"}, accept="text/html")
            demand(status == 200 and b"twinq_objectcode" in export_page
                   and b"Twinq XML downloaden" in export_page,
                   "Reports screen has no Twinq export form")
            print("MAINTENANCE_TWINQ_AUTHENTICATED_XML_HTTP=PASS")
            # The report workspace has a single scope form. All manager actions
            # share its exact inputs; readers retain the read-only GET form.
            class ReportForms(HTMLParser):
                def __init__(self):
                    super().__init__()
                    self.forms = []
                    self.current = None

                def handle_starttag(self, tag, attrs):
                    attrs = dict(attrs)
                    if tag == "form":
                        self.current = {"attrs": attrs, "fields": [], "buttons": [], "values": {}}
                        self.forms.append(self.current)
                    elif self.current is not None:
                        if tag in ("input", "select") and "name" in attrs:
                            self.current["fields"].append(attrs["name"])
                            if tag == "input":
                                self.current["values"][attrs["name"]] = attrs.get("value", "")
                        if tag == "button" and "name" in attrs:
                            self.current["buttons"].append((attrs["name"], attrs.get("value")))

                def handle_endtag(self, tag):
                    if tag == "form":
                        self.current = None

            def report_form(page):
                parsed = ReportForms()
                parsed.feed(page.decode())
                forms = [f for f in parsed.forms if "mjop-report-form" in f["attrs"].get("class", "").split()]
                demand(len(forms) == 1, "Report selection form is missing or duplicated")
                demand(sum(f["fields"].count("scope[year_from]") for f in parsed.forms) == 1,
                       "Report period input is duplicated")
                return forms[0]

            form = report_form(export_page)
            demand(form["attrs"]["method"] == "post", "Manager form is not POST")
            demand(set(form["buttons"]) == {("action", "preview_html"), ("action", "preview_pdf"),
                   ("action", "preview_csv"), ("action", "edit_report_text"), ("action", "issue_report")}, "Report actions are incomplete")
            demand(form["fields"].count("scenario_id") == 1 and
                   all(form["fields"].count("scope[" + k + "]") == 1 for k in
                       ("zone", "element_id", "discipline", "allocation_key_id", "member_id", "year_from", "year_to")),
                   "Report selection is missing or duplicated")
            demand(b'mjop-report-preview' in export_page and b'mjop-export-panel' in export_page,
                   "Report preview or collapsible export is missing")
            before = controls()["revision"]
            count = db.execute("SELECT COUNT(*) FROM office_maintenance_reports").fetchone()[0]
            posted = {"csrf_token": form["values"]["csrf_token"], "revision": form["values"]["revision"],
                      "scenario_id": "basis", "scope": {"year_from": 2027, "year_to": 2031},
                      "form_complete": "1"}
            for fmt, accept_type in (("html", "text/html"), ("pdf", "application/pdf"), ("csv", "text/csv")):
                status, headers, _ = request(query={"tab": "reports"}, data={**posted, "action": "preview_" + fmt},
                                             accept="text/html")
                demand(status == 303, "Report preview did not redirect")
                location = urlsplit(headers["Location"])
                query = {key: values[0] for key, values in parse_qs(location.query).items()}
                demand(location.path == "/office-test/onderhoud" and query.get("format") == fmt
                       and query.get("view") == "report" and query.get("scenario_id") == "basis"
                       and query.get("scope[year_from]") == "2027" and query.get("scope[year_to]") == "2031"
                       and "csrf_token" not in query, "Report action loses selected scope or exposes CSRF")
                status, _, result = request(query=query, accept=accept_type)
                demand(status == 200 and result, "Selected report format cannot be opened")
                if fmt == "html":
                    assert_year_matrix(result, measure, 121000, "Shared report selection", 2027, 2031)
                elif fmt == "pdf":
                    demand(result.startswith(b"%PDF-"), "Shared PDF action is not a PDF")
            demand(controls()["revision"] == before and
                   db.execute("SELECT COUNT(*) FROM office_maintenance_reports").fetchone()[0] == count,
                   "Preview/download unexpectedly changed dossier or report versions")
            demand(request(query={"tab": "reports"}, data={**posted, "csrf_token": "", "action": "preview_html"})[0] == 403,
                   "Manager report POST bypasses CSRF")
            status, _, read_page = request(2, query={"tab": "reports"}, accept="text/html")
            reader = report_form(read_page)
            demand(status == 200 and reader["attrs"]["method"] == "get"
                   and set(reader["buttons"]) == {("format", "html"), ("format", "pdf"), ("format", "csv")}
                   and "csrf_token" not in reader["fields"] and b"twinq_objectcode" not in read_page,
                   "Reader report form loses read access or gains write/export privileges")
            print("MAINTENANCE_SHARED_REPORT_FORM_HTTP=PASS")


            fields = controls()
            demand(request(data={**fields, "action": "save_scenario", "expected_override_count": 1,
                                 "entity": {"name": "Ontbrekende scenarioregel", "mode": "custom"}})[0] == 422,
                   "A scenario with a missing submitted measure row was accepted")
            demand(controls()["revision"] == fields["revision"], "Rejected truncated scenario changed the dossier")
            calculated = data_state()["plan"]
            demand(calculated["summary"]["total_cents"] == 121000, "HTTP plan lost the exact VAT-inclusive cost")
            demand(calculated["summary"]["average_annual_cents"] == 12100, "Average annual costs are incorrect")
            demand(calculated["summary"]["required_annual_contribution_cents"] == 121000,
                   "Capitalization mistakes average costs for the first-year funding requirement")
            demand(sorted(row["cents"] for row in calculated["allocations"]) == [48400, 72600],
                   "60/40 allocation does not reconcile to the planned costs")
            for tab in ("overview", "inspection", "defects", "measures", "planning", "scenarios", "factors", "allocation", "capitalisation", "reports"):
                status, _, page = request(query={"tab": tab}, accept="text/html")
                demand(status == 200 and b"<h1" in page, f"Workbench tab does not render: {tab}")
                demand(b'data-mjop-standalone="1"' in page and b'class="mjop-app-header"' in page
                       and b'>Naar Office</a>' in page and b'>Alle onderhoudsplannen</a>' in page
                       and b'class="office-shell"' not in page, f"Workbench loses standalone context: {tab}")
                if tab == "planning":
                    assert_year_matrix(page, measure, 121000, "Planning tab")
            # Choosing visible years never edits the stored horizon or scenario timing.
            period = {"scope[year_from]": "2027", "scope[year_to]": "2031"}
            range_revision = controls()["revision"]
            status, _, body = request(2, query={"view": "data", **period})
            selected = json.loads(body)["plan"]
            demand(status == 200 and selected["period"] == {"from": 2027, "to": 2031, "years": 5,
                   "filtered": True, "label": "2027–2031"}, "Selected reporting period is not retained")
            demand([row["year"] for row in selected["years"]] == list(range(2027, 2032))
                   and selected["summary"]["total_cents"] == 121000
                   and selected["summary"]["average_annual_cents"] == 24200,
                   "Period totals/average do not include all five selected years")
            demand(selected["settings"]["horizon"] == 10 and selected["fund_scope"] == "partial_costs_only"
                   and selected["summary"]["required_annual_contribution_cents"] is None,
                   "A display period changes the saved horizon or claims whole-building reserves")
            status, _, selected_html = request(2, query={"tab": "planning", **period}, accept="text/html")
            demand(status == 200 and b'data-mjop-period' in selected_html, "Workbench period selector is absent")
            assert_year_matrix(selected_html, measure, 121000, "Five-year planning", 2027, 2031)
            for invalid in (
                {"scope[year_from]": "2027"},
                {"scope[year_from]": "2031", "scope[year_to]": "2027"},
                {"scope[year_from]": "2026", "scope[year_to]": "2031"},
                {"scope[year_from]": "2027", "scope[year_to]": "2037"},
                {"scope[year]": "2027", **period},
            ):
                demand(request(2, query={"view": "data", **invalid})[0] == 422, "Invalid period silently accepted")
            demand(controls()["revision"] == range_revision and persisted()["settings"]["horizon"] == 10,
                   "Reading/reporting a period changes the saved dossier")
            status, _, body = request(building=None, query={"view": "data"})
            portfolio = json.loads(body)
            demand(status == 200 and [int(row["building"]["id"]) for row in portfolio["rows"]] == [10]
                   and portfolio["total_cents"] == 121000, "Portfolio leaks inaccessible buildings or miscounts their costs")
            demand(request(building=None, query={"buildings[]": "20"})[0] in (403, 404), "Portfolio selection bypasses building rights")
            status, _, portfolio_workspace = request(2, building=None, accept="text/html")
            demand(status == 200 and b'data-mjop-standalone="1"' in portfolio_workspace
                   and b'href="/office-test/onderhoud?building_id=10"' in portfolio_workspace
                   and b'>Naar Office</a>' in portfolio_workspace and b'class="office-shell"' not in portfolio_workspace,
                   "Portfolio is not a standalone workspace with the authorized building selection")
            status, _, portfolio_html = request(2, building=None, query={"view": "report"}, accept="text/html")
            demand(status == 200, "Reader cannot open the portfolio HTML report")
            demand(b'data-mjop-standalone="1"' not in portfolio_html and b'class="mjop-app-header"' not in portfolio_html, "Report includes workspace controls")
            assert_year_matrix(portfolio_html, measure, 121000, "Portfolio report")
            status, _, body = request(2, building=None, query={"view": "data", **period})
            selected_portfolio = json.loads(body)
            demand(status == 200 and selected_portfolio["total_cents"] == 121000
                   and [row["year"] for row in selected_portfolio["years"]] == list(range(2027, 2032))
                   and len(selected_portfolio["rows"][0]["plan"]["years"]) == 10,
                   "Portfolio period selection replans buildings or loses selected totals")
            status, _, html = request(2, building=None, query={"view": "report", **period}, accept="text/html")
            demand(status == 200, "Selected portfolio report failed")
            assert_year_matrix(html, measure, 121000, "Five-year portfolio", 2027, 2031)
            status, headers, pdf = request(2, building=None, query={"view": "report", "format": "pdf"}, accept="application/pdf")
            demand(status == 200 and pdf.startswith(b"%PDF-") and "application/pdf" in headers.get("Content-Type", ""),
                   "Reader cannot download the portfolio report as a real PDF")
            status, _, body = request(query={"view": "data", "scope[zone]": "Voorgevel"})
            partial = json.loads(body)["plan"]
            demand(status == 200 and partial["fund_scope"] == "partial_costs_only"
                   and partial["summary"]["required_annual_contribution_cents"] is None,
                   "A zone report presents the whole building's reserve as its own funding")
            # A selected allocation key keeps its costs; a member selection shows
            # only that member's exact allocated share, with no building reserve.
            status, _, body = request(2, query={"view": "data", "scope[allocation_key_id]": allocation})
            key_plan = json.loads(body)["plan"]
            demand(status == 200 and key_plan["summary"]["total_cents"] == 121000
                   and sorted(row["cents"] for row in key_plan["allocations"]) == [48400, 72600],
                   "Allocation-key report does not reconcile with the complete cost split")
            for member, expected, label, estimate in (("woning-a", 72600, "Woning A", 700), ("woning-b", 48400, "Woning B", 500)):
                selection = {"scope[allocation_key_id]": allocation, "scope[member_id]": member}
                status, _, body = request(2, query={"view": "data", **selection})
                demand(status == 200, f"Member scope failed: {member} {status} {body[:500]!r}")
                member_plan = json.loads(body)["plan"]
                demand(member_plan["summary"]["total_cents"] == expected
                       and sum(row["total_cents"] for row in member_plan["years"]) == expected
                       and [(row["member_id"], row["cents"]) for row in member_plan["allocations"]] == [(member, expected)],
                       f"Member report has an incorrect cost share or another member's cost: {member}")
                demand(member_plan["scope_labels"]["member_id"] == label, "Member report lost its human-readable scope")
                demand(member_plan["fund_scope"] == "partial_costs_only"
                       and all(member_plan["summary"][field] is None for field in (
                           "required_annual_contribution_cents", "closing_balance_cents", "minimum_balance_cents", "funding_gap_cents"))
                       and all(all(year.get(field) is None for field in (
                           "opening_balance_cents", "contribution_cents", "interest_cents", "closing_balance_cents"))
                               for year in member_plan["years"]),
                       "Member cost report wrongly includes the building's capitalization")
                status, _, html = request(2, query={"view": "report", "format": "html", **selection}, accept="text/html")
                expected_euros = f"€ {estimate}".encode()
                demand(status == 200 and label.encode() in html and expected_euros in html
                       and b"<th>Beginreserve</th>" not in html and b"<th>Eindreserve</th>" not in html,
                       "Member HTML report loses the selected share or renders a building-reserve table")
                assert_year_matrix(html, measure, expected, f"Member report {member}")
                status, headers, pdf = request(2, query={"view": "report", "format": "pdf", **selection}, accept="application/pdf")
                demand(status == 200 and pdf.startswith(b"%PDF-") and "application/pdf" in headers.get("Content-Type", ""),
                       f"Member report PDF failed after horizontal matrix rendering: {member}")
            for invalid in (
                {"scope[allocation_key_id]": "unknown-key"},
                {"scope[allocation_key_id]": allocation, "scope[member_id]": "unknown-member"},
                {"scope[member_id]": "woning-a"},
            ):
                demand(request(2, query={"view": "data", **invalid})[0] == 422,
                       "Invalid allocation-key/member scope was silently accepted")

            # A report must preserve the exact saved revision, even after later edits.
            fields = controls()
            issued_revision = int(fields["revision"])
            status, _, body = request(data={**fields, "action": "issue_report", "scenario_id": "basis"})
            demand(status in (200, 201, 303), f"Report issue failed: {status} {body[:700]!r}")
            row = db.execute("SELECT report_id,dossier_revision,snapshot,sha256 FROM office_maintenance_reports WHERE building_id=10").fetchone()
            demand(row is not None and row[1] == issued_revision, "Report is not linked to the saved revision")
            report_id, _, snapshot, digest = row
            demand(sha256(snapshot.encode()).hexdigest() == digest, "Report snapshot integrity mismatch")
            saved_snapshot = json.loads(snapshot)
            narrative = saved_snapshot["narrative"]
            demand(narrative["version"] == 1 and "2027" in narrative["intro"]
                   and "inclusief btw" in narrative["financial"] and "1.200" in narrative["financial"]
                   and "Aanbevolen vervolgstappen" in narrative["conclusion"],
                   "Issued narrative does not reflect the selected frozen planning")
            demand(saved_snapshot["dossier"]["measures"][0]["unit_cost_cents"] == 100000, "Report lost exact input costs")
            captured = saved_snapshot["photos"][0]
            demand(captured["status"] == "ready" and captured["document_id"] == 100
                   and captured["caption"] == "Fictieve foto voor de technische controle"
                   and b64decode(captured["data_base64"], validate=True) == photo_bytes
                   and captured["sha256"] == photo_sha, "Report does not freeze its authorized photograph and caption")
            status, _, html = request(2, query={"report": report_id, "format": "html"}, accept="text/html")
            demand(status == 200 and b"Fictieve MJOP HTTP-proef" in html and b"NEN 2767" in html, "Reader cannot open the fixed NEN report")
            demand(b"<svg" in html, "Professional report has no vector charts")
            demand(b"Conclusie en vervolgadvies" in html and narrative["financial"].encode() in html,
                   "HTML omits the frozen report narrative")
            demand(b"data:image/jpeg;base64," in html and captured["caption"].encode() in html,
                   "HTML report omits its real frozen photograph or caption")
            assert_year_matrix(html, measure, 121000, "Issued building report")
            status, headers, pdf = request(2, query={"report": report_id, "format": "pdf"}, accept="application/pdf")
            demand(status == 200 and pdf.startswith(b"%PDF-") and "application/pdf" in headers.get("Content-Type", ""), "Fixed report PDF download failed")
            demand(b"/Subtype /Image" in pdf and b"/DCTDecode" in pdf, "PDF report contains no actual embedded photograph")
            demand(b"Conclusie en vervolgadvies" in pdf and b"Technische beoordeling" in pdf,
                   "PDF omits the frozen narrative chapters")
            demand(request(3, query={"report": report_id, "format": "html"})[0] in (403, 404), "Report leaks to another project's operator")
            demand(request(1, building=20, query={"report": report_id, "format": "pdf"})[0] in (403, 404), "Report ID bypasses building access")
            fields = controls()
            status, _, body = request(data={**fields, "action": "issue_report", "scenario_id": "basis",
                                           "scope": {"year_from": 2027, "year_to": 2031}})
            demand(status == 200, "Issuing a selected period failed")
            period_report_id = json.loads(body)["report_id"]
            period_snapshot = json.loads(db.execute("SELECT snapshot FROM office_maintenance_reports WHERE report_id=?",
                                                    (period_report_id,)).fetchone()[0])
            demand(period_snapshot["scope"] == {"year_from": 2027, "year_to": 2031}
                   and period_snapshot["plan"]["summary"]["average_annual_cents"] == 24200,
                   "Issued report loses the chosen period or average")
            status, _, html = request(2, query={"report": period_report_id, "format": "html",
                                               "scope[year_from]": "2027", "scope[year_to]": "2036"}, accept="text/html")
            demand(status == 200, "Selected fixed report cannot be read")
            assert_year_matrix(html, measure, 121000, "Immutable selected period", 2027, 2031)
            demand("2027–2031" in period_snapshot["narrative"]["intro"]
                   and "geen afzonderlijke reservefondsbehoefte" in period_snapshot["narrative"]["financial"],
                   "Narrative loses period or claims whole-building fund for a selected period")
            editor_query = {"tab":"reports","edit":"report-text","scope[year_from]":"2027","scope[year_to]":"2031"}
            status, _, editor_body = request(query=editor_query)
            demand(status==200, "Text editor not available")
            editor = json.loads(editor_body)["report_text_editor"]
            editorial = {**controls(), "scenario_id":"basis","scope":{"year_from":2027,"year_to":2031},
                         "form_complete":"1","report_text_context":editor["context"],
                         "report_text":{**editor["chapters"],"technical":"CI toelichting <veilig>"},
                         "report_text_reviewed":"1"}
            before_text=controls()["revision"]
            reports_before_text=db.execute("SELECT COUNT(*) FROM office_maintenance_reports").fetchone()[0]
            status, _, html = request(query={"tab":"reports"},data={**editorial,"action":"preview_edited_html"},accept="text/html")
            demand(status==200 and b"CI toelichting &lt;veilig&gt;" in html,"Edited report preview missing escaped text")
            demand(request(query={"tab":"reports"},data={**editorial,"action":"preview_edited_html","report_text_reviewed":"0"})[0]==422,"Unreviewed edited text accepted")
            demand(request(2,query=editor_query)[0]==200 and "report_text_editor" not in json.loads(request(2,query=editor_query)[2]),"Read-only actor receives editor")
            demand(request(query={"tab":"reports"},data={**editorial,"action":"preview_edited_html","scope":{"year_from":2027,"year_to":2032}})[0]==409,"Text preview accepts another selection")
            demand(controls()["revision"]==before_text and db.execute("SELECT COUNT(*) FROM office_maintenance_reports").fetchone()[0]==reports_before_text,"Text preview writes records")
            status, _, body = request(query={"tab":"reports"},data={**editorial,"action":"issue_edited_report"})
            demand(status==200,"Edited issuance failed")
            edited_id=json.loads(body)["report_id"]
            edited=json.loads(db.execute("SELECT snapshot FROM office_maintenance_reports WHERE report_id=?",(edited_id,)).fetchone()[0])
            demand(edited["editorial"]["chapters"]["technical"]=="CI toelichting <veilig>" and edited["narrative"]==period_snapshot["narrative"],"Issued editorial not frozen with factual narrative")
            print("MAINTENANCE_REPORT_TEXT_EDITOR_HTTP=PASS")
            print("MAINTENANCE_FROZEN_NARRATIVE_HTTP=PASS")

            # Named cost factors are saved by the real form boundary and applied
            # before VAT. Display rounding must never enter this arithmetic.
            factored = save("save_factor", {"name": "Bereikbaarheid HTTP", "target_ref": "plan",
                                           "adjustment_percent": "15,00", "enabled": True,
                                           "notes": "Fictieve onderbouwing toegangskosten"})
            plan_factor = factored["dossier"]["cost_factors"][0]["id"]
            demand(factored["dossier"]["cost_factors"][0]["factor_bps"] == 11500
                   and factored["dossier"]["measures"][0]["unit_cost_cents"] == 100000
                   and factored["plan"]["summary"]["total_cents"] == 139150,
                   "Plan factor does not preserve the source price or apply +15% before VAT")
            factored = save("save_factor", {"name": "Werkvoorbereiding HTTP", "target_ref": "measure:" + measure,
                                           "adjustment_percent": "10", "enabled": True,
                                           "notes": "Eenmaal voor deze maatregel"})
            measure_factor = factored["dossier"]["cost_factors"][1]["id"]
            occurrence = factored["plan"]["occurrences"][0]
            demand(occurrence["base_before_factors_cents"] == 100000
                   and occurrence["base_ex_vat_cents"] == 126500
                   and occurrence["total_cents"] == 153065
                   and [factor["id"] for factor in occurrence["applied_cost_factors"]] == [plan_factor, measure_factor],
                   "Plan and measure factors do not multiply once each before a single VAT application")
            for member, expected, basis in (("woning-a", 91839, 60000), ("woning-b", 61226, 40000)):
                status, _, body = request(2, query={"view": "data", "scope[allocation_key_id]": allocation,
                                                   "scope[member_id]": member})
                member_occurrence = json.loads(body)["plan"]["occurrences"][0]
                demand(status == 200 and member_occurrence["total_cents"] == expected
                       and member_occurrence["base_before_factors_cents"] == basis
                       and member_occurrence["whole_measure_base_before_factors_cents"] == 100000,
                       "Factored owner cost or its explanatory basis leaks the whole-building amount")
            fields = controls()
            for invalid_factor in ({"target_ref": "measure:unknown", "adjustment_percent": "10"},
                                   {"target_ref": "plan", "adjustment_percent": "900,01"}):
                demand(request(data={**fields, "action": "save_factor", "entity": {
                    "name": "Ongeldige factor", "enabled": True, **invalid_factor}})[0] == 422,
                       "Unknown target or excessive factor was accepted by the HTTP form")
            demand(request(2, data={**fields, "action": "save_factor", "entity": {
                "name": "Niet bevoegd", "target_ref": "plan", "adjustment_percent": "10", "enabled": True}})[0] == 403,
                   "A reader can change maintenance factors")
            demand(controls()["revision"] == fields["revision"], "Rejected factor forms changed the saved revision")
            rounded = save("save_settings", {"estimate_rounding_euros": 1, "include_vat": True})
            demand(rounded["dossier"]["settings"]["estimate_rounding_euros"] == 1
                   and rounded["plan"]["summary"]["total_cents"] == 153065,
                   "Choosing whole-euro display changes stored factor arithmetic")
            status, _, html = request(2, query={"view": "report", "format": "html"}, accept="text/html")
            demand(status == 200 and "€ 1.531".encode() in html and "1.530,65".encode() not in html,
                   "Whole-euro report still displays cost estimates with cents")
            assert_year_matrix(html, measure, 153065, "Factored whole-euro report", display_amount="1.531")
            rounded = save("save_settings", {"estimate_rounding_euros": 100, "include_vat": True})
            fields = controls()
            demand(request(data={**fields, "action": "save_settings", "entity": {
                "estimate_rounding_euros": 10, "include_vat": True}})[0] == 422,
                   "Unsupported estimate rounding was silently accepted")
            demand(controls()["revision"] == fields["revision"], "Invalid display rounding changed the saved revision")
            status, _, body = request(data={**fields, "action": "issue_report", "scenario_id": "basis"})
            demand(status == 200, "Factored report could not be issued")
            factor_report_id = json.loads(body)["report_id"]
            factor_snapshot, factor_digest = db.execute("SELECT snapshot,sha256 FROM office_maintenance_reports WHERE report_id=?",
                                                        (factor_report_id,)).fetchone()
            frozen_factors = json.loads(factor_snapshot)
            demand(sha256(factor_snapshot.encode()).hexdigest() == factor_digest
                   and frozen_factors["dossier"]["settings"]["estimate_rounding_euros"] == 100
                   and frozen_factors["plan"]["summary"]["total_cents"] == 153065
                   and [factor["factor_bps"] for factor in frozen_factors["dossier"]["cost_factors"]] == [11500, 11000],
                   "Issued report does not freeze its exact factors, result and display step together")
            status, _, html = request(2, query={"report": factor_report_id, "format": "html"}, accept="text/html")
            demand(status == 200 and "€ 1.500".encode() in html
                   and b"Bereikbaarheid HTTP" in html and b"Fictieve onderbouwing toegangskosten" in html,
                   "Issued factor report loses the rounded estimate or its factor explanation")
            assert_year_matrix(html, measure, 153065, "Issued factored report", display_amount="1.500")
            status, headers, csv_bytes = request(2, query={"report": factor_report_id, "format": "csv"}, accept="text/csv")
            csv_rows = list(csv.DictReader(io.StringIO(csv_bytes.decode("utf-8-sig")), delimiter=";"))
            demand(status == 200 and "text/csv" in headers.get("Content-Type", "") and len(csv_rows) == 1,
                   "Factored report cannot be downloaded as a single-row CSV plan")
            exported = csv_rows[0]
            demand(exported["Geïndexeerde raming EUR"] == "1500" and exported["Basis vóór factoren EUR"] == "1000"
                   and exported["Afronding EUR"] == "100" and exported["Gecombineerde factor"] == "1,2650"
                   and "Bereikbaarheid HTTP" in exported["Toegepaste factoren"]
                   and exported["Ramingsbron"] == "Fictieve prijs, uitsluitend test" and exported["Btw inbegrepen"] == "Ja"
                   and exported["Na factoren excl. btw EUR"] == "1300",
                   "CSV loses whole-euro estimates, factor basis or source traceability")
            changed = save("save_factor", {"id": plan_factor, "target_ref": "plan",
                                           "adjustment_percent": "20", "enabled": True})
            demand(changed["plan"]["summary"]["total_cents"] == 159720,
                   "Editing a factor does not recompute the current plan")
            changed = save("save_factor", {"id": measure_factor, "target_ref": "measure:" + measure,
                                           "adjustment_percent": "10", "enabled": False})
            demand(changed["plan"]["summary"]["total_cents"] == 145200
                   and [factor["id"] for factor in changed["plan"]["occurrences"][0]["applied_cost_factors"]] == [plan_factor],
                   "Disabling a recorded factor still affects current maintenance costs")
            changed = save("save_settings", {"estimate_rounding_euros": 1000, "include_vat": True})
            demand(changed["plan"]["summary"]["total_cents"] == 145200
                   and changed["dossier"]["settings"]["estimate_rounding_euros"] == 1000
                   and db.execute("SELECT snapshot,sha256 FROM office_maintenance_reports WHERE report_id=?",
                                  (factor_report_id,)).fetchone() == (factor_snapshot, factor_digest),
                   "Later factor or display changes rewrite an already issued snapshot")
            status, _, current_html = request(2, query={"view": "report", "format": "html"}, accept="text/html")
            demand(status == 200, "Current report cannot display the new thousand-euro estimate step")
            assert_year_matrix(current_html, measure, 145200, "Current thousand-euro report", display_amount="1.000")
            status, _, html = request(2, query={"report": factor_report_id, "format": "html"}, accept="text/html")
            demand(status == 200, "Earlier factor report is no longer readable")
            assert_year_matrix(html, measure, 153065, "Immutable factor amounts and display", display_amount="1.500")
            status, headers, pdf = request(2, query={"report": factor_report_id, "format": "pdf"}, accept="application/pdf")
            demand(status == 200 and pdf.startswith(b"%PDF-") and "application/pdf" in headers.get("Content-Type", "")
                   and b"1,2650" in pdf, "Issued factored PDF lost its fixed combined factor after later edits")
            status, _, body = request(2, building=None, query={"view": "data"})
            demand(status == 200 and json.loads(body)["total_cents"] == 145200,
                   "Portfolio does not use the exact current factored costs")
            demand(db.execute("SELECT snapshot,sha256 FROM office_maintenance_reports WHERE report_id=?",
                              (report_id,)).fetchone() == (snapshot, digest),
                   "Factor changes also rewrote the original report without factors")
            # The source may later disappear; an issued image is immutable. New
            # issuance must fail explicitly instead of publishing a missing image.
            photo_path.unlink()
            status, _, html = request(2, query={"report": report_id, "format": "html"}, accept="text/html")
            demand(status == 200 and captured["data_base64"].encode() in html,
                   "Deleting a source photo changes an already issued report")
            count_before = db.execute("SELECT COUNT(*) FROM office_maintenance_reports").fetchone()[0]
            demand(request(data={**controls(), "action": "issue_report", "scenario_id": "basis"})[0] == 422,
                   "A report with an unreadable linked photo is issued silently")
            demand(db.execute("SELECT COUNT(*) FROM office_maintenance_reports").fetchone()[0] == count_before,
                   "Failed photograph capture leaves a partial issued report")
            photo_path.write_bytes(photo_bytes)
            save("save_settings", {"title": "Gewijzigd dossier na rapportuitgifte"})
            demand(db.execute("SELECT snapshot FROM office_maintenance_reports WHERE report_id=?", (report_id,)).fetchone()[0] == snapshot,
                   "Editing the dossier rewrote the issued report")
            demand(b"Fictieve MJOP HTTP-proef" in request(2, query={"report": report_id, "format": "html"}, accept="text/html")[2],
                   "Issued report renders the current dossier instead of its snapshot")
            # Versioned client policy: real route, real ACL/revision and persisted assessment.
            profile = {"name": "Fictief DMJOP <beleid>", "plan_type": "dmjop",
                       "starts": dict(zip(("safety","structure","heritage","use","damage","complaints","appearance"),
                                          (1,1,3,3,4,5,7))), "pri": [1,2,2,3,3,3,4,4,4]}
            before_policy = controls()
            before_policy_plan = data_state()["plan"]
            status, _, page = request(query={"tab": "policy"}, accept="text/html")
            demand(status == 200 and page.count(b'data-mjop-policy-range') == 7
                   and page.count(b'data-ri-level=') == 21, "Nine-point policy block editor not rendered")
            demand(request(2, query={"tab": "policy"}, data={**before_policy, "action":"save_policy", "entity":profile})[0] == 403,
                   "Reader can write policy")
            invalid = {**profile, "starts": {**profile["starts"], "safety": 8}}
            demand(request(query={"tab":"policy"}, data={**before_policy, "action":"save_policy", "entity":invalid})[0] == 422,
                   "Triplet outside nine-point scale accepted")
            demand(controls()["revision"] == before_policy["revision"], "Rejected policy changed revision")
            current = save("save_policy", profile)
            profile_hash = current["dossier"]["maintenance_policy"]["active"]
            demand(current["dossier"]["maintenance_policy"]["profiles"][profile_hash] == profile, "Policy not persisted exactly")
            demand(all(current["plan"][key] == before_policy_plan[key] for key in ("summary","years","occurrences","allocations","allocation_years")),
                   "Policy silently changed existing cost plan")
            demand(request(query={"tab":"policy"}, data={**before_policy, "action":"save_policy", "entity":profile})[0] == 409,
                   "Stale policy revision accepted")
            status, _, page = request(2, query={"tab":"policy"}, accept="text/html")
            demand(status == 200 and b"Fictief DMJOP &lt;beleid&gt;" in page and b'value="save_policy"' not in page,
                   "Read-only policy leaks a write form or raw markup")
            effects = {k:"none" for k in profile["starts"]}
            effects["structure"]="medium"
            effects["appearance"]="low"
            current = save("save_defect", {"id":defect, "assessment_apply":True, "assessment_profile":profile_hash,
                                           "risk_effects":effects, "ri_override":4, "pri_override":1,
                                           "assessment_reason":"Fictieve gemotiveerde afwijking"})
            saved_assessment = current["dossier"]["defects"][0]["policy_assessment"]
            demand(saved_assessment["computed_ri"] == 2 and saved_assessment["computed_pri"] == 2
                   and saved_assessment["ri"] == 4 and saved_assessment["pri"] == 1,
                   "Server-side RI/PRI result or override lost")
            status, _, page = request(2, query={"tab":"inspection", "part":element}, accept="text/html")
            demand(status == 200 and b"RI 4" in page and b"data-mjop-part-workspace" in page
                   and ('data-mjop-selected-part="'+element+'"').encode() in page
                   and b"Gebreken, foto" in page and b"Maatregelen en planjaren" in page,
                   "Selected integrated read-only inspection does not display linked records")
            demand(b"Gebrek bewerken" not in page, "Reader gains edit action in integrated inspection")
            status, _, page = request(2, query={"view":"report","format":"html"}, accept="text/html")
            demand(status == 200 and b"RI/PRI" in page and b"Fictief DMJOP &lt;beleid&gt;" in page
                   and b"Fictieve gemotiveerde afwijking" in page,
                   "Report does not preserve the policy and manual risk explanation")
            old = controls()
            demand(request(data={**old, "action":"save_defect", "entity":{"id":defect,"assessment_apply":True,
                "assessment_profile":profile_hash,"risk_effects":effects,"pri_override":4,"assessment_reason":""}})[0] == 422,
                   "Unmotivated override accepted")
            revised = {**profile, "starts":{**profile["starts"],"structure":7}}
            current = save("save_policy",revised)
            demand(current["dossier"]["defects"][0]["policy_assessment"] == saved_assessment,
                   "Policy revision silently rewrites inspected data")
            demand(b"herbeoordeling nodig" in request(2, query={"tab":"inspection"}, accept="text/html")[2],
                   "Earlier policy not marked for explicit reassessment")
            current = save("save_policy",{"template_id":profile_hash})
            demand(current["dossier"]["maintenance_policy"]["active"] == profile_hash
                   and len(current["dossier"]["maintenance_policy"]["profiles"]) == 2,
                   "Saved profile cannot be reused")
            demand(db.execute("SELECT COUNT(*) FROM office_maintenance_dossiers WHERE building_id=20").fetchone()[0] == 0,
                   "Building policy crossed dossier boundary")
            print("MAINTENANCE_VERSIONED_RI_PRI_HTTP=PASS")
            # Policy-backed technical advice and exact one-time cost savings.
            rules = {"source":"Fictief vastgesteld beleid", "condition":[10,8,5,3,1,0],
                     "ri":[0,1,2,3,4,5,6,7,8], "pri":[0,2,4,6]}
            current = save("save_policy",{**profile,"year_rules":rules})
            year_hash = current["dossier"]["maintenance_policy"]["active"]
            current = save("save_defect",{"id":defect,"assessment_apply":True,
                                           "assessment_profile":year_hash,"risk_effects":effects})
            status, _, page = request(query={"tab":"planning"},accept="text/html")
            demand(status==200 and b"Onderbouwde technische planjaren" in page and b"Adviesjaar 2027" in page,
                   "Policy-based advice missing from planning")
            import re
            signature = re.search(rb'name="entity\[source_hash\]" value="([a-f0-9]{64})"',page)
            demand(signature is not None,"Technical advice lacks source signature")
            record = {"measure_id":measure,"source_hash":signature.group(1).decode(),"accepted_year":2027}
            fields = controls()
            demand(request(2, query={"tab":"planning"}, data={**fields,"action":"save_year_advice","entity":record})[0]==403,
                   "Reader can accept technical plan year")
            demand(request(query={"tab":"planning"},data={**fields,"action":"save_year_advice","entity":{**record,"accepted_year":2028,"reason":"test"}})[0]==422,
                   "Technical advice exceeds mandatory deadline")
            current = save("save_year_advice",record)
            demand(current["dossier"]["measures"][0]["year_advice"]["accepted_year"]==2027
                   and current["dossier"]["measures"][0]["first_year"]==2027,"Accepted advice lost")
            current = save("save_measure",{"element_id":element,"description":"Fictief schilderwerk cluster",
                           "kind":"preventief","quantity":1,"unit":"post","unit_cost_euros":"1000",
                           "vat_percent":"21","first_year":2028,"latest_year":2028,
                           "source":"Fictieve tweede raming","allocation_key_id":allocation})
            second_measure = current["dossier"]["measures"][-1]["id"]
            original_total = current["plan"]["summary"]["total_cents"]
            status, _, page = request(query={"tab":"planning"},accept="text/html")
            demand(status==200 and b"Automatisch gevonden combinatiekansen" in page
                   and b"Fictief schilderwerk cluster" in page, "Grounded combination opportunity missing")
            cluster = {"name":"CI gevelcluster","year":2027,"source":"Fictieve kostenoffertes",
                       "reason":"Schilderwerk vervroegen en steiger delen.","cycle_reason":"Eenmalig; restlevensduur beoordeeld.",
                       "combined_scaffold_euros":"150","combined_site_euros":"50","members":[
                           {"measure_id":measure,"scaffold_euros":"200","site_euros":"50"},
                           {"measure_id":second_measure,"scaffold_euros":"200","site_euros":"50"}]}
            fields = controls()
            demand(request(query={"tab":"planning"},data={**fields,"action":"save_optimization","entity":{**cluster,"year":2028}})[0]==422,
                   "Cluster delays mandatory measure")
            demand(request(2,query={"tab":"planning"},data={**fields,"action":"save_optimization","entity":cluster})[0]==403,
                   "Reader can approve cluster")
            current = save("save_optimization",cluster)
            chosen = current["dossier"]["scenarios"][-1]
            demand(chosen["optimization"]["saving_cents"]==30000
                   and current["plan"]["summary"]["total_cents"]==original_total,"Cluster rewrites baseline or arithmetic")
            status, _, body = request(2,query={"scenario_id":chosen["id"],"view":"data"})
            result = json.loads(body)["plan"]
            demand(status==200 and result["optimization_active"] and result["summary"]["total_cents"]<original_total,
                   "Combined scenario not calculated by existing planning engine")
            status, _, page = request(2,query={"scenario_id":chosen["id"],"view":"report","format":"html"},accept="text/html")
            demand(status==200 and b"Planjaarmotivatie en clusterbesluiten" in page
                   and b"Fictieve kostenoffertes" in page and b"Schilderwerk vervroegen" in page,
                   "Cluster rationale and savings absent from report")
            current = save("save_measure",{"id":second_measure,"unit_cost_euros":"1100"})
            status, _, body = request(2,query={"scenario_id":chosen["id"],"view":"data"})
            result = json.loads(body)["plan"]
            demand(status==200 and not result["optimization_active"]
                   and "optimization_stale" in [w["code"] for w in result["warnings"]],
                   "Source change does not disable outdated savings")
            print("MAINTENANCE_TECHNICAL_YEAR_AND_CLUSTER_HTTP=PASS")
            # DMJOP uses the same building dossier, permissions and immutable revisions.
            scenario = "duurzaam"
            query = {"tab":"dmjop","scenario_id":scenario}
            status, _, page = request(query=query, accept="text/html")
            demand(status==200 and b"Gecombineerde energiebeoordeling" in page and b"Investering en afschrijving" in page,
                   "DMJOP workbench forms absent")
            signature = re.search(rb'name="entity\[source_hash\]" value="([a-f0-9]{64})"',page)
            demand(signature is not None,"DMJOP source fingerprint missing")
            before = json.loads(request(query={"scenario_id":scenario,"view":"data"})[2])["plan"]
            energy = {"scenario_id":scenario,"source_hash":signature.group(1).decode(),
                      "baseline_year":2026,"model_year":2027,"baseline_kwh":100000,"modeled_kwh":88000,
                      "baseline_source":"Fictieve nulmeting","model_source":"Fictief gecombineerd model",
                      "boundary":"Zelfde gebouwgrens","method":"Fictieve berekening","interaction":"Samen gemodelleerd",
                      "uncertainty_percent":"3.25"}
            fields = controls()
            demand(request(2, query=query,data={**fields,"action":"save_dmjop_energy","entity":energy})[0]==403,
                   "Reader can save energy")
            demand(request(query=query,data={**fields,"action":"save_dmjop_energy","entity":{**energy,"source_hash":"0"*64}})[0]==422,
                   "Unknown energy fingerprint accepted")
            current = save("save_dmjop_energy",energy)
            after = json.loads(request(query={"scenario_id":scenario,"view":"data"})[2])["plan"]
            demand(after["dmjop"]["energy"]["saving_percent"]==12 and after["dmjop"]["energy"]["uncertainty_percentage_points"]==3.25,
                   "Energy percentage or uncertainty not reconciled")
            demand(all(after[key]==before[key] for key in ("summary","years","occurrences","allocations","allocation_years")),
                   "Energy registration changed underlying maintenance plan")
            demand(request(query=query,data={**fields,"action":"save_dmjop_energy","entity":energy})[0]==409,
                   "Old DMJOP revision accepted")
            first = min(row["year"] for row in after["occurrences"] if row["measure_id"]==measure)
            asset = {"scenario_id":scenario,"source_hash":energy["source_hash"],"measure_id":measure,
                     "method":"straight_line","start_year":first,"acquisition_euros":"27000.01","residual_euros":"0",
                     "economic_life_years":25,"technical_life_years":30,"source":"Fictief afschrijvingsbeleid"}
            current = save("save_dmjop_asset",asset)
            after = json.loads(request(query={"scenario_id":scenario,"view":"data"})[2])["plan"]
            schedule = after["dmjop"]["assets"][0]["schedule"]["years"]
            demand(sum(row["depreciation_cents"] for row in schedule)==2700001 and schedule[-1]["closing_cents"]==0,
                   "Depreciation cents fail to reconcile")
            demand(all(after[key]==before[key] for key in ("summary","years","occurrences","allocations","allocation_years")),
                   "Depreciation changes underlying maintenance costs")
            status, _, page = request(2,query=query,accept="text/html")
            demand(status==200 and b"12,00 %" in page and b"Fictief afschrijvingsbeleid" in page
                   and b'value="save_dmjop_energy"' not in page and b'value="save_dmjop_asset"' not in page,
                   "Reader cannot see DMJOP evidence or sees edit controls")
            for fmt, accept in (("html","text/html"),("pdf","application/pdf")):
                status, _, body = request(2,query={"scenario_id":scenario,"view":"report","format":fmt},accept=accept)
                demand(status==200 and b"Fictief gecombineerd model" in body and b"Fictief afschrijvingsbeleid" in body,
                       "DMJOP evidence missing from "+fmt)
            print("MAINTENANCE_DMJOP_ENERGY_DEPRECIATION_HTTP=PASS")
            # Funding directory and explicit first-execution investment: no reserve adjustment.
            query = {"tab":"subsidies","scenario_id":scenario}
            status, _, page = request(query=query, accept="text/html")
            demand(status==200 and b"SVVE" in page and b"DUMAVA" in page and b"EIA" in page
                   and b"Subsidie en investeringsvergelijking vastleggen" in page,
                   "RVO directory or investment form missing")
            signature = re.search(rb'name="entity\[source_hash\]" value="([a-f0-9]{64})"',page)
            demand(signature is not None,"Funding source fingerprint absent")
            original = json.loads(request(query={"scenario_id":scenario,"view":"data"})[2])["plan"]
            first = min((o for o in original["occurrences"] if o["measure_id"]==measure),key=lambda o:o["year"])
            gross = first["total_cents"]
            demand(gross>0,"Funding fixture needs positive planned cost")
            from datetime import date
            grant = {"scenario_id":scenario,"measure_id":measure,"source_hash":signature.group(1).decode(),
                     "scheme":"svve","rule_year":first["year"],"reviewed_on":date.today().isoformat(),
                     "deadline":"2030-12-31","source_url":"https://www.rvo.nl/subsidies-financiering/svve/verduurzamingsmaatregelen",
                     "source_revision":"CI fictieve bronrevisie","eligibility":"Fictieve toets",
                     "combination":"Geen andere regeling","regular_source":"Fictieve zelfde prijsbasis",
                     "calculation_source":"Fictieve vaste raming","timing_reason":"Fictieve aanvraagplanning",
                     "regular_euros":"0","eligible_euros":f"{gross/100:.2f}","cap_euros":f"{gross*2/100:.2f}",
                     "calculation_method":"fixed","fixed_euros":f"{gross*1.5/100:.2f}","status":"potential",
                     "awarded_euros":"0","received_euros":"0"}
            fields = controls()
            demand(request(2, query=query,data={**fields,"action":"save_dmjop_funding","entity":grant})[0]==403,
                   "Reader can save funding")
            demand(request(query=query,data={**fields,"action":"save_dmjop_funding","entity":{**grant,"awarded_euros":"1"}})[0]==422,
                   "Potential funding accepted as award")
            current = save("save_dmjop_funding",grant)
            funded = json.loads(request(query={"scenario_id":scenario,"view":"data"})[2])["plan"]
            demand(funded["dmjop"]["funding"]["rows"][0]["evidence"]["cap_cents"]==gross*2,
                   "Actual scheme maximum above eligible costs was rejected or changed")
            totals = funded["dmjop"]["funding"]["totals"]
            demand(totals["potential_cents"]==gross and totals["net_awarded_cents"]==gross and totals["net_conditional_cents"]==0,
                   "Potential funding not separated from approved net investment")
            demand(all(funded[key]==original[key] for key in ("summary","years","occurrences","allocations","allocation_years")),
                   "Funding changes underlying maintenance and reserve")
            demand(request(query=query,data={**fields,"action":"save_dmjop_funding","entity":grant})[0]==409,
                   "Stale funding revision accepted")
            approved = {**grant,"status":"awarded","awarded_euros":f"{gross/100:.2f}",
                        "application_ref":"CI aanvraag","decision_ref":"CI beschikking"}
            current = save("save_dmjop_funding",approved)
            for fmt, accept in (("html","text/html"),("pdf","application/pdf")):
                status, _, body = request(2,query={"scenario_id":scenario,"view":"report","format":fmt},accept=accept)
                demand(status==200 and b"CI beschikking" in body and b"Fictieve aanvraagplanning" in body,
                       "Funding evidence missing from "+fmt)
            status, _, page = request(2,query=query,accept="text/html")
            demand(status==200 and b"CI beschikking" in page and b'value="save_dmjop_funding"' not in page,
                   "Reader funding presentation or permissions incorrect")
            print("MAINTENANCE_RVO_FUNDING_HTTP=PASS")

            revision = db.execute("SELECT revision FROM office_maintenance_dossiers WHERE building_id=10").fetchone()[0]
            demand(db.execute("SELECT COUNT(*) FROM office_maintenance_revisions WHERE building_id=10").fetchone()[0] == revision,
                   "Audit trail does not cover every accepted change")
            demand(db.execute("SELECT COUNT(*) FROM office_maintenance_dossiers WHERE building_id=20").fetchone()[0] == 0,
                   "Another building was changed")
            # Missing runtime storage must produce a controlled response, never DDL.
            db.execute("ALTER TABLE office_maintenance_reports RENAME TO fixture_unavailable_reports")
            db.commit()
            demand(request(1)[0] == 503, "Missing maintenance schema is not reported as unavailable")
            demand(db.execute("SELECT COUNT(*) FROM sqlite_master WHERE name='office_maintenance_reports'").fetchone()[0] == 0,
                   "An HTTP request attempted to install its own storage")
            print("MAINTENANCE_AUTHENTICATED_HTTP=PASS")
            print("MAINTENANCE_REVISION_CSRF_BUILDING_ACL=PASS")
            print("MAINTENANCE_SCENARIO_REPORT_PDF_SNAPSHOT=PASS")
            print("MAINTENANCE_ALLOCATION_SCOPE_PORTFOLIO_PDF=PASS")
            print("MAINTENANCE_HORIZONTAL_YEAR_MATRIX_HTTP=PASS")
            print("MAINTENANCE_SELECTABLE_PERIOD_HTTP=PASS")
            print("MAINTENANCE_EMBEDDED_IMMUTABLE_PHOTO_HTTP=PASS")
            print("MAINTENANCE_FACTORS_ROUNDING_IMMUTABLE_REPORT_HTTP=PASS")
            print("MAINTENANCE_FACTORS_ESTIMATE_CSV_HTTP=PASS")
            print("MAINTENANCE_TEST_SCOPE=DISPOSABLE_LOOPBACK_FIXTURE_NOT_LIVE_VPS_ACCEPTANCE")
        except Exception:
            log.flush()
            log.seek(0)
            print(log.read()[-6000:])
            raise
        finally:
            process.terminate()
            try:
                process.wait(timeout=5)
            except subprocess.TimeoutExpired:
                process.kill()
                process.wait(timeout=5)
            db.close()
