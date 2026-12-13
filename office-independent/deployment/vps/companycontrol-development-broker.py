#!/usr/bin/env python3
"""Isolated test-only request outbox. No deployment, no AI execution, no shell."""
import argparse
import contextlib
import datetime
import json
import os
import pathlib
import pwd
import re
import socket
import socketserver
import sqlite3
import stat
import struct
import urllib.error
import urllib.request
import unicodedata

SOCKET = pathlib.Path("/run/brebo-office-test-development/requests.sock")
STATE = pathlib.Path("/var/lib/brebo-office-test-development/requests.sqlite3")
REPO = "JohnBN1970/brebo-office"
API = "https://api.github.com/repos/" + REPO
MODULES = ("Algemeen", "CRM", "Calculatie", "Projecten", "Inzet en OnSite", "FinanceCenter",
           "MJOP en DMJOP", "Rapportage", "Documenten en e-mail", "Materialen en voorraad", "Beheer")
STATES = ("local", "queued", "sending", "submitted", "blocked", "uncertain")
KINDS = {"fault": "Fout melden", "improvement": "Verbetering", "feature": "Nieuwe functie"}
PAGES = {
    "home": ("Algemeen", "Mijn werkplek"),
    "dashboard": ("Algemeen", "Mijn dashboard"),
    "leads": ("CRM", "Leads"),
    "lead-detail": ("CRM", "Leaddossier"),
    "lead-edit": ("CRM", "Lead bewerken"),
    "deals": ("CRM", "Deals"),
    "deal-new": ("CRM", "Nieuwe Deal"),
    "relations": ("CRM", "Relaties"),
    "relation-detail": ("CRM", "Relatiedossier"),
    "relation-new": ("CRM", "Nieuwe relatie"),
    "calc": ("Calculatie", "Calculatiewerkbank"),
    "calc-collab": ("Calculatie", "Calculatie samenwerken"),
    "projects": ("Projecten", "Projecten"),
    "project-detail": ("Projecten", "Projectdossier"),
    "project-manager": ("Projecten", "Projectmanager"),
    "buildings": ("Projecten", "Gebouwen"),
    "work-packages": ("Projecten", "Werkpakketten"),
    "onsite-reports": ("Inzet en OnSite", "OnSite-meldingen"),
    "personnel": ("Inzet en OnSite", "Medewerkers"),
    "personnel-detail": ("Inzet en OnSite", "Medewerkerdossier"),
    "presence": ("Inzet en OnSite", "Aanwezigheid"),
    "hours": ("Inzet en OnSite", "Uren beoordelen"),
    "project-map": ("Inzet en OnSite", "Projectkaart"),
    "import-review": ("Inzet en OnSite", "Importcontrole"),
    "finance": ("FinanceCenter", "FinanceCenter"),
    "sales": ("FinanceCenter", "Verkoopfacturen"),
    "finance-admin": ("FinanceCenter", "Financiële administratie"),
    "payments": ("FinanceCenter", "Bank"),
    "invoice": ("FinanceCenter", "Factuur"),
    "finance-dossier": ("FinanceCenter", "Financieel dossier"),
    "mjop": ("MJOP en DMJOP", "MJOP / DMJOP"),
    "report-studio": ("Rapportage", "Rapportagestudio"),
    "documents": ("Documenten en e-mail", "Documenten"),
    "mail": ("Documenten en e-mail", "E-mail"),
    "mail-review": ("Documenten en e-mail", "Mailcontrole"),
    "materials": ("Materialen en voorraad", "Materialen en prijzen"),
    "stock": ("Materialen en voorraad", "Voorraad"),
    "marketing": ("Algemeen", "Marketing"),
    "marketing-content": ("Algemeen", "Marketingcontent"),
    "marketing-campaigns": ("Algemeen", "Campagnes"),
    "quality": ("Projecten", "Kwaliteit"),
    "risks": ("Projecten", "Risico’s"),
    "procurement": ("Projecten", "Inkoop"),
    "knowledge": ("Beheer", "AI & Kennismodel"),
    "settings": ("Beheer", "Instellingen"),
    "acceptance": ("Beheer", "Test- en acceptatiecentrum"),
    "diagnostics": ("Beheer", "Systeemdiagnostiek"),
}


