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


def now():
    return datetime.datetime.now(datetime.timezone.utc).isoformat(timespec="seconds")


def valid(pattern, value):
    return isinstance(value, str) and re.fullmatch(pattern, value) is not None


def valid_scope(scope):
    return isinstance(scope, str) and 1 <= len(scope) <= 240 and "//" not in scope and re.fullmatch(
        r"(?:docs/[\w/-]+\.md|office-independent/(?:resources/[\w/-]+\.(?:css|js)|tests/[\w/-]+Test\.(?:php|js)))",
        scope, re.ASCII) is not None


def valid_instruction(value):
    return isinstance(value, str) and 1 <= len(value.encode("utf-8")) <= 2000 \
        and value == value.strip() and not re.search(r"[\x00-\x09\x0b-\x1f\x7f]", value) and "@" not in value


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

    def __init__(self, path, sdk_release_enabled=False):
        self.path = str(path)
        self.sdk_release_enabled = sdk_release_enabled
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
            db.execute("""CREATE TABLE IF NOT EXISTS builds (
                id TEXT PRIMARY KEY, issue INTEGER UNIQUE NOT NULL, phase TEXT NOT NULL,
                scope TEXT NOT NULL, base TEXT NOT NULL, head TEXT, pr INTEGER,
                ci TEXT, checked TEXT, evidence TEXT, updated TEXT NOT NULL
            )""")
            # Additive, isolated read projection. The external tracker stays authoritative.
            db.execute("""CREATE TABLE IF NOT EXISTS tracker_status (
                request_id TEXT PRIMARY KEY, external_id INTEGER NOT NULL,
                state TEXT NOT NULL, checked_at TEXT NOT NULL, observed_at TEXT
            )""")

            db.execute("""CREATE TABLE IF NOT EXISTS request_reviews (
                seq INTEGER PRIMARY KEY AUTOINCREMENT, request_id TEXT NOT NULL,
                actor TEXT NOT NULL, release TEXT NOT NULL, decision TEXT NOT NULL,
                notes TEXT NOT NULL, created TEXT NOT NULL
            )""")
            db.execute("CREATE INDEX IF NOT EXISTS request_reviews_latest ON request_reviews(request_id,seq)")
            db.execute("""CREATE TABLE IF NOT EXISTS build_authorizations (
                id TEXT PRIMARY KEY, actor TEXT NOT NULL, review_seq INTEGER NOT NULL,
                release TEXT NOT NULL, scope TEXT NOT NULL, instruction TEXT NOT NULL,
                created TEXT NOT NULL
            )""")

            db.execute("""CREATE TABLE IF NOT EXISTS development_plans (
                seq INTEGER PRIMARY KEY AUTOINCREMENT, id TEXT NOT NULL, actor TEXT NOT NULL,
                issue INTEGER NOT NULL, release TEXT NOT NULL, review_seq INTEGER NOT NULL,
                state TEXT NOT NULL, scope TEXT, instruction TEXT, explanation TEXT,
                created TEXT NOT NULL, updated TEXT NOT NULL,
                UNIQUE(id,release,review_seq)
            )""")
            if "source_consent" not in {row[1] for row in db.execute("PRAGMA table_info(development_plans)")}:
                db.execute("ALTER TABLE development_plans ADD COLUMN source_consent INTEGER NOT NULL DEFAULT 0")
            db.execute("CREATE INDEX IF NOT EXISTS development_plans_queue ON development_plans(state,seq)")

    @staticmethod
    def latest_review_seq(db, rid):
        review = db.execute("SELECT MAX(seq) FROM request_reviews WHERE request_id=?", (rid,)).fetchone()
        return review[0] or 0

    @staticmethod
    def plan_request_row(db, rid, actor):
        row = db.execute("SELECT * FROM requests WHERE id=? AND actor=?", (rid, actor)).fetchone()
        if not row or row["state"] != "submitted" or row["delivery"] != "public-consent" \
                or type(row["external_id"]) is not int or row["external_id"] < 1 or row["external_id"] == 2498:
            raise ValueError("confirmed public-consent receipt required")
        return row

    def request_plan(self, data):
        # Explicit consent for analysis only. The socket never runs the SDK.
        if not self.sdk_release_enabled or set(data) != {
            "action", "id", "actor", "release", "authorize_analysis", "authorize_source_analysis"
        }:
            raise ValueError("planning unavailable")
        rid, actor, release = (data[k] for k in ("id", "actor", "release"))
        if not valid(r"[a-f0-9]{32}", rid) or not valid(r"[1-9][0-9]{0,19}", actor) \
                or not valid(r"[a-f0-9]{40}", release) or data["authorize_analysis"] is not True or data["authorize_source_analysis"] is not True:
            raise ValueError("invalid planning authorization")
        with self.db() as db:
            db.execute("BEGIN IMMEDIATE")
            row = self.plan_request_row(db, rid, actor)
            if db.execute("SELECT 1 FROM builds WHERE id=?", (rid,)).fetchone():
                raise ValueError("build already exists")
            revision = self.latest_review_seq(db, rid)
            prior = db.execute("SELECT * FROM development_plans WHERE id=? AND release=? AND review_seq=?",
                               (rid, release, revision)).fetchone()
            if prior:
                return {"ok": True, "id": rid, "plan_seq": prior["seq"], "plan_state": prior["state"]}
            if db.execute("SELECT 1 FROM development_plans WHERE id=? AND state IN ('queued','claimed')",
                          (rid,)).fetchone():
                raise ValueError("planning already queued or claimed")
            stamp = now()
            cur = db.execute("""INSERT INTO development_plans(id,actor,issue,release,review_seq,state,created,updated,source_consent)
                VALUES (?,?,?,?,?,'queued',?,?,1)""", (rid, actor, row["external_id"], release, revision, stamp, stamp))
            return {"ok": True, "id": rid, "plan_seq": cur.lastrowid, "plan_state": "queued"}

    def approve_plan(self, data):
        # One atomic approval: the exact immutable proposal becomes the local
        # feasible review and the existing single-file build authorization.
        if not self.sdk_release_enabled or set(data) != {
            "action", "id", "actor", "release", "plan_seq", "authorize_sdk"
        }:
            raise ValueError("plan approval unavailable")
        rid, actor, release, seq = (data[k] for k in ("id", "actor", "release", "plan_seq"))
        if not valid(r"[a-f0-9]{32}", rid) or not valid(r"[1-9][0-9]{0,19}", actor) \
                or not valid(r"[a-f0-9]{40}", release) or type(seq) is not int or seq < 1 \
                or data["authorize_sdk"] is not True:
            raise ValueError("invalid plan approval")
        with self.db() as db:
            db.execute("BEGIN IMMEDIATE")
            row = self.plan_request_row(db, rid, actor)
            plan = db.execute("SELECT * FROM development_plans WHERE seq=? AND id=? AND actor=? AND release=?",
                              (seq, rid, actor, release)).fetchone()
            latest = db.execute("SELECT MAX(seq) FROM development_plans WHERE id=?", (rid,)).fetchone()[0]
            if not plan or seq != latest or plan["issue"] != row["external_id"] \
                    or not valid_scope(plan["scope"]) or not valid_instruction(plan["instruction"]):
                raise ValueError("current reviewed proposal required")
            task = db.execute("SELECT * FROM builds WHERE id=?", (rid,)).fetchone()
            if plan["state"] == "approved":
                auth = db.execute("SELECT * FROM build_authorizations WHERE id=?", (rid,)).fetchone()
                if not task or not auth or (auth["actor"],auth["release"],auth["scope"],auth["instruction"]) != (
                    actor,release,plan["scope"],plan["instruction"]
                ) or (task["base"],task["scope"],task["issue"]) != (release,plan["scope"],row["external_id"]):
                    raise ValueError("approval not confirmed")
                return {"ok": True, "id": rid, "phase": task["phase"]}
            if plan["state"] != "ready" or task or self.latest_review_seq(db, rid) != plan["review_seq"]:
                raise ValueError("proposal no longer current")
            stamp = now()
            review = db.execute("""INSERT INTO request_reviews(request_id,actor,release,decision,notes,created)
                VALUES (?,?,?,'feasible',?,?)""",
                (rid, actor, release, "Technisch voorstel beoordeeld en vrijgegeven.", stamp))
            db.execute("INSERT INTO build_authorizations(id,actor,review_seq,release,scope,instruction,created) VALUES (?,?,?,?,?,?,?)",
                       (rid, actor, review.lastrowid, release, plan["scope"], plan["instruction"], stamp))
            db.execute("INSERT INTO builds(id,issue,phase,scope,base,updated) VALUES (?,?,'release-queued',?,?,?)",
                       (rid, row["external_id"], plan["scope"], release, stamp))
            db.execute("UPDATE development_plans SET state='approved',updated=? WHERE seq=?", (stamp, seq))
            return {"ok": True, "id": rid, "phase": "release-queued"}

    def release_for_development(self, data):
        # The socket only persists an explicitly authorized bounded job.
        if not self.sdk_release_enabled or set(data) != {
            "action", "id", "actor", "release", "expected", "scope", "instruction", "authorize_sdk"
        }:
            raise ValueError("development release unavailable")
        rid, actor, release, expected, scope, instruction = (data[k] for k in
            ("id", "actor", "release", "expected", "scope", "instruction"))
        if not valid(r"[a-f0-9]{32}", rid) or not valid(r"[1-9][0-9]{0,19}", actor) \
           or not valid(r"[a-f0-9]{40}", release) or type(expected) is not int or expected < 1 \
           or not valid_scope(scope) or not isinstance(instruction, str) \
           or not 1 <= len(instruction.encode("utf-8")) <= 2000 or instruction != instruction.strip() \
           or re.search(r"[\x00-\x09\x0b-\x1f\x7f]", instruction) or "@" in instruction \
           or data["authorize_sdk"] is not True:
            raise ValueError("invalid development authorization")
        with self.db() as db:
            db.execute("BEGIN IMMEDIATE")
            row = db.execute("SELECT * FROM requests WHERE id=? AND actor=?", (rid, actor)).fetchone()
            if not row or row["state"] != "submitted" or row["delivery"] not in ("private", "public-consent") \
               or type(row["external_id"]) is not int or row["external_id"] < 1 or row["external_id"] == 2498:
                raise ValueError("verified external delivery required")
            review = db.execute("SELECT * FROM request_reviews WHERE request_id=? ORDER BY seq DESC LIMIT 1", (rid,)).fetchone()
            if not review or (review["seq"], review["actor"], review["release"], review["decision"]) != (
                expected, actor, release, "feasible"
            ):
                raise ValueError("current feasible decision required")
            existing = db.execute("SELECT * FROM build_authorizations WHERE id=?", (rid,)).fetchone()
            task = db.execute("SELECT * FROM builds WHERE id=?", (rid,)).fetchone()
            values = (actor, expected, release, scope, instruction)
            if existing:
                if not task or tuple(existing[k] for k in ("actor", "review_seq", "release", "scope", "instruction")) != values \
                   or (task["base"], task["scope"], task["issue"]) != (release, scope, row["external_id"]):
                    raise ValueError("authorization already exists")
                return {"ok": True, "id": rid, "phase": task["phase"]}
            if task:
                raise ValueError("build already exists")
            stamp = now()
            db.execute("INSERT INTO build_authorizations(id,actor,review_seq,release,scope,instruction,created) VALUES (?,?,?,?,?,?,?)",
                       (rid,) + values + (stamp,))
            db.execute("INSERT INTO builds(id,issue,phase,scope,base,updated) VALUES (?,?,'release-queued',?,?,?)",
                       (rid, row["external_id"], scope, release, stamp))
            return {"ok": True, "id": rid, "phase": "release-queued"}

    def review(self, data):
        # A local intake decision is NOT a build authorization. This socket
        # must never invoke Codex, dispatch, shell, or deployment.
        if set(data) != {"action","id","actor","release","decision","notes","expected"}:
            raise ValueError("invalid review fields")
        rid, actor, release, decision, notes, expected = (data[k] for k in
            ("id","actor","release","decision","notes","expected"))
        if not valid(r"[a-f0-9]{32}", rid) or not valid(r"[1-9][0-9]{0,19}", actor) \
           or not valid(r"[a-f0-9]{40}", release) or decision not in ("feasible","rejected","information") \
           or not isinstance(notes,str) or not 1 <= len(notes.encode("utf-8")) <= 2000 \
           or not notes.strip() or re.search(r"[\x00-\x09\x0b-\x1f\x7f]",notes) \
           or type(expected) is not int or expected < 0:
            raise ValueError("invalid review")
        with self.db() as db:
            db.execute("BEGIN IMMEDIATE")
            row = db.execute("""SELECT r.id,b.phase FROM requests r
                LEFT JOIN builds b ON b.id=r.id AND b.issue=r.external_id
                WHERE r.id=? AND r.actor=?""", (rid,actor)).fetchone()
            if row is None or row["phase"] is not None:
                raise ValueError("not an unstarted owned request")
            latest = db.execute("SELECT seq FROM request_reviews WHERE request_id=? ORDER BY seq DESC LIMIT 1",(rid,)).fetchone()
            if expected != (latest["seq"] if latest else 0):
                raise ValueError("review changed")
            cursor = db.execute("""INSERT INTO request_reviews(request_id,actor,release,decision,notes,created)
                VALUES (?,?,?,?,?,?)""", (rid,actor,release,decision,notes.strip(),now()))
            return {"ok":True,"id":rid,"review_seq":cursor.lastrowid}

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
                    r.page_key,r.kind,r.external_id,r.detail,r.delivery,t.state AS tracker_state,t.checked_at AS tracker_checked_at,
                    t.observed_at AS tracker_observed_at,
                    b.phase,b.head,b.pr,b.ci,b.checked,b.evidence,b.updated AS build_updated,
                    v.seq AS review_seq,v.decision AS review_decision,v.notes AS review_notes,v.created AS review_created,v.release AS review_release,
                    p.seq AS plan_seq,p.release AS plan_release,p.review_seq AS plan_review_seq,p.state AS plan_state,
                    p.scope AS plan_scope,p.instruction AS plan_instruction,p.explanation AS plan_explanation
                FROM requests r LEFT JOIN tracker_status t
                  ON t.request_id=r.id AND t.external_id=r.external_id
                LEFT JOIN builds b ON b.id=r.id AND b.issue=r.external_id
                LEFT JOIN request_reviews v ON v.seq=(SELECT MAX(seq) FROM request_reviews WHERE request_id=r.id)
                LEFT JOIN development_plans p ON p.seq=(SELECT MAX(seq) FROM development_plans WHERE id=r.id)
                WHERE r.actor=? AND (? IS NULL OR r.page_key=?)
                ORDER BY r.created DESC,r.id DESC LIMIT 15""", (actor,page,page))
            return {"ok": True, "requests": [dict(row) | {"sdk_release_enabled": self.sdk_release_enabled, "sdk_plan_enabled": self.sdk_release_enabled, "sdk_source_plan_enabled": self.sdk_release_enabled} for row in rows]}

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
        if observed:
            self.refresh_build(provider, row["id"])
        return state

    def refresh_build(self, provider, key):
        with self.db() as db:
            build = db.execute("SELECT * FROM builds WHERE id=?", (key,)).fetchone()
        if not build or not build["pr"] or build["phase"] == "stopped":
            return
        try:
            ci = provider.check_build(build)
        except Exception:
            ci = "unknown"
        ci, _, evidence = ci.partition(":")
        with self.db() as db:
            db.execute("UPDATE builds SET ci=?,evidence=?,checked=? WHERE id=? AND head=? AND pr=? AND phase=?",
                       (ci, evidence, now(), key, build["head"], build["pr"], build["phase"]))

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
        valid_read = payload is None and (suffix == "" or re.fullmatch(r"/(?:(?:issues|pulls)/[1-9][0-9]{0,18}|actions/runs\?head_sha=[a-f0-9]{40}&per_page=100)", suffix))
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
            limit = 2097152 if suffix.startswith("/actions/runs?") else 262144
            data = result.read(limit + 1)
            if len(data) > limit:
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


    def check_build(self, build):
        pr = self.request("/pulls/" + str(build["pr"]))
        if (pr["number"] != build["pr"] or pr["head"]["repo"]["full_name"] != REPO
                or pr["base"]["repo"]["full_name"] != REPO or pr["base"]["ref"] != "develop"
                or pr["head"]["ref"] != "feature/cc-" + build["id"]
                or pr["head"]["sha"] != build["head"]):
            raise ValueError("unverified head")
        if pr["merged"] is True:
            if not valid(r"[a-f0-9]{40}", pr["merge_commit_sha"]):
                raise ValueError("unverified merge")
            return "merged:" + pr["merge_commit_sha"]
        if pr["state"] != "open":
            return "failed"
        data = self.request("/actions/runs?head_sha=" + build["head"] + "&per_page=100")
        runs = data["workflow_runs"]
        if len(runs) != data["total_count"] or any(r["head_sha"] != build["head"] for r in runs):
            raise ValueError("incomplete checks")
        runs = [r for r in runs if r["event"] in ("push", "pull_request")
                and r["head_branch"] == pr["head"]["ref"] and r["head_repository"]["full_name"] == REPO]
        if any(r["status"] == "completed" and r["conclusion"] not in ("success", "skipped", "neutral")
               for r in runs):
            return "failed"
        if not runs or any(r["status"] != "completed" for r in runs):
            return "testing" if runs else "unknown"
        required = {("pull_request", ".github/workflows/" + name + ".yml") for name in (
            "office-test-all-modules-auto", "office-test-source-gate", "office-deal-regression",
            "crm-baseline-workflow", "crm-award-mariadb", "office-mail-provisioning-smoke",
            "office-project-portfolio-attention-contract")}
        required.add(("push", ".github/workflows/office-test-all-modules-auto.yml"))
        if not required.issubset({(r["event"], r["path"]) for r in runs if r["conclusion"] == "success"}):
            return "unknown"
        if pr["draft"]:
            return "draft"
        return "review"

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
            elif isinstance(r, dict) and r.get("action") == "review":
                response = self.server.outbox.review(r)
            elif isinstance(r, dict) and r.get("action") == "release-for-development":
                response = self.server.outbox.release_for_development(r)
            elif isinstance(r, dict) and r.get("action") == "request-plan":
                response = self.server.outbox.request_plan(r)
            elif isinstance(r, dict) and r.get("action") == "approve-plan":
                response = self.server.outbox.approve_plan(r)
        except Exception:
            pass
        self.wfile.write(json.dumps(response, ensure_ascii=False).encode() + b"\n")


def trusted_directory(path):
    info = path.lstat()
    if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o022:
        raise RuntimeError("unsafe service directory")


def dispatch_cycle(outbox, provider, allow_public, dispatch_enabled, status_enabled, run_build=None):
    """Bound each tick to the existing issue work plus at most one explicit build."""
    result = outbox.dispatch_one(provider, allow_public) if dispatch_enabled else "idle"
    if result == "idle" and status_enabled:
        result = outbox.refresh_one(provider, allow_public)
    # Continuous status refresh (or an intake backlog) must not starve builds.
    sdk_result = run_build() if run_build is not None else "idle"
    return result, sdk_result


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("command", choices=("serve", "dispatch-one", "build"))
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
    sdk_enabled = os.environ.get("CC_DEV_SDK_RELEASE_ENABLED") == "true"
    outbox = Outbox(STATE, sdk_release_enabled=sdk_enabled)
    if args.command == "build":
        # Explicit operator command only. Never reachable from the socket or timer.
        import importlib.util
        spec = importlib.util.spec_from_file_location("build", pathlib.Path(__file__).with_name("codex") / "build.py")
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        module.command(outbox, GitHubProvider, now)
        return
    if args.command == "dispatch-one":
        dispatch_enabled = os.environ.get("CC_DEV_ISSUES_DISPATCH_ENABLED") == "true"
        status_enabled = os.environ.get("CC_DEV_ISSUES_STATUS_ENABLED") == "true"
        if not dispatch_enabled and not status_enabled and not sdk_enabled:
            raise SystemExit("External delivery, status reads and SDK releases disabled")
        credentials = pathlib.Path(os.environ["CREDENTIALS_DIRECTORY"]) / "github-issues-token"
        token = credentials.read_text(encoding="ascii").strip()
        provider = GitHubProvider(token)
        allow_public = os.environ.get("CC_DEV_PUBLIC_ISSUES_ENABLED") == "true"
        def run_build():
            secret = pathlib.Path(os.environ["CREDENTIALS_DIRECTORY"]) / "codex-api-key"
            # Missing key never consumes a queued authorization.
            key = secret.read_text().strip() if secret.is_file() else ""
            if not key:
                return "sdk-credential-unavailable"
            import importlib.util
            spec = importlib.util.spec_from_file_location("build", pathlib.Path(__file__).with_name("codex") / "build.py")
            module = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(module)
            result = module.run_authorized(outbox, provider, now, allow_public, key)
            return module.run_plan(outbox, provider, now, allow_public, key, valid_scope, valid_instruction) if result == "idle" else result

        result, sdk_result = dispatch_cycle(outbox, provider, allow_public, dispatch_enabled,
                                             status_enabled, run_build if sdk_enabled else None)
        print(result)
        if sdk_result != "idle":
            print(sdk_result)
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
