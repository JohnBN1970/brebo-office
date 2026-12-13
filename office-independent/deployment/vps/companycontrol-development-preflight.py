#!/usr/bin/env python3
"""Read-only inventory for the Sandbox development-request broker.

No service starts, database reads, permission changes, separate credential-file
reads, network requests, or deployment. Pool configuration is inspected in memory;
no raw configuration values are printed. Outputs only bounded observations.
"""
import grp
import os
from pathlib import Path
import pwd
import re
import stat
import subprocess
import sys

POOL = Path("/etc/php/8.3/fpm/pool.d/brebo-office-test.conf")
POOL_NAME = "brebo-office-test"
FPM_SOCKET = "/run/php/brebo-office-test.sock"
BROKER = "brebo-office-test-development"
SOCKET = Path("/run/" + BROKER + "/requests.sock")
STATE_DIR = Path("/var/lib/" + BROKER)
CURRENT = Path("/srv/brebo/office-test/current")
FORBIDDEN = {"root", "www-data", "brebo-deploy", BROKER}
FLAG = "env[OFFICE_TEST_DEVELOPMENT_REQUESTS_ENABLED]"
IDENT = re.compile(r"[a-z_][a-z0-9_-]{0,62}")


def pool_fields(text):
    """Recognize only unambiguous declarations, not a general FPM parser."""
    fields = {}
    sections = []
    for line in text.splitlines():
        line = line.strip()
        if not line or line.startswith((";", "#")):
            continue
        if line.startswith("[") and line.endswith("]"):
            sections.append(line[1:-1])
            continue
        key, sep, value = line.partition("=")
        key = key.strip()
        if not sep or key not in {"user", "group", "listen", FLAG, "include"}:
            continue
        if key in fields or key == "include":
            return None
        fields[key] = value.strip()
    if len(sections) != 1:
        return None
    return sections[0], fields


def peer_class(user):
    if not isinstance(user, str) or not IDENT.fullmatch(user):
        return "UNCONFIRMED"
    if user in FORBIDDEN:
        return "BLOCKED_SHARED_OR_PRIVILEGED"
    return "SEPARATE_NAME_ONLY"


def read_config(path):
    try:
        info = path.lstat()
        if not stat.S_ISREG(info.st_mode) or info.st_uid != 0 or info.st_mode & 0o022 or info.st_size > 1_000_000:
            return None
        return pool_fields(path.read_text(encoding="utf-8"))
    except (OSError, UnicodeError):
        return None


def service_active(unit):
    try:
        result = subprocess.run(["systemctl", "is-active", unit], capture_output=True,
                                text=True, timeout=5, check=False)
        return "ACTIVE" if result.returncode == 0 and result.stdout.strip() == "active" else "NOT_CONFIRMED_ACTIVE"
    except (OSError, subprocess.TimeoutExpired):
        return "UNCONFIRMED"


def private_directory(path, uid):
    try:
        info = path.lstat()
        return stat.S_ISDIR(info.st_mode) and info.st_uid == uid and stat.S_IMODE(info.st_mode) == 0o700
    except OSError:
        return False


def active_release():
    try:
        target = CURRENT.resolve(strict=True)
        if target.parent != CURRENT.parent / "releases" or not re.fullmatch(r"[a-f0-9]{40}", target.name):
            return None
        marker = target / ".office-source-sha"
        info = marker.lstat()
        if not stat.S_ISREG(info.st_mode) or info.st_size > 64 or marker.read_text(encoding="ascii").strip() != target.name:
            return None
        if CURRENT.resolve(strict=True) != target:
            return None
        return target
    except (OSError, UnicodeError):
        return None


def runtime_peers(uid):
    """Observe only effective UID of exact pool worker process titles."""
    count = 0
    mismatch = False
    try:
        for directory in Path("/proc").iterdir():
            if not directory.name.isdigit():
                continue
            try:
                title = (directory / "cmdline").read_bytes()[:4096].split(b"\0", 1)[0].strip()
                if title != b"php-fpm: pool brebo-office-test":
                    continue
                lines = (directory / "status").read_text(encoding="ascii", errors="replace").splitlines()
                row = next((line.split() for line in lines if line.startswith("Uid:")), [])
                if len(row) != 5:
                    mismatch = True
                    continue
                count += 1
                if int(row[2]) != uid:
                    mismatch = True
            except (OSError, ValueError):
                continue
    except OSError:
        return "UNCONFIRMED"
    if mismatch:
        return "MISMATCH"
    return "MATCHING_WORKERS_OBSERVED" if count else "NO_WORKER_OBSERVED"