IDEA_CATEGORIES = {
    "product": "Productinnovatie", "material": "Materiaalinnovatie",
    "process": "Procesinnovatie", "software": "Softwareontwikkeling",
    "sustainability": "Duurzaamheid", "commercial": "Commerciële innovatie",
    "cost": "Kostenbesparing", "safety": "Veiligheid", "other": "Overig",
}
IDEA_STATES = {
    "new": "Nieuw", "screening": "Eerste screening", "feasibility": "Haalbaarheid onderzoeken",
    "sandbox": "Proef / prototype", "decision": "Besluitvorming",
    "approved": "Goedgekeurd voor vervolg", "deferred": "Uitgesteld", "rejected": "Afgewezen",
}
IDEA_TRANSITIONS = {
    "new": {"screening", "deferred", "rejected"},
    "screening": {"feasibility", "deferred", "rejected"},
    "feasibility": {"sandbox", "decision", "deferred", "rejected"},
    "sandbox": {"decision", "deferred", "rejected"},
    "decision": {"approved", "deferred", "rejected", "feasibility"},
    "deferred": {"feasibility", "rejected"},
    "approved": set(), "rejected": set(),
}


def normalize_idea(request):
    base = {"action", "id", "actor", "category", "title", "problem", "proposal", "benefit"}
    if not isinstance(request, dict) or set(request) not in (base, base | {"allow_duplicate"}) \
       or request["action"] != "idea_submit":
        raise ValueError("invalid idea request")
    if not valid(r"[a-f0-9]{32}", request["id"]) or not valid(r"[1-9][0-9]{0,19}", request["actor"]) \
       or request["category"] not in IDEA_CATEGORIES:
        raise ValueError("invalid idea identity")
    if "allow_duplicate" in request and type(request["allow_duplicate"]) is not bool:
        raise ValueError("invalid duplicate confirmation")
    for field, minimum, maximum in (("title", 3, 160), ("problem", 10, 4000),
                                    ("proposal", 10, 4000), ("benefit", 0, 2000)):
        value = request[field]
        if not isinstance(value, str) or not minimum <= len(value.encode("utf-8")) <= maximum \
           or re.search(r"[\\x00-\\x08\\x0b-\\x1f\\x7f]", value) or value != value.strip():
            raise ValueError("invalid idea text")
    return {"allow_duplicate": False} | request


def now():
    return datetime.datetime.now(datetime.timezone.utc).isoformat(timespec="seconds")


def valid(pattern, value):
    return isinstance(value, str) and re.fullmatch(pattern, value) is not None


def normalize(request):
    base = {"action", "id", "actor", "release", "module", "title", "description", "delivery"}
    if not isinstance(request, dict) or set(request) not in (base, base | {"page_key", "kind"}, base | {"page_key", "kind", "allow_duplicate"}) \
       or request["action"] != "submit":
        raise ValueError("invalid request")
    request = {"page_key": "", "kind": "improvement", "allow_duplicate": False} | request
    if type(request["allow_duplicate"]) is not bool:
        raise ValueError("invalid duplicate confirmation")
    page, kind = request["page_key"], request["kind"]
    if not isinstance(page, str) or not isinstance(kind, str) or kind not in KINDS \
       or (page and (page not in PAGES or PAGES[page][0] != request["module"])):
        raise ValueError("invalid screen context")
    if not valid(r"[a-f0-9]{32}", request["id"]) or not valid(r"[1-9][0-9]{0,19}", request["actor"]) \
       or not valid(r"[a-f0-9]{40}", request["release"]) or request["module"] not in MODULES \
       or request["delivery"] not in ("local", "private", "public-consent"):
        raise ValueError("invalid request")
    for field, minimum, maximum, controls in (
        ("title", 3, 160, r"[\x00-\x1f\x7f]"),
        ("description", 10, 6000, r"[\x00-\x09\x0b-\x1f\x7f]"),
    ):
        value = request[field]
        if not isinstance(value, str) or not minimum <= len(value.encode("utf-8")) <= maximum \
           or re.search(controls, value) or value != value.strip():
            raise ValueError("invalid text")
        if request["delivery"] != "local" and "@" in value:
            raise ValueError("mentions not allowed")
    return request


