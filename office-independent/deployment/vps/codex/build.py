"""Manual Sandbox operator boundary. No network listener, scheduler or push."""
import json
import os
from pathlib import Path
import re
import subprocess
import signal
import sys
import time
import tempfile

REMOTE = "https://github.com/JohnBN1970/brebo-office.git"
ENV = {"PATH": "/usr/bin:/bin", "GIT_TERMINAL_PROMPT": "0", "GIT_CONFIG_NOSYSTEM": "1"}


def require(condition):
    if not condition:
        raise ValueError("unverified development request")


def git(directory, *args):
    return subprocess.check_output(["git", "-c", "core.hooksPath=/dev/null", *args],
                                   cwd=directory, env=ENV, timeout=120, stderr=subprocess.DEVNULL).decode().strip()


def generate(source, instruction, key, active):
    with tempfile.TemporaryDirectory() as sandbox:
        payload = json.dumps(dict(source=source, instruction=instruction, apiKey=key))
        with subprocess.Popen(["node", str(Path(__file__).with_name("run.mjs").resolve())],
                              stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                              cwd=sandbox, env=ENV, text=True, start_new_session=True) as process:
            deadline = time.monotonic() + 270
            try:
                while active() and time.monotonic() < deadline:
                    try:
                        output, _ = process.communicate(payload, timeout=1)
                        require(process.returncode == 0)
                        return json.loads(output)["content"]
                    except subprocess.TimeoutExpired:
                        payload = None
                raise RuntimeError("stopped or expired")
            finally:
                if process.poll() is None:
                    os.killpg(process.pid, signal.SIGKILL)



def develop(directory, task, instruction, key, active):
    directory.mkdir(mode=0o700)
    branch = "feature/cc-" + task["id"]
    git(directory, "init", "-b", branch)
    git(directory, "fetch", "--depth=1", REMOTE, "refs/heads/develop")
    require(git(directory, "rev-parse", "FETCH_HEAD") == task["base"])
    git(directory, "reset", "--hard", "FETCH_HEAD")
    path = directory / task["scope"]
    require(path.resolve() == path.absolute() and path.is_file() and path.stat().st_size <= 65536)
    source = path.read_text(encoding="utf-8")
    require(active())
    content = generate(source, instruction, key, active)
    require(active() and isinstance(content, str) and content.strip() and content != source
            and "\x00" not in content and len(content.encode()) <= 98304)
    path.write_text(content, encoding="utf-8")
    git(directory, "add", "--", task["scope"])
    require(git(directory, "diff", "--cached", "--name-only") == task["scope"])
    git(directory, "diff", "--cached", "--check")
    git(directory, "-c", "user.name=CompanyControl Sandbox", "-c", "user.email=sandbox@example.invalid",
        "commit", "-m", "CompanyControl request #" + str(task["issue"]))
    return git(directory, "rev-parse", "HEAD")


