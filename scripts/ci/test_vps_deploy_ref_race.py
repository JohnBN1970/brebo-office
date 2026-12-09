#!/usr/bin/env python3
"""Exercise the actual remote SHA guard using an isolated local Git history."""
import os
from pathlib import Path
import subprocess
import tempfile

root = Path(__file__).resolve().parents[2]
deploy = (root / "scripts/deployment/deploy_office_test_vps.sh").read_text()
workflow = (root / ".github/workflows/office-test-all-modules-auto.yml").read_text()
start = "# BEGIN VPS_REF_GUARD"
end = "# END VPS_REF_GUARD"
assert deploy.count(start) == deploy.count(end) == 1
guard = deploy.split(start, 1)[1].split(end, 1)[0]
assert deploy.index(end) < deploy.index('if [ ! -d "$RELEASE" ]; then')
assert "VPS_RELEASE_SUPERSEDED=" in guard
assert "merge-base --is-ancestor" in guard
assert "VPS_RELEASE_REF_DIVERGED" in guard
assert "VPS_RELEASE_RESULT=SKIPPED_NEWER_DEVELOP" in workflow
assert "grep -q '^VPS_RELEASE_SUPERSEDED='" in workflow
assert workflow.index('VPS_RELEASE_RESULT=SKIPPED_NEWER_DEVELOP') < workflow.index('VPS_READINESS_DIAGNOSTICS_START')

def git(repo, *args):
    return subprocess.check_output(["git", "-C", str(repo), *args], text=True, stderr=subprocess.DEVNULL).strip()

def make_commit(repo, message, contents):
    (repo / "fixture.txt").write_text(contents)
    git(repo, "add", "fixture.txt")
    git(repo, "commit", "-qm", message)
    return git(repo, "rev-parse", "HEAD")

with tempfile.TemporaryDirectory() as temp:
    repo = Path(temp) / "repo"
    repo.mkdir()
    git(repo, "init", "-q")
    git(repo, "config", "user.email", "test@example.invalid")
    git(repo, "config", "user.name", "CI Test")
    original = make_commit(repo, "old", "old")
    newer = make_commit(repo, "new", "new")
    git(repo, "update-ref", "refs/remotes/origin/develop", newer)

    def check(sha):
        env = dict(os.environ, REPO=str(repo), SHA=sha)
        return subprocess.run(
            ["bash", "-e", "-u", "-o", "pipefail", "-c", guard],
            env=env, text=True, capture_output=True, check=False,
        )

    current = check(newer)
    assert current.returncode == 0 and "VPS_RELEASE_SUPERSEDED" not in current.stdout
    superseded = check(original)
    assert superseded.returncode == 0
    assert f"VPS_RELEASE_SUPERSEDED={original} CURRENT_DEVELOP={newer}" in superseded.stdout

    git(repo, "checkout", "-q", "--orphan", "diverged")
    diverged = make_commit(repo, "divergent", "divergent")
    rejected = check(diverged)
    assert rejected.returncode != 0
    assert "VPS_RELEASE_REF_DIVERGED" in rejected.stderr
    assert "VPS_RELEASE_SUPERSEDED" not in rejected.stdout

print("VPS_RELEASE_REF_RACE_CONTRACT_PASS")