def comparison_text(value):
    """Conservative local comparison, not semantic AI or an external search."""
    return " ".join(unicodedata.normalize("NFC", value).casefold().split())


class Outbox:
    """Transport receipts only; external tracker is authoritative after delivery."""

    def __init__(self, path):
        self.path = str(path)
        with self.db() as db:
            db.execute("""CREATE TABLE IF NOT EXISTS requests (
                id TEXT PRIMARY KEY, actor TEXT NOT NULL, release TEXT NOT NULL,
                module TEXT NOT NULL, title TEXT NOT NULL, description TEXT NOT NULL,
                delivery TEXT NOT NULL, state TEXT NOT NULL, created TEXT NOT NULL,
                updated TEXT NOT NULL, external_id INTEGER, detail TEXT NOT NULL DEFAULT ''
            )""")
            # Existing private receipt databases are upgraded additively; legacy rows
            # retain the empty (general request) context and the default category.
            db.execute("BEGIN IMMEDIATE")
            columns = {row["name"] for row in db.execute("PRAGMA table_info(requests)")}
            if "page_key" not in columns:
                db.execute("ALTER TABLE requests ADD COLUMN page_key TEXT NOT NULL DEFAULT ''")
            if "kind" not in columns:
                db.execute("ALTER TABLE requests ADD COLUMN kind TEXT NOT NULL DEFAULT 'improvement'")
            db.execute("CREATE INDEX IF NOT EXISTS request_actor ON requests(actor,created)")
            db.execute("CREATE INDEX IF NOT EXISTS request_actor_page ON requests(actor,page_key,created)")
            # Additive, isolated read projection. The external tracker stays authoritative.
            db.execute("""CREATE TABLE IF NOT EXISTS tracker_status (
                request_id TEXT PRIMARY KEY, external_id INTEGER NOT NULL,
                state TEXT NOT NULL, checked_at TEXT NOT NULL, observed_at TEXT
            )""")
            db.execute("""CREATE TABLE IF NOT EXISTS innovation_ideas (
                id TEXT PRIMARY KEY, actor TEXT NOT NULL, category TEXT NOT NULL,
                title TEXT NOT NULL, problem TEXT NOT NULL, proposal TEXT NOT NULL, benefit TEXT NOT NULL,
                status TEXT NOT NULL, priority TEXT NOT NULL DEFAULT 'normal',
                assessment TEXT NOT NULL DEFAULT '', decision_reason TEXT NOT NULL DEFAULT '',
                revision INTEGER NOT NULL DEFAULT 1, created TEXT NOT NULL, updated TEXT NOT NULL
            )""")
            db.execute("""CREATE TABLE IF NOT EXISTS innovation_idea_events (
                event_id TEXT PRIMARY KEY, idea_id TEXT NOT NULL, actor TEXT NOT NULL,
                from_status TEXT NOT NULL, to_status TEXT NOT NULL, assessment TEXT NOT NULL,
                reason TEXT NOT NULL, priority TEXT NOT NULL, revision INTEGER NOT NULL,
                created TEXT NOT NULL
            )""")
            db.execute("CREATE INDEX IF NOT EXISTS innovation_ideas_actor_created ON innovation_ideas(actor,created)")
            db.execute("CREATE INDEX IF NOT EXISTS innovation_ideas_status_created ON innovation_ideas(status,created)")
            db.execute("CREATE INDEX IF NOT EXISTS innovation_events_idea_created ON innovation_idea_events(idea_id,created)")

    @contextlib.contextmanager
    def db(self):
        db = sqlite3.connect(self.path, timeout=3)
        db.row_factory = sqlite3.Row
        try:
            with db:
                yield db
        finally:
            db.close()

    def submit(self, raw):
        r = normalize(raw)
        fields = ("id", "actor", "release", "module", "title", "description", "delivery", "page_key", "kind")
        values = tuple(r[k] for k in fields)
        with self.db() as db:
            db.execute("BEGIN IMMEDIATE")
            prior = db.execute("SELECT * FROM requests WHERE id=?", (r["id"],)).fetchone()
            if prior is not None:
                if tuple(prior[k] for k in fields) != values:
                    raise ValueError("request identifier already in use")
                return {"ok": True, "id": r["id"], "state": prior["state"]}
            # Ask before creating a similar request. Only the same authenticated
            # owner's recent requests for this module/screen/category are consulted.
            # Do not silently merge a local-only and externally approved request.
            if not r["allow_duplicate"]:
                matches = []
                title = comparison_text(r["title"])
                description = comparison_text(r["description"])
                recent = db.execute("""SELECT id,title,description,state FROM requests
                    WHERE actor=? AND module=? AND page_key=? AND kind=?
                    ORDER BY created DESC,id DESC LIMIT 100""",
                    (r["actor"], r["module"], r["page_key"], r["kind"]))
                for row in recent:
                    if comparison_text(row["title"]) == title or comparison_text(row["description"]) == description:
                        matches.append({"id": row["id"], "title": row["title"], "state": row["state"]})
                        if len(matches) == 5:
                            break
                if matches:
                    return {"ok": True, "id": r["id"], "duplicate": True, "matches": matches}
            state = "local" if r["delivery"] == "local" else "queued"
            stamp = now()
            db.execute("""INSERT INTO requests(id,actor,release,module,title,description,delivery,page_key,kind,state,created,updated)
                          VALUES (?,?,?,?,?,?,?,?,?,?,?,?)""", values + (state, stamp, stamp))
            return {"ok": True, "id": r["id"], "state": state}

    def listing(self, actor, page=None):
        if not valid(r"[1-9][0-9]{0,19}", actor) or (page is not None and
            (not isinstance(page, str) or page not in PAGES)):
            raise ValueError("invalid actor or screen")
        with self.db() as db:
            rows = db.execute("""SELECT r.id,r.module,r.title,r.description,r.state,r.created,r.updated,
                    r.page_key,r.kind,r.external_id,r.detail,t.state AS tracker_state,t.checked_at AS tracker_checked_at,
                    t.observed_at AS tracker_observed_at
                FROM requests r LEFT JOIN tracker_status t
                  ON t.request_id=r.id AND t.external_id=r.external_id
                WHERE r.actor=? AND (? IS NULL OR r.page_key=?)
                ORDER BY r.created DESC,r.id DESC LIMIT 15""", (actor,page,page))
            return {"ok": True, "requests": [dict(row) for row in rows]}


    def submit_idea(self, raw):
        r = normalize_idea(raw)
        fields = ("id", "actor", "category", "title", "problem", "proposal", "benefit")
        values = tuple(r[k] for k in fields)
        with self.db() as db:
            db.execute("BEGIN IMMEDIATE")
            prior = db.execute("SELECT * FROM innovation_ideas WHERE id=?", (r["id"],)).fetchone()
            if prior is not None:
                if tuple(prior[k] for k in fields) != values:
                    raise ValueError("idea identifier already in use")
                return {"ok": True, "id": r["id"], "status": prior["status"], "revision": prior["revision"]}
            if not r["allow_duplicate"]:
                matches = []
                title = comparison_text(r["title"])
                problem = comparison_text(r["problem"])
                recent = db.execute("""SELECT id,title,problem,status FROM innovation_ideas
                    WHERE actor=? AND category=? ORDER BY created DESC,id DESC LIMIT 100""",
                    (r["actor"], r["category"]))
                for row in recent:
                    if comparison_text(row["title"]) == title or comparison_text(row["title"]) == title \
                       or comparison_text(row["id"]) == r["id"]:
                        matches.append({"id": row["id"], "title": row["title"], "status": row["status"]})
                    if len(matches) == 5:
                        break
                if matches:
                    return {"ok": True, "id": r["id"], "duplicate": True, "matches": matches}
            stamp = now()
            db.execute("""INSERT INTO innovation_ideas
                (id,actor,category,title,problem,proposal,benefit,status,priority,revision,created,updated)
                VALUES (?,?,?,?,?,?,?,'new','normal',1,?,?)""", values + (stamp, stamp))
            db.execute("""INSERT INTO innovation_idea_events
                (event_id,idea_id,actor,from_status,to_status,assessment,reason,priority,revision,created)
                VALUES (?,?,?,'','new','','','normal',1,?)""", (r["id"], r["id"], r["actor"], stamp))
            return {"ok": True, "id": r["id"], "status": "new", "revision": 1}

    def list_ideas(self, actor, admin=False):
        if not valid(r"[1-9][0-9]{0,19}", actor) or type(admin) is not bool:
            raise ValueError("invalid idea reader")
        with self.db() as db:
            if admin:
                rows = db.execute("""SELECT * FROM innovation_ideas
                    ORDER BY CASE status WHEN 'new' THEN 0 WHEN 'screening' THEN 1
                    WHEN 'feasibility' THEN 2 WHEN 'sandbox' THEN 3 WHEN 'decision' THEN 4 ELSE 5 END,
                    created DESC,id DESC LIMIT 200""")
            else:
                rows = db.execute("""SELECT * FROM innovation_ideas WHERE actor=?
                    ORDER BY created DESC,id DESC LIMIT 100""", (actor,))
            ideas = []
            for row in rows:
                item = dict(row)
                events = db.execute("""SELECT actor,from_status,to_status,assessment,reason,priority,revision,created
                    FROM innovation_idea_events WHERE idea_id=? ORDER BY created DESC,event_id DESC LIMIT 10""",
                    (item["id"],))
                item["events"] = [dict(event) for event in events]
                ideas.append(item)
            return {"ok": True, "ideas": ideas}

    def transition_idea(self, raw):
        required = {"action", "idea_id", "event_id", "actor", "admin", "status",
                    "assessment", "reason", "priority", "expected_revision"}
        if not isinstance(raw, dict) or set(raw) != required or raw["action"] != "idea_transition" \
           or raw["admin"] is not True or not valid(r"[a-f0-9]{32}", raw["idea_id"]) \
           or not valid(r"[a-f0-9]{32}", raw["event_id"]) or not valid(r"[1-9][0-9]{0,19}", raw["actor"]) \
           or raw["status"] not in IDEA_STATES or raw["priority"] not in ("low", "normal", "high") \
           or type(raw["expected_revision"]) is not int or raw["expected_revision"] < 1:
            raise ValueError("invalid idea transition")
        for field, maximum in (("assessment", 4000), ("reason", 2000)):
            value = raw[field]
            if not isinstance(value, str) or len(value.encode("utf-8")) > maximum \
               or re.search(r"[\\x00-\\x08\\x0b-\\x1f\\x7f]", value) or value != value.strip():
                raise ValueError("invalid idea review text")
        if raw["status"] in ("decision", "approved", "deferred", "rejected") and len(raw["reason"].strip()) < 5:
            raise ValueError("decision reason required")
        with self.db() as db:
            db.execute("BEGIN IMMEDIATE")
            prior_event = db.execute("SELECT * FROM innovation_idea_events WHERE event_id=?", (raw["event_id"],)).fetchone()
            if prior_event is not None:
                same = (prior_event["idea_id"] == raw["idea_id"] and prior_event["actor"] == raw["actor"]
                        and prior_event["to_status"] == raw["status"] and prior_event["assessment"] == raw["assessment"]
                        and prior_event["reason"] == raw["reason"] and prior_event["priority"] == raw["priority"])
                if not same:
                    raise ValueError("idea event identifier already used")
                return {"ok": True, "idea_id": raw["idea_id"], "status": prior_event["to_status"],
                        "revision": prior_event["revision"], "idempotent": True}
            row = db.execute("SELECT * FROM innovation_ideas WHERE id=?", (raw["idea_id"],)).fetchone()
            if row is None:
                raise ValueError("idea not found")
            if row["revision"] != raw["expected_revision"]:
                raise ValueError("idea revision conflict")
            if raw["status"] != row["status"] and raw["status"] not in IDEA_TRANSITIONS[row["status"]]:
                raise ValueError("invalid idea status transition")
            revision = row["revision"] + 1
            stamp = now()
            changed = db.execute("""UPDATE innovation_ideas SET status=?,priority=?,assessment=?,decision_reason=?,
                revision=?,updated=? WHERE id=? AND revision=?""",
                (raw["status"], raw["priority"], raw["assessment"], raw["reason"], revision, stamp,
                 raw["idea_id"], raw["expected_revision"])).rowcount
            if changed != 1:
                raise ValueError("idea revision conflict")
            db.execute("""INSERT INTO innovation_idea_events
                (event_id,idea_id,actor,from_status,to_status,assessment,reason,priority,revision,created)
                VALUES (?,?,?,?,?,?,?,?,?,?)""",
                (raw["event_id"], raw["idea_id"], raw["actor"], row["status"], raw["status"],
                 raw["assessment"], raw["reason"], raw["priority"], revision, stamp))
            return {"ok": True, "idea_id": raw["idea_id"], "status": raw["status"], "revision": revision}

    def claim(self):
        # A crash in sending is not automatically retried; external creation may have succeeded.
        with self.db() as db:
            db.execute("BEGIN IMMEDIATE")
            if db.execute("SELECT 1 FROM requests WHERE state='sending' LIMIT 1").fetchone():
                return None
            row = db.execute("SELECT * FROM requests WHERE state='queued' ORDER BY created,id LIMIT 1").fetchone()
            if row is None:
                return None
            db.execute("UPDATE requests SET state='sending',updated=? WHERE id=?", (now(), row["id"]))
            return dict(row)

    def finish(self, request_id, state, detail="", external_id=None):
        if state not in ("submitted", "blocked", "uncertain"):
            raise ValueError("invalid final state")
        with self.db() as db:
            if db.execute("""UPDATE requests SET state=?,detail=?,external_id=?,updated=?
                         WHERE id=? AND state='sending'""",
                          (state, detail, external_id, now(), request_id)).rowcount != 1:
                raise RuntimeError("request claim no longer valid")

    def refresh_one(self, provider, allow_public=False):
        """One read-only refresh. Never interpret tracker closure as functional or live acceptance."""
        with self.db() as db:
            row = db.execute("""SELECT r.id,r.external_id,r.delivery FROM requests r
                LEFT JOIN tracker_status t ON t.request_id=r.id AND t.external_id=r.external_id
                WHERE r.state='submitted' AND r.external_id IS NOT NULL
                  AND (t.checked_at IS NULL OR t.checked_at<=?)
                ORDER BY COALESCE(t.checked_at,''),r.created,r.id LIMIT 1""",
                ((datetime.datetime.now(datetime.timezone.utc)-datetime.timedelta(minutes=5)).isoformat(timespec="seconds"),)).fetchone()
        if row is None:
            return "idle"
        row = dict(row)
        state = "unverified"
        observed = None
        try:
            visibility = provider.visibility()
            if visibility == "private" or (
                visibility == "public" and allow_public and row["delivery"] == "public-consent"
            ):
                candidate = provider.issue_state(row["external_id"], row["id"])
                if candidate in ("open", "closed_completed", "closed_not_planned", "closed_unknown"):
                    state = candidate
                    observed = now()
        except Exception:
            # Do not expose provider responses, names, credentials or issue contents.
            pass
        with self.db() as db:
            db.execute("""INSERT INTO tracker_status(request_id,external_id,state,checked_at,observed_at)
                SELECT id,external_id,?,?,? FROM requests
                WHERE id=? AND external_id=? AND state='submitted'
                ON CONFLICT(request_id) DO UPDATE SET external_id=excluded.external_id,
                  state=excluded.state,checked_at=excluded.checked_at,observed_at=excluded.observed_at""",
                (state, now(), observed, row["id"], row["external_id"]))
        return state

    def dispatch_one(self, provider, allow_public=False):
        row = self.claim()
        if row is None:
            return "idle"
        try:
            visibility = provider.visibility()
            if visibility not in ("private", "public"):
                self.finish(row["id"], "blocked", "visibility-not-confirmed")
                return "blocked"
            if visibility == "public" and (not allow_public or row["delivery"] != "public-consent"):
                self.finish(row["id"], "blocked", "public-not-authorized")
                return "blocked"
        except Exception:
            self.finish(row["id"], "blocked", "destination-not-confirmed")
            return "blocked"
        # Only the approved functional text leaves the isolated environment.
        # No actor, dossier identifiers, session credentials, labels or AI mentions are appended.
        body = "Functionele ontwikkelopdracht via CompanyControl Sandbox.\n\n"
        body += "Onderdeel: " + row["module"] + "\n"
        body += "Type: " + KINDS[row["kind"]] + "\n"
        if row["page_key"] in PAGES:
            body += "Scherm: " + PAGES[row["page_key"]][1] + " (" + row["page_key"] + ")\n"
        body += "\n"
        body += "\n".join("    " + line for line in row["description"].splitlines())
        body += "\n\nTransportreferentie: CC-" + row["id"]
        try:
            number = provider.create("[" + row["module"] + "] " + row["title"], body)
            if type(number) is not int or number < 1:
                raise ValueError("missing receipt")
        except Exception:
            self.finish(row["id"], "uncertain", "external-receipt-not-confirmed")
            return "uncertain"
        self.finish(row["id"], "submitted", external_id=number)
        return "submitted"


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        raise urllib.error.HTTPError(req.full_url, code, "redirect refused", headers, fp)


