#!/usr/bin/env python3
"""Exercise the actual production-shaped immutable worker package, without VPS or DB."""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

REPO = Path(__file__).resolve().parents[2]
FILES = {
    "import_access_archive.py", "import_access_preview.py",
    "import_project_archive_inventory.py", "import_project_document_evidence.py",
    "prepare_archive_project_documents.py", "process_uploaded_archive.py",
    "process_uploaded_archive.php",
    "import_access_financial_review.py", "import_access_revision_review.py",
    "import_access_native_candidate.py", "import_access_commercial_review.py",
    "import_access_structure_review.py", "review_native_calc_candidate.php",
    "review_uploaded_calc.py",
}


class WorkerReleaseTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.source = self.root / "source"
        self.source.mkdir()
        (self.source / "scripts/calc").mkdir(parents=True)
        for file in FILES:
            shutil.copyfile(REPO/"scripts/calc"/file,self.source/"scripts/calc"/file)
        # A future unrelated script in the same folder must not be packaged.
        (self.source/"scripts/calc/not-allowed.py").write_text("raise RuntimeError('not allowed')\n")
        self.git("init","-q")
        self.git("add",".")
        self.git("-c","user.name=CI fixture","-c","user.email=ci@example.invalid","commit","-qm","fixture")
        self.sha=self.git("rev-parse","HEAD").strip()
        self.release=self.root/"releases"/self.sha
        self.release.mkdir(parents=True)
        (self.release/".office-source-sha").write_text(self.sha+"\n")
        (self.release/"public").mkdir()
        for file in ("Intake/OfficeMount.php","Approval/OfficeTestSiteAdministratorAccess.php","Documents/OfficeArchiveUpload.php"):
            dest=self.release/"src"/file
            dest.parent.mkdir(parents=True,exist_ok=True)
            shutil.copyfile(REPO/"office-independent/src"/file,dest)
        text=(REPO/"scripts/deployment/deploy_office_test_vps.sh").read_text()
        self.functions=text.split("# BEGIN VPS_ARCHIVE_WORKER_PACKAGE\n",1)[1].split("# END VPS_ARCHIVE_WORKER_PACKAGE",1)[0]
        self.target=self.release/"runtime/archive-worker"

    def git(self,*args):
        return subprocess.check_output(["git","-C",str(self.source),*args],text=True)

    def invoke(self,command,ok=True):
        script='set -euo pipefail\nREPO="$1"\nSHA="$2"\n'+self.functions+"\n"+command+' "$3"\n'
        r=subprocess.run(["bash","-c",script,"fixture",str(self.source),self.sha,str(self.release)],capture_output=True,text=True)
        self.assertEqual(r.returncode==0,ok,r.stdout+r.stderr)
        return r

    def test_exact_package_and_fail_closed_retry(self):
        self.invoke("install_archive_worker_package")
        self.invoke("verify_archive_worker_package")
        self.assertEqual({p.name for p in self.target.iterdir()},FILES)
        for file in FILES:
            self.assertEqual((self.target/file).read_bytes(),(self.source/"scripts/calc"/file).read_bytes())
        self.assertEqual(list((self.release/"public").iterdir()),[])
        # Probe both source-checkout and actual release layout, no client data,
        # no DB credentials. CI uses a non-root identity like the VPS worker.
        self.assertNotEqual(os.geteuid(),0)
        php=shutil.which("php")
        self.assertIsNotNone(php)
        env={"PATH":"/usr/bin:/bin","LANG":"C.UTF-8","OFFICE_BASE_PATH":"/office",
             "OFFICE_TEST_ARCHIVE_UPLOAD_ENABLED":"disabled",
             "PYTHONPATH":str(self.source/"scripts/calc")}
        current=self.root/"current"
        current.symlink_to(self.release,target_is_directory=True)
        for entry in (REPO/"scripts/calc/process_uploaded_archive.php",current/"runtime/archive-worker/process_uploaded_archive.php"):
            run=subprocess.run([php,str(entry),"--check-runtime"],capture_output=True,text=True,env=env)
            self.assertEqual(run.returncode,0,run.stdout+run.stderr)
            self.assertIn("OFFICE_ARCHIVE_CLI_RUNTIME=PASS",run.stdout)
            self.assertIn("OFFICE_ARCHIVE_PDF_TEXT=",run.stdout)
            blocked=subprocess.run([php,str(entry),"--next"],capture_output=True,text=True,env=env)
            self.assertNotEqual(blocked.returncode,0)
            self.assertIn("OFFICE_UPLOAD_INVENTORY_BLOCKED",blocked.stderr)
        self.assertEqual({p.name for p in self.target.iterdir()},FILES)
        file=self.target/"process_uploaded_archive.py"
        original=file.read_bytes()
        file.write_bytes(original+b"\n# modified\n")
        self.invoke("verify_archive_worker_package",False)
        file.write_bytes(original)
        (self.target/"extra.py").write_text("unexpected")
        self.invoke("verify_archive_worker_package",False)
        (self.target/"extra.py").unlink()
        file.unlink()
        self.invoke("verify_archive_worker_package",False)
        file.symlink_to(self.source/"scripts/calc"/file.name)
        self.invoke("verify_archive_worker_package",False)
        file.unlink()
        file.write_bytes(original)
        self.invoke("verify_archive_worker_package")
        (self.release/".office-source-sha").write_text("0"*40)
        denied=subprocess.run([php,str(self.target/"process_uploaded_archive.php"),"--check-runtime"],capture_output=True,text=True,env=env)
        self.assertNotEqual(denied.returncode,0)


if __name__=="__main__":
    unittest.main()