def operate(box, provider, now, data, public=False, key=None, released=False):
    action, rid = data["action"], data["id"]
    require(re.fullmatch("[a-f0-9]{32}", rid))
    with box.db() as db:
        if action == "stop":
            require(db.execute("""UPDATE builds SET phase='stopped',updated=?
                WHERE id=?""", (now(), rid)).rowcount == 1)
            return
        row = db.execute("SELECT * FROM requests WHERE id=? AND state='submitted'", (rid,)).fetchone()
    require(row and row["external_id"] != 2498 and row["delivery"] in ("private", "public-consent"))
    visibility = provider.visibility()
    require(visibility == "private" or (public and visibility == "public" and row["delivery"] == "public-consent"))
    state = provider.issue_state(row["external_id"], rid)
    require(state == "open")
    if action == "link":
        with box.db() as db:
            task = db.execute("SELECT * FROM builds WHERE id=? AND issue=?", (rid, row["external_id"])).fetchone()
        require(task and task["phase"] == "built" and type(data["pr"]) is int and data["pr"] > 0)
        provider.check_build(dict(task) | {"pr": data["pr"]})
        with box.db() as db:
            db.execute("BEGIN IMMEDIATE")
            current = db.execute("SELECT * FROM requests WHERE id=? AND state='submitted'", (rid,)).fetchone()
            require(current and dict(current) == dict(row))
            require(db.execute("""UPDATE builds SET pr=?,phase='linked',updated=?
                WHERE id=? AND issue=? AND phase='built' AND head=? AND base=? AND scope=?""",
                (data["pr"], now(), rid, task["issue"], task["head"], task["base"], task["scope"])).rowcount == 1)
        return
    with box.db() as db:
        db.execute("BEGIN IMMEDIATE")
        if action == "assess":
            require(data["kind"] == row["kind"] and data["feasible"] is True
                    and re.fullmatch("[a-f0-9]{40}", data["base"])
                    and re.fullmatch(r"(?:docs/[\w/-]+\.md|office-independent/(?:resources/[\w/-]+\.(?:css|js)|tests/[\w/-]+Test\.(?:php|js)))", data["scope"], re.ASCII))
            db.execute("INSERT INTO builds(id,issue,phase,scope,base,updated) VALUES (?,?,'assessed',?,?,?)",
                       (rid, row["external_id"], data["scope"], data["base"], now()))
            return
        current = db.execute("SELECT * FROM requests WHERE id=? AND state='submitted'", (rid,)).fetchone()
        require(current and dict(current) == dict(row))
        task = db.execute("SELECT * FROM builds WHERE id=? AND issue=?", (rid, row["external_id"])).fetchone()
        require(task)
        if released:
            auth = db.execute("SELECT * FROM build_authorizations WHERE id=?", (rid,)).fetchone()
            review = db.execute("SELECT * FROM request_reviews WHERE request_id=? ORDER BY seq DESC LIMIT 1", (rid,)).fetchone()
            require(key and auth and review and auth["actor"] == row["actor"] == review["actor"]
                    and auth["review_seq"] == review["seq"] and review["decision"] == "feasible"
                    and auth["release"] == review["release"] == task["base"]
                    and auth["scope"] == task["scope"] and auth["instruction"] == data["instruction"])
        require(action == "start" and task["phase"] in (("release-claimed",) if released else ("assessed", "waiting"))
                and data["scope"] == task["scope"] and data["base"] == task["base"]
                and data["authorize_sdk"] is True and isinstance(data["instruction"], str)
                and 0 < len(data["instruction"].strip()) <= 2000)
        db.execute("UPDATE builds SET phase=?,updated=? WHERE id=?", ("running" if key else "waiting", now(), rid))
    if not key:
        return

    def active():
        with box.db() as db:
            return db.execute("SELECT phase FROM builds WHERE id=?", (rid,)).fetchone()[0] == "running"

    head = None
    try:
        head = develop(Path(box.path).parent / ("cc-" + rid), task, data["instruction"], key, active)
    finally:
        with box.db() as db:
            db.execute("UPDATE builds SET phase=?,head=?,updated=? WHERE id=? AND phase='running'",
                       ("built" if head else "attention", head, now(), rid))


def run_authorized(box, provider, now, public, key):
    """Existing isolated dispatcher consumes one explicit authorization; never retries a claim."""
    if not key or not box.sdk_release_enabled:
        return "idle"
    with box.db() as db:
        db.execute("BEGIN IMMEDIATE")
        if db.execute("SELECT 1 FROM builds WHERE phase IN ('release-claimed','running') LIMIT 1").fetchone():
            return "build-active-or-needs-reconciliation"
        auth = db.execute("""SELECT a.* FROM build_authorizations a
            JOIN builds b ON b.id=a.id WHERE b.phase='release-queued'
            ORDER BY a.created,a.id LIMIT 1""").fetchone()
        if not auth:
            return "idle"
        auth = dict(auth)
        require(db.execute("UPDATE builds SET phase='release-claimed',updated=? WHERE id=? AND phase='release-queued'",
                           (now(), auth["id"])).rowcount == 1)
    try:
        operate(box, provider, now, dict(action="start", id=auth["id"], base=auth["release"],
                scope=auth["scope"], instruction=auth["instruction"], authorize_sdk=True),
                public, key, released=True)
    except Exception:
        with box.db() as db:
            db.execute("UPDATE builds SET phase='attention',updated=? WHERE id=? AND phase='release-claimed'",
                       (now(), auth["id"]))
        return "build-attention"
    with box.db() as db:
        phase = db.execute("SELECT phase FROM builds WHERE id=?", (auth["id"],)).fetchone()
    return "build-" + phase["phase"]


def command(box, provider_type, now):
    data = json.loads(sys.stdin.read(8192))
    if data["action"] == "stop":
        return operate(box, None, now, data)
    directory = Path(os.environ["CREDENTIALS_DIRECTORY"])
    provider = provider_type((directory / "github-issues-token").read_text().strip())
    secret = directory / "codex-api-key"
    key = secret.read_text().strip() if data["action"] == "start" and secret.exists() else None
    operate(box, provider, now, data, os.environ.get("CC_DEV_PUBLIC_ISSUES_ENABLED") == "true", key)
    if data["action"] == "link":
        box.refresh_build(provider, data["id"])
