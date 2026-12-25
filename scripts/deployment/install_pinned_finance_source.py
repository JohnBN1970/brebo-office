#!/usr/bin/python3 -I
"""Install reviewed PHP sources locally as root. Run only a verified copy of this installer."""
import hashlib
import os
from pathlib import Path
import shutil
import stat
import subprocess
import tempfile

TARGET = Path('/usr/local/lib/brebo-office-test-finance/f390b8f4f0845e33349ca0996c72da059c244b0a')
SOURCE = Path('/srv/brebo/office-test/current')
PINS = {
    "bin/office-finance-extraction-worker.php": "d7b32ec0602490c8398dfa1923ed155951d5f93b",
    "bin/office-finance-source-session.php": "a9854068aae54d66372eba203d7091a15da44868",
    "src/Documents/OfficePrivateFileStorage.php": "6e57545d19944240620967177a564569bbf8fe1e",
    "src/Finance/OfficeFinanceAccess.php": "e4cd6d954a45c29d431a5fbaa1baa99b3d1bb316",
    "src/Finance/OfficeFinanceAutomaticMailIntake.php": "a1641c55b917eb6e0d42d35d077edcad47260c2e",
    "src/Finance/OfficeFinanceDraftExtraction.php": "5fbf6fdb664474bbb47b53ddf5b9949f445d2c83",
    "src/Finance/OfficeFinanceExtractionQueue.php": "25fba9292ac3baba0d7bac783852307c2b2bf482",
    "src/Finance/OfficeFinanceMailIntake.php": "fe645353867be74fb0ca4ac05bc593ec35c7c57c",
    "src/Finance/OfficeFinanceMoneybirdRoundTrip.php": "7b3ad5a83aee6d45b922c765bed6264cd6ce00a9",
    "src/Finance/OfficeFinanceNativeSourceSchema.php": "bb8ab9bca5e11857f451a55bf237e2185b10148a",
    "src/Finance/OfficeFinancePrivateStorageRoot.php": "2cbd6cffe524e60ef9df3695b4b397afae31117e",
    "src/Finance/OfficeFinanceUploadBatch.php": "08bd3b3e6f67510eaf014c52c303fa2b1bdec561",
    "src/Finance/OfficeInvoiceLayout.php": "17109fe0be82863c0a15016bff1336d2af5fdb2c"
}

def main():
    if os.geteuid() != 0:
        raise SystemExit('Root installation required')
    parent = TARGET.parent
    parent.mkdir(mode=0o755, exist_ok=True)
    for directory in (parent, *parent.parents):
        mode = directory.lstat()
        if not stat.S_ISDIR(mode.st_mode) or mode.st_uid != 0 or mode.st_mode & 0o022:
            raise SystemExit('Untrusted installation directory')
    if TARGET.exists():
        raise SystemExit('Pinned version already installed; inspect before replacing')
    stage = Path(tempfile.mkdtemp(dir=parent))
    try:
        for name, expected in PINS.items():
            raw = subprocess.check_output(['/usr/sbin/runuser', '-u', 'brebo-deploy', '--',
                                           '/usr/bin/cat', '--', str(SOURCE / name)], timeout=15)
            blob = b'blob ' + str(len(raw)).encode() + b'\0' + raw
            if hashlib.sha1(blob).hexdigest() != expected:
                raise SystemExit('Unexpected source version: ' + name)
            dst = stage / name
            dst.parent.mkdir(parents=True, exist_ok=True)
            dst.write_bytes(raw)
            dst.chmod(0o444)
        for directory, _, _ in os.walk(stage, topdown=False):
            os.chmod(directory, 0o555)
        stage.rename(TARGET)
    finally:
        if stage.exists():
            shutil.rmtree(stage)

if __name__ == '__main__':
    main()
