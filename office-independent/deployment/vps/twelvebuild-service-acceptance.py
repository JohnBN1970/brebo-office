#!/usr/bin/env python3
"""Root-only, explicit Office-test oneshot acceptance; never used by a timer."""
import hashlib
import json
import os
from pathlib import Path
import pwd
import re
import stat
import subprocess
import sys
import tempfile
import time

CURRENT = Path("/srv/brebo/office-test/current")
RELEASES = Path("/srv/brebo/office-test/releases")
STATE = Path("/run/brebo-office-test-twelvebuild-acceptance")
BOOT = Path("/proc/sys/kernel/random/boot_id")
SYSTEMD = Path("/etc/systemd/system")
ENV = Path("/etc/brebo")
SPECS = {
    "details": (
        "brebo-office-test-twelvebuild-details.service", "brebo-12build",
        "26545f1375631e8c67ae0521a0d899fad4589586",
        ("office-test-12build.env", "office-test-12build-sync.env",
         "office-test-12build-details.env"),
        "TWELVEBUILD_DETAILS_PREFLIGHT=PASS", "TWELVEBUILD_DETAILS=PASS",
    ),
    "auto": (
        "brebo-office-test-twelvebuild-auto-leads.service", "brebo-12build-leads",
        "3b8d3836160b11925c6a621ea673671d4802061b",
        ("office-test-12build-auto-leads.env",),
        "TWELVEBUILD_AUTO_PREFLIGHT=PASS", "TWELVEBUILD_AUTO_LEADS=PASS",
    ),
}


def require(condition):
    if not condition:
        raise ValueError("Acceptance proof unavailable or changed")


def private(path, mode, directory=False):
    info = path.lstat()
    require(info.st_uid == info.st_gid == 0 and stat.S_IMODE(info.st_mode) == mode)
    require(stat.S_ISDIR(info.st_mode) if directory else
            stat.S_ISREG(info.st_mode) and info.st_nlink == 1)


def command(*args):
    # No raw service output, secrets or exception details are published.
    return subprocess.run(args, check=True, text=True, capture_output=True,
                          timeout=720).stdout


def properties(unit):
    names = ("LoadState", "ActiveState", "FragmentPath", "DropInPaths",
             "NeedDaemonReload", "Type", "User", "Result")
    result = command("/usr/bin/systemctl", "show", "--no-pager", "--all",
                     "--property=" + ",".join(names), unit)
    return dict(line.split("=", 1) for line in result.splitlines() if "=" in line)


def context(kind, sha):
    require(re.fullmatch(r"[a-f0-9]{40}", sha))
    release = RELEASES / sha
    link = CURRENT.lstat()
    require(stat.S_ISLNK(link.st_mode))
    require(CURRENT.resolve(strict=True) == release and
            (release / ".office-source-sha").read_text().strip() == sha)
    unit, user, expected, env_names, _, _ = SPECS[kind]
    path = SYSTEMD / unit
    private(path, 0o644)
    data = path.read_bytes()
    blob = hashlib.sha1(b"blob " + str(len(data)).encode() + b"\0" + data).hexdigest()
    require(blob == expected)
    require(properties(unit) == {
        "LoadState": "loaded", "ActiveState": "inactive",
        "FragmentPath": str(path), "DropInPaths": "", "NeedDaemonReload": "no",
        "Type": "oneshot", "User": user, "Result": "success",
    })
    for name in ("brebo-office-test-twelvebuild.service",
                 "brebo-office-test-twelvebuild.timer"):
        require(command("/usr/bin/systemctl", "show", "--property=ActiveState",
                        "--value", name).strip() == "inactive")
    fingerprints = {}
    for name in env_names:
        env = ENV / name
        private(env, 0o600)
        fingerprints[name] = hashlib.sha256(env.read_bytes()).hexdigest()
    boot = BOOT.read_text().strip().replace("-", "")
    require(re.fullmatch(r"[a-f0-9]{32}", boot))
    uid = pwd.getpwnam(user).pw_uid
    require(uid > 0)
    current_link = CURRENT.lstat()
    generation = (link.st_dev, link.st_ino, link.st_ctime_ns)
    require(generation == (current_link.st_dev, current_link.st_ino, current_link.st_ctime_ns))
    return {"release": sha, "release_link": list(generation),
            "unit": unit, "blob": blob, "boot": boot,
            "uid": uid, "configuration": fingerprints}


def journal(*args):
    output = command("/usr/bin/journalctl", "--boot", "--no-pager", "--quiet",
                     "--output=json",
                     "--output-fields=MESSAGE,_UID,_SYSTEMD_UNIT,_SYSTEMD_INVOCATION_ID",
                     *args)
    return [json.loads(line) for line in output.splitlines() if line]


