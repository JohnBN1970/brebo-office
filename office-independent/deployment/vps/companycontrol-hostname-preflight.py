#!/usr/bin/env python3
"""Read-only CompanyControl hostname migration inventory.

Run on the actual Office-test VPS. No configuration edits, credentials,
database connection, HTTP requests, deployment, DNS updates or reloads.
DNS and TLS observations alone never authorize a hostname cutover.
"""
import os
from pathlib import Path
import re
import socket
import ssl
import subprocess
import sys

HOSTS = (
    "office-test.brebobv.nl",
    "ccsb.brebobv.nl",
    "office.brebobv.nl",
    "cc.brebobv.nl",
)
BASE = Path("/srv/brebo/office-test")
SOCKET = Path("/run/php/brebo-office-test.sock")


def run(args, timeout=15):
    try:
        p = subprocess.run(args, stdin=subprocess.DEVNULL, capture_output=True,
                           timeout=timeout, check=False)
        return p.returncode, p.stdout.decode("utf-8", errors="replace")
    except (OSError, subprocess.TimeoutExpired):
        return None, ""


def declared_names(config):
    # This is an inventory of exact, simple server_name declarations.
    # It deliberately does not claim that a name belongs to an isolated vhost.
    names = set()
    for line in config.splitlines():
        line = line.split("#", 1)[0].strip()
        match = re.fullmatch(r"server_name\s+([^;{}]+);", line)
        if match:
            names.update(match.group(1).split())
    return names


def references(source):
    return [host for host in HOSTS if re.search(
        r"(?<![A-Za-z0-9.-])" + re.escape(host) + r"(?![A-Za-z0-9.-])",
        source)]


def dns_observation(host):
    status, output = run(["getent", "ahosts", host], timeout=10)
    if status != 0:
        return "NOT_CONFIRMED"
    addresses = set()
    for line in output.splitlines():
        fields = line.split()
        if not fields:
            continue
        try:
            socket.inet_pton(socket.AF_INET, fields[0])
        except OSError:
            try:
                socket.inet_pton(socket.AF_INET6, fields[0])
            except OSError:
                continue
        addresses.add(fields[0])
    return f"RESOLVED_{len(addresses)}_ADDRESSES" if addresses else "NOT_CONFIRMED"


def local_tls(host):
    # Never disable certificate validation or substitute the legacy hostname.
    try:
        context = ssl.create_default_context()
        with socket.create_connection(("127.0.0.1", 443), timeout=5) as conn:
            with context.wrap_socket(conn, server_hostname=host):
                return "VERIFIED"
    except (OSError, ssl.SSLError):
        return "NOT_CONFIRMED"


def inventory_release():
    release = (BASE / "current").resolve()
    if release.parent != BASE / "releases" or not re.fullmatch(r"[a-f0-9]{40}", release.name):
        print("SANDBOX_RELEASE=NOT_CONFIRMED")
        return
    marker = release / ".office-source-sha"
    try:
        if marker.is_symlink() or marker.read_text(encoding="ascii").strip() != release.name:
            raise ValueError("unverified marker")
    except (OSError, UnicodeError, ValueError):
        print("SANDBOX_RELEASE=NOT_CONFIRMED")
        return
    print("SANDBOX_RELEASE=" + release.name)
    counts = dict.fromkeys(HOSTS, 0)
    incomplete = False
    for dirname in ("src", "public", "resources", "deployment"):
        root = release / dirname
        if not root.is_dir():
            incomplete = True
            continue
        for directory, dirs, files in os.walk(root, followlinks=False):
            dirs[:] = [d for d in dirs if not (Path(directory) / d).is_symlink()]
            for filename in files:
                path = Path(directory) / filename
                if path.suffix not in {".php", ".py", ".sh", ".js", ".css", ".yml", ".yaml", ".json"} or path.is_symlink():
                    continue
                try:
                    if not path.is_file() or path.stat().st_size > 4_000_000:
                        incomplete = True
                        continue
                    found = references(path.read_text(encoding="utf-8", errors="replace"))
                    for host in found:
                        counts[host] += 1
                        # Never print source lines or configuration values.
                        rel = str(path.relative_to(release))
                        if re.fullmatch(r"[A-Za-z0-9_./-]+", rel):
                            print(f"SOURCE_REFERENCE host={host} file={rel}")
                        else:
                            incomplete = True
                except OSError:
                    incomplete = True
    for host, count in counts.items():
        print(f"SOURCE_REFERENCE_COUNT host={host} files={count}")
    print("SOURCE_INVENTORY=" + ("PARTIAL" if incomplete else "SCANNED_RELEASE_TEXT_ONLY"))


def self_test():
    sample = """# server_name cc.brebobv.nl;
server_name office-test.brebobv.nl ccsb.brebobv.nl;
server_name *.brebobv.nl;
server_name office.brebobv.nl; # ignored comment
"""
    assert declared_names(sample).intersection(HOSTS) == set(HOSTS[:3])
    assert references("https://office-test.brebobv.nl/office-test/") == [HOSTS[0]]
    assert references("https://ccsb.brebobv.nl:443/") == [HOSTS[1]]
    assert not references("https://x.cc.brebobv.nl/ cc.brebobv.nl.example.invalid")
    assert references(" ".join(HOSTS)) == list(HOSTS)
    print("COMPANYCONTROL_HOSTNAME_PREFLIGHT_SELF_TEST=PASS")


def main():
    if sys.argv[1:] == ["--self-test"]:
        self_test()
        return 0
    if sys.argv[1:] or os.geteuid() != 0:
        print("ROOT_READ_ONLY_AUDIT_REQUIRED")
        return 2
    print("COMPANYCONTROL_HOSTNAME_PREFLIGHT=READ_ONLY")
    status, config = run(["nginx", "-T"])
    names = declared_names(config) if status == 0 else set()
    print("NGINX_CONFIG_TEST=" + ("PASS" if status == 0 else "NOT_CONFIRMED"))
    for host in HOSTS:
        declaration = ("DECLARED" if host in names else "NOT_FOUND_IN_SIMPLE_DECLARATIONS") if status == 0 else "NOT_CONFIRMED"
        print(f"HOST={host} DNS={dns_observation(host)} NGINX_NAME={declaration}")
    print("SANDBOX_FPM_SOCKET=" + ("PRESENT" if SOCKET.is_socket() else "NOT_CONFIRMED"))
    # Probe only the two sandbox names locally. No live HTTP or database request.
    for host in HOSTS[:2]:
        print(f"LOCAL_SANDBOX_TLS host={host} status={local_tls(host)}")
    inventory_release()
    print("VHOST_FPM_DB_AND_SESSION_ISOLATION=REQUIRES_PRIVILEGED_REVIEW")
    print("CROSS_REPOSITORY_APP_AND_API_COMPATIBILITY=REQUIRES_ACCEPTANCE")
    print("CUTOVER_AUTHORIZED=NO")
    return 0


if __name__ == "__main__":
    sys.exit(main())