def self_test():
    sample = "[brebo-office-test]\nuser = sandbox-fpm\ngroup = sandbox\nlisten = /run/php/brebo-office-test.sock\n" + FLAG + " = enabled\n"
    name, fields = pool_fields(sample)
    assert name == POOL_NAME and fields["listen"] == FPM_SOCKET and fields[FLAG] == "enabled"
    assert pool_fields(sample + "user = other\n") is None
    assert pool_fields(sample + "include = /tmp/*.conf\n") is None
    assert pool_fields(sample + "[another]\n") is None
    for user in FORBIDDEN:
        assert peer_class(user) == "BLOCKED_SHARED_OR_PRIVILEGED"
    assert peer_class("sandbox-fpm") == "SEPARATE_NAME_ONLY"
    assert peer_class("$OTHER") == "UNCONFIRMED"
    print("COMPANYCONTROL_DEVELOPMENT_PREFLIGHT_SELF_TEST=PASS")


def main():
    if sys.argv[1:] == ["--self-test"]:
        self_test()
        return 0
    if sys.argv[1:] or os.geteuid() != 0:
        print("ROOT_READ_ONLY_AUDIT_REQUIRED")
        return 2
    print("COMPANYCONTROL_DEVELOPMENT_PREFLIGHT=READ_ONLY")
    release = active_release()
    print("SANDBOX_RELEASE=" + (release.name if release else "UNCONFIRMED"))
    needed = ("public/office-development-request.php",
              "src/Approval/OfficeDevelopmentContext.php",
              "deployment/vps/companycontrol-development-broker.py",
              "deployment/vps/" + BROKER + ".service")
    print("SIDEBAR_SOURCE=" + ("PRESENT" if release and all(
        (release / file).is_file() and not (release / file).is_symlink() for file in needed) else "NOT_CONFIRMED"))
    parsed = read_config(POOL)
    fields = parsed[1] if parsed and parsed[0] == POOL_NAME else {}
    print("FPM_POOL=" + ("EXPECTED_SOCKET_DECLARED" if fields.get("listen") == FPM_SOCKET else "UNCONFIRMED"))
    user = fields.get("user")
    classification = peer_class(user)
    print("FPM_PEER=" + classification)
    if classification == "SEPARATE_NAME_ONLY":
        try:
            account = pwd.getpwnam(user)
            shared = []
            unreadable = 0
            for other in POOL.parent.glob("*.conf"):
                if other == POOL:
                    continue
                item = read_config(other)
                if item is None:
                    unreadable += 1
                    continue
                other_user = item[1].get("user")
                if other_user:
                    try:
                        if pwd.getpwnam(other_user).pw_uid == account.pw_uid:
                            shared.append(True)
                    except KeyError:
                        unreadable += 1
            if account.pw_uid == 0 or shared:
                print("FPM_UID_INVENTORY=BLOCKED_SHARED_OR_ROOT")
            elif unreadable:
                print("FPM_UID_INVENTORY=PARTIAL")
            else:
                print("FPM_UID_INVENTORY=NO_DUPLICATE_IN_SCANNED_POOL_FILES")
            print("FPM_RUNTIME=" + runtime_peers(account.pw_uid))
            try:
                group = grp.getgrnam(BROKER)
                groups = os.getgrouplist(user, account.pw_gid)
                print("FPM_BROKER_GROUP=" + ("MEMBERSHIP_DECLARED" if group.gr_gid in groups else "MISSING"))
            except KeyError:
                print("FPM_BROKER_GROUP=NOT_PROVISIONED")
        except KeyError:
            print("FPM_ACCOUNT=NOT_CONFIRMED")
    else:
        print("FPM_UID_INVENTORY=NOT_ELIGIBLE_FOR_BROKER")
    value = fields.get(FLAG, "")
    print("REQUEST_FLAG_DECLARATION=" + ("ENABLED" if value == "enabled" else "DISABLED_OR_UNCONFIRMED"))
    try:
        service_uid = pwd.getpwnam(BROKER).pw_uid
        print("BROKER_ACCOUNT=" + ("PRESENT_NONROOT" if service_uid else "BLOCKED_ROOT"))
        print("BROKER_STATE_DIRECTORY=" + ("PRIVATE" if private_directory(STATE_DIR, service_uid) else "UNCONFIRMED"))
    except KeyError:
        print("BROKER_ACCOUNT=NOT_PROVISIONED")
    print("BROKER_SERVICE=" + service_active(BROKER + ".service"))
    print("EXTERNAL_DISPATCH_TIMER=" + service_active(BROKER + "-dispatch.timer"))
    try:
        socket_info = SOCKET.lstat()
        print("BROKER_SOCKET=" + ("SOCKET_PRESENT" if stat.S_ISSOCK(socket_info.st_mode) else "UNCONFIRMED"))
    except OSError:
        print("BROKER_SOCKET=NOT_PRESENT")
    print("FULL_UID_GROUP_STORAGE_AND_RUNTIME_ISOLATION=REQUIRES_PRIVILEGED_REVIEW")
    print("BROWSER_ACCEPTANCE=REQUIRED")
    print("ACTIVATION_AUTHORIZED=NO")
    return 0


if __name__ == "__main__":
    sys.exit(main())