def cursor_valid(cursor):
    return isinstance(cursor, str) and 0 < len(cursor) <= 1024 and "\n" not in cursor


def journal_cursor():
    command("/usr/bin/journalctl", "--sync")
    records = journal("--lines=1")
    require(len(records) == 1 and cursor_valid(records[0].get("__CURSOR")))
    return records[0]["__CURSOR"]


def validate_window(records, ctx, cutoff, preflight, success):
    """Only accept fresh trusted journald records from one actual invocation."""
    require(isinstance(cutoff, int) and 0 < cutoff <= time.monotonic_ns() // 1000)
    fresh = []
    for entry in records:
        if (entry.get("_SYSTEMD_UNIT") != ctx["unit"] or
                entry.get("_UID") != str(ctx["uid"]) or
                entry.get("_BOOT_ID") != ctx["boot"]):
            continue
        stamp = int(entry["__MONOTONIC_TIMESTAMP"])
        if stamp >= cutoff:
            fresh.append(entry)
    require(bool(fresh))
    invocations = {entry.get("_SYSTEMD_INVOCATION_ID") for entry in fresh}
    require(len(invocations) == 1)
    invocation = next(iter(invocations))
    require(isinstance(invocation, str) and re.fullmatch(r"[a-f0-9]{32}", invocation)
            and invocation != "0" * 32)
    messages = [entry.get("MESSAGE") for entry in fresh]
    require(messages.count(preflight) == messages.count(success) == 1 and
            messages.index(preflight) < messages.index(success))
    end = records[-1].get("__CURSOR")
    require(cursor_valid(end))
    return invocation, end


def window(ctx, cursor, cutoff, kind):
    require(cursor_valid(cursor))
    command("/usr/bin/journalctl", "--sync")
    records = journal("--unit=" + ctx["unit"], "--after-cursor=" + cursor)
    return validate_window(records, ctx, cutoff, SPECS[kind][4], SPECS[kind][5])


def proof_path(kind, create):
    if create:
        STATE.mkdir(mode=0o700, exist_ok=True)
    private(STATE, 0o700, directory=True)
    return STATE / (kind + ".json")


def write_proof(path, data):
    temporary = None
    try:
        with tempfile.NamedTemporaryFile(mode="w", dir=STATE, delete=False) as handle:
            temporary = Path(handle.name)
            json.dump(data, handle, sort_keys=True)
            handle.flush()
            os.fsync(handle.fileno())
        private(temporary, 0o600)
        os.replace(temporary, path)
    finally:
        if temporary is not None:
            temporary.unlink(missing_ok=True)


def record(kind, sha):
    path = proof_path(kind, create=True)
    # A failed or interrupted re-acceptance must never retain earlier evidence.
    path.unlink(missing_ok=True)
    before = context(kind, sha)
    cursor = journal_cursor()
    cutoff = time.monotonic_ns() // 1000
    # Synchronous start is allowed ONLY from the separately confirmed acceptance mode.
    command("/usr/bin/systemctl", "--no-ask-password", "--job-mode=fail",
            "start", before["unit"])
    invocation, end = window(before, cursor, cutoff, kind)
    require(context(kind, sha) == before)
    write_proof(path, {"context": before, "cursor": cursor, "cutoff": cutoff,
                       "invocation": invocation, "end": end})


def verify(kind, sha):
    path = proof_path(kind, create=False)
    private(path, 0o600)
    require(path.stat().st_size <= 8192)
    data = json.loads(path.read_text())
    current = context(kind, sha)
    require(data["context"] == current)
    # Any later unit journal entry (including a new failed/skipped job), journal loss,
    # reboot, release or configuration change requires fresh explicit acceptance.
    invocation, end = window(current, data["cursor"], data["cutoff"], kind)
    require(invocation == data["invocation"] and end == data["end"])
    require(context(kind, sha) == current)


def main():
    os.umask(0o077)
    try:
        require(os.geteuid() == 0 and len(sys.argv) == 4)
        mode, kind, sha = sys.argv[1:]
        require(kind in SPECS and mode in ("record", "verify"))
        (record if mode == "record" else verify)(kind, sha)
    except Exception:
        print("TWELVEBUILD_SERVICE_ACCEPTANCE=BLOCKED", file=sys.stderr)
        return 2
    print("TWELVEBUILD_SERVICE_ACCEPTANCE=PASS")
    return 0


if __name__ == "__main__":
    sys.exit(main())