class GitHubProvider:
    """Fixed repository; issue creation and exact receipt-bound reads only."""

    def __init__(self, token):
        if not token or len(token) > 1024 or not token.isascii() or any(c.isspace() for c in token):
            raise ValueError("invalid credential")
        self.token = token
        self.opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())

    def request(self, suffix="", payload=None):
        valid_read = payload is None and (suffix == "" or re.fullmatch(r"/issues/[1-9][0-9]{0,18}", suffix))
        valid_create = suffix == "/issues" and isinstance(payload, dict) and set(payload) == {"title", "body"}
        if not valid_read and not valid_create:
            raise ValueError("invalid endpoint")
        request = urllib.request.Request(
            API + suffix, data=None if payload is None else json.dumps(payload).encode(),
            headers={"Authorization": "Bearer " + self.token, "Accept": "application/vnd.github+json",
                     "X-GitHub-Api-Version": "2022-11-28", "Content-Type": "application/json",
                     "User-Agent": "CompanyControl-Sandbox-Issue-Bridge"},
        )
        with self.opener.open(request, timeout=12) as result:
            data = result.read(262145)
            if len(data) > 262144:
                raise ValueError("unexpected response size")
            return json.loads(data)

    def visibility(self):
        result = self.request()
        if result.get("full_name") != REPO or result.get("has_issues") is not True:
            raise ValueError("destination not confirmed")
        visibility = result.get("visibility")
        if visibility not in ("public", "private") or result.get("private") is not (visibility == "private"):
            raise ValueError("visibility not confirmed")
        return visibility

    def create(self, title, body):
        result = self.request("/issues", {"title": title, "body": body})
        number = result.get("number")
        if type(number) is not int or number < 1 or result.get("html_url") != \
           "https://github.com/" + REPO + "/issues/" + str(number) or "pull_request" in result:
            raise ValueError("unexpected receipt")
        return number


    def issue_state(self, number, request_id):
        if type(number) is not int or not 1 <= number <= 9999999999999999999 or not valid(r"[a-f0-9]{32}", request_id):
            raise ValueError("invalid receipt")
        result = self.request("/issues/" + str(number))
        if result.get("number") != number or result.get("html_url") != \
           "https://github.com/" + REPO + "/issues/" + str(number) or "pull_request" in result:
            raise ValueError("unexpected receipt")
        body = result.get("body")
        marker = "Transportreferentie: CC-" + request_id
        if not isinstance(body, str) or body.splitlines().count(marker) != 1:
            raise ValueError("receipt reference not confirmed")
        if result.get("state") == "open":
            return "open"
        if result.get("state") != "closed":
            raise ValueError("unknown tracker state")
        return {"completed": "closed_completed", "not_planned": "closed_not_planned"}.get(
            result.get("state_reason"), "closed_unknown")


