#!/usr/bin/env python3
"""Exercise the exact workflow step against a locally recreated shallow PR checkout."""
import os
from pathlib import Path
import re
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = ROOT / ".github/workflows/office-test-all-modules-auto.yml"
GUARD = ROOT / "scripts/ci/check_companycontrol_inline_css.py"


def run(*args, cwd=None, env=None, check=True):
    return subprocess.run(args, cwd=cwd, env=env, check=check,
                          text=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE)


def main():
    source = WORKFLOW.read_text()
    block = source.split("      - name: Reject new or changed inline CSS in CompanyControl\n", 1)[1]
    script = block.split("        run: |\n", 1)[1].split("\n      - ", 1)[0]
    script = "\n".join(line[10:] for line in script.splitlines())
    with tempfile.TemporaryDirectory() as work:
        work = Path(work)
        origin = work / "origin"
        clone = work / "shallow"
        origin.mkdir()
        run("git", "init", "-q", cwd=origin)
        run("git", "config", "user.name", "CI fixture", cwd=origin)
        run("git", "config", "user.email", "ci@example.invalid", cwd=origin)
        guard = origin / "scripts/ci/check_companycontrol_inline_css.py"
        guard.parent.mkdir(parents=True)
        guard.write_text(GUARD.read_text())
        page = origin / "office-independent/public/fixture.php"
        page.parent.mkdir(parents=True)
        page.write_text('<div class="old">fixture</div>\n')
        run("git", "add", ".", cwd=origin)
        run("git", "commit", "-qm", "base", cwd=origin)
        base = run("git", "rev-parse", "HEAD", cwd=origin).stdout.strip()
        for i in range(3):
            page.write_text(f'<div class="new">fixture {i}</div>\n')
            run("git", "commit", "-qam", f"advance {i}", cwd=origin)
        run("git", "clone", "-q", "--depth=2", origin.as_uri(), str(clone))
        assert run("git", "cat-file", "-e", base + "^{commit}", cwd=clone, check=False).returncode != 0
        env = dict(os.environ, CSS_BASE=base)
        result = run("bash", "-c", script, cwd=clone, env=env)
        assert "COMPANYCONTROL_INLINE_CSS=PASS" in result.stdout, result.stdout + result.stderr
        page = clone / "office-independent/public/fixture.php"
        page.write_text('<div style="color:red">fixture</div>\n')
        run("git", "config", "user.name", "CI fixture", cwd=clone)
        run("git", "config", "user.email", "ci@example.invalid", cwd=clone)
        run("git", "commit", "-qam", "introduce inline CSS", cwd=clone)
        result = run("bash", "-c", script, cwd=clone, env=env, check=False)
        assert result.returncode != 0 and "COMPANYCONTROL_INLINE_CSS=FAIL" in result.stdout
        result = run("bash", "-c", script, cwd=clone,
                     env=dict(os.environ, CSS_BASE="0" * 40), check=False)
        assert result.returncode != 0
    print("COMPANYCONTROL_CSS_SHALLOW_BASE=PASS")


if __name__ == "__main__":
    main()