class Handler(socketserver.StreamRequestHandler):
    def handle(self):
        self.request.settimeout(4)
        response = {"ok": False}
        try:
            _, uid, _ = struct.unpack("3i", self.request.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, 12))
            if uid != self.server.peer_uid:
                return
            line = self.rfile.readline(40002)
            if not line.endswith(b"\n") or len(line) > 40001:
                raise ValueError("invalid frame")
            r = json.loads(line)
            if isinstance(r, dict) and r.get("action") == "submit":
                response = self.server.outbox.submit(r)
            elif isinstance(r, dict) and set(r) in ({"action", "actor"}, {"action", "actor", "page_key"}) and r["action"] == "list":
                response = self.server.outbox.listing(r["actor"], r.get("page_key"))
            elif isinstance(r, dict) and r.get("action") == "idea_submit":
                response = self.server.outbox.submit_idea(r)
            elif isinstance(r, dict) and set(r) in ({"action", "actor"}, {"action", "actor", "admin"}) and r["action"] == "idea_list":
                response = self.server.outbox.list_ideas(r["actor"], r.get("admin", False))
            elif isinstance(r, dict) and r.get("action") == "idea_transition":
                response = self.server.outbox.transition_idea(r)
        except Exception:
            pass
        self.wfile.write(json.dumps(response, ensure_ascii=False).encode() + b"\n")


def trusted_directory(path):
    info = path.lstat()
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o022:
        raise RuntimeError("unsafe service directory")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("command", choices=("serve", "dispatch-one"))
    args = parser.parse_args()
    if os.getuid() == 0 or pwd.getpwuid(os.getuid()).pw_name != "brebo-office-test-development":
        raise SystemExit("Dedicated sandbox service account required")
    os.umask(0o077)
    trusted_directory(STATE.parent)
    if STATE.parent.stat().st_mode & 0o077:
        raise SystemExit("State directory is not private")
    if STATE.is_symlink():
        raise SystemExit("Unsafe state file")
    if STATE.exists():
        info = STATE.stat()
        if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
            raise SystemExit("Unsafe state file")
    outbox = Outbox(STATE)
    if args.command == "dispatch-one":
        dispatch_enabled = os.environ.get("CC_DEV_ISSUES_DISPATCH_ENABLED") == "true"
        status_enabled = os.environ.get("CC_DEV_ISSUES_STATUS_ENABLED") == "true"
        if not dispatch_enabled and not status_enabled:
            raise SystemExit("External delivery and status reads disabled")
        credentials = pathlib.Path(os.environ["CREDENTIALS_DIRECTORY"]) / "github-issues-token"
        token = credentials.read_text(encoding="ascii").strip()
        provider = GitHubProvider(token)
        allow_public = os.environ.get("CC_DEV_PUBLIC_ISSUES_ENABLED") == "true"
        result = outbox.dispatch_one(provider, allow_public) if dispatch_enabled else "idle"
        if result == "idle" and status_enabled:
            result = outbox.refresh_one(provider, allow_public)
        print(result)
        return
    trusted_directory(SOCKET.parent)
    peer = os.environ.get("CC_DEV_FPM_PEER_USER", "")
    if not peer or peer in ("root", "www-data", "brebo-deploy", "brebo-office-test-development"):
        raise SystemExit("Dedicated verified sandbox FPM identity required")
    peer_uid = pwd.getpwnam(peer).pw_uid
    if peer_uid == 0 or peer_uid == os.getuid():
        raise SystemExit("Invalid sandbox peer identity")
    if SOCKET.exists() or SOCKET.is_symlink():
        raise SystemExit("Socket already exists; verify service state before cleanup")
    with socketserver.UnixStreamServer(str(SOCKET), Handler) as server:
        server.peer_uid = peer_uid
        server.outbox = outbox
        os.chmod(SOCKET, 0o660)
        try:
            server.serve_forever()
        finally:
            SOCKET.unlink(missing_ok=True)


if __name__ == "__main__":
    main()
