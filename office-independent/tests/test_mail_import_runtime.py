import hashlib
import importlib.util
import subprocess
import pathlib
import os
import shutil
import tempfile
import unittest

SOURCE=pathlib.Path(__file__).resolve().parents[1]/"deployment/vps/office-test-mail-import-runtime.py"
spec=importlib.util.spec_from_file_location("mail_runtime",SOURCE)
runtime=importlib.util.module_from_spec(spec)
spec.loader.exec_module(runtime)

FIXTURE="""[brebo-office-test]
user = brebo-deploy
group = brebo
env[OFFICE_INTAKE_PDO_DSN] = "mysql:host=127.0.0.1;dbname=brebo_office_test"
env[OFFICE_INTAKE_DB_USER] = ci_fixture
env[OFFICE_INTAKE_DB_PASSWORD] = fictitious
env[OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT] = "/srv/fixture/mail"
env[OPENAI_API_KEY] = must_not_forward
env[OFFICE_MAIL_BOARD_SCHEMA_VERIFIED] = enabled
env[OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED] = enabled
env[OFFICE_TEST_CRM_ENABLED] = enabled
env[OFFICE_CRM_AUTH_MODE] = session_only
env[OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED] = enabled
env[OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED] = enabled
env[OFFICE_CRM_RELATIONS_WRITE_ENABLED] = enabled
"""

class RuntimeTest(unittest.TestCase):
    def test_only_required_environment(self):
        env=runtime.pool_environment(FIXTURE)
        self.assertEqual(env["OFFICE_MAIL_IMPORT_COLLECTOR"],"beheer@testmail.brebobv.nl")
        self.assertEqual(env["OFFICE_MAIL_BOARD_SCHEMA_VERIFIED"],"enabled")
        self.assertNotIn("OPENAI_API_KEY",env)
        self.assertNotIn("OFFICE_CRM_RELATIONS_WRITE_ENABLED",env)
        self.assertEqual(env["OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED"],"enabled")
        self.assertEqual(env["OFFICE_CRM_AUTH_MODE"],"session_only")
        self.assertEqual(env["OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED"],"enabled")
        self.assertNotIn("OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED",runtime.pool_environment(
            FIXTURE.replace("env[OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED] = enabled","")))

    def test_fail_closed_config(self):
        for config in (FIXTURE.replace("dbname=brebo_office_test","dbname=production"),
                       FIXTURE.replace("user = brebo-deploy","user = root"),
                       FIXTURE.replace("fictitious","$ENV"),
                       FIXTURE+"\nenv[OFFICE_TEST_MAIL_DELIVERY_ENABLED] = disabled\n",
                       FIXTURE+"\nenv[OFFICE_INTAKE_DB_USER] = other\n"):
            with self.subTest():
                with self.assertRaises(runtime.Blocked):
                    runtime.pool_environment(config)

    def test_split_pool_identity_and_exact_storage(self):
        split=FIXTURE.replace("user = brebo-deploy","user = brebo-office-test").replace("/srv/fixture/mail",runtime.SHARED_ROOT)
        env=runtime.pool_environment(split)
        self.assertEqual(env[runtime.SHARED_MODE],"enabled")
        self.assertEqual(env["OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED"],"enabled")
        self.assertNotIn(runtime.SHARED_MODE,runtime.pool_environment(FIXTURE+
            "\nenv[OFFICE_MAIL_IMPORT_SHARED_STORAGE] = enabled\n"))
        for bad in (split.replace(runtime.SHARED_ROOT,"/srv/brebo/private/production-mail"),
                    split.replace("user = brebo-office-test","user = www-data"),
                    split.replace("group = brebo","group = www-data")):
            with self.assertRaises(runtime.Blocked):
                runtime.pool_environment(bad)

    def test_shared_original_access_and_replay(self):
        # The ACL utility is an existing required runtime dependency.
        self.assertTrue(pathlib.Path("/usr/bin/setfacl").is_file())
        writer=os.getuid()
        group=os.getgid()
        reader=65534 if writer!=65534 else 1000
        with tempfile.TemporaryDirectory() as tmp:
            root=pathlib.Path(tmp)
            root.chmod(0o2700)
            subprocess.run(["/usr/bin/setfacl","-m",
                f"u:{reader}:rwx,g::---,m::rwx,o::---,d:u::rwx,d:u:{reader}:rwx,d:g::---,d:m::rwx,d:o::---",
                str(root)],check=True)
            fd=os.open(root,runtime.DIR_FLAGS)
            try:
                runtime.assert_shared_root(fd,writer,reader,group)
                original=b"synthetic immutable attachment"
                digest=hashlib.sha256(original).hexdigest()
                key=f"originals/{digest[:2]}/{digest}"
                parent=root/"originals"
                prefix=parent/digest[:2]
                parent.mkdir(mode=0o700);prefix.mkdir(mode=0o700)
                path=root/key
                path.write_bytes(original);path.chmod(0o600)
                def rights(path,directory):
                    child=os.open(path,runtime.DIR_FLAGS if directory else runtime.FILE_FLAGS)
                    try:
                        return runtime.shared_original_access(child,writer,reader,group,directory)
                    finally:
                        os.close(child)
                self.assertEqual(rights(parent,True),0)
                self.assertEqual(rights(path,False),0)
                # Wrong hash must not grant even the directory permissions.
                path.write_bytes(b"corrupt")
                with self.assertRaises(runtime.Blocked):
                    runtime.publish_shared_original(fd,key,writer,reader,group)
                self.assertEqual(rights(parent,True),0)
                self.assertEqual(rights(path,False),0)
                path.write_bytes(original)
                runtime.publish_shared_original(fd,key,writer,reader,group)
                self.assertEqual(rights(parent,True),5)
                self.assertEqual(rights(prefix,True),5)
                self.assertEqual(rights(path,False),4)
                self.assertEqual(path.stat().st_mode & 0o777,0o640)
                self.assertEqual(path.read_bytes(),original)
                first=path.stat().st_ctime_ns
                runtime.publish_shared_original(fd,key,writer,reader,group)
                self.assertEqual(path.stat().st_ctime_ns,first)
                self.assertEqual(path.read_bytes(),original)
                for bad in ("../etc/passwd","originals/ff/"+digest):
                    with self.assertRaises(runtime.Blocked):
                        runtime.publish_shared_original(fd,bad,writer,reader,group)
                # Unexpected existing named and dormant group grants are
                # blocked rather than accidentally exposed by a larger mask.
                subprocess.run(["/usr/bin/setfacl","-m","g::r--,m::---",str(path)],check=True)
                with self.assertRaises(runtime.Blocked):
                    runtime.publish_shared_original(fd,key,writer,reader,group)
                self.assertEqual(path.stat().st_mode&0o777,0o600)
                subprocess.run(["/usr/bin/setfacl","-m","g::---,m::r--",str(path)],check=True)
                other=1001 if reader!=1001 and writer!=1001 else 1002
                subprocess.run(["/usr/bin/setfacl","-m",f"u:{other}:r--",str(root)],check=True)
                with self.assertRaises(runtime.Blocked):
                    runtime.assert_shared_root(fd,writer,reader,group)
                subprocess.run(["/usr/bin/setfacl","-x",f"u:{other}",str(root)],check=True)
                runtime.assert_shared_root(fd,writer,reader,group)
                path.unlink()
                path.symlink_to("/etc/passwd")
                with self.assertRaises(OSError):
                    runtime.publish_shared_original(fd,key,writer,reader,group)
            finally:
                os.close(fd)

    def test_private_acl_only(self):
        uid=1000
        self.assertTrue(runtime.needs_acl(0o600,[],uid,4))
        entries=[(1,6,0xffffffff),(2,4,uid),(4,0,0xffffffff),(16,4,0xffffffff),(32,0,0xffffffff)]
        self.assertFalse(runtime.needs_acl(0o640,entries,uid,4))
        self.assertTrue(runtime.needs_acl(0o640,entries,uid,1))
        for mode,acl in ((0o644,[]),(0o640,entries+[(2,4,1001)]),(0o640,[(1,6,0xffffffff),(4,4,0xffffffff),(16,4,0xffffffff),(32,0,0xffffffff)])):
            with self.subTest():
                with self.assertRaises(runtime.Blocked):
                    runtime.needs_acl(mode,acl,uid,4)

    @unittest.skipUnless(shutil.which("setfacl"),"ACL command not available on fixture runner")
    def test_descriptor_acl(self):
        uid=65534 if os.getuid()!=65534 else 1000
        with tempfile.TemporaryDirectory() as tmp:
            file=pathlib.Path(tmp)/"original"
            file.write_bytes(b"synthetic mail fixture")
            file.chmod(0o600)
            fd=os.open(file,runtime.FILE_FLAGS)
            try:
                runtime.grant(fd,uid,4,apply=False)
                self.assertEqual(os.fstat(fd).st_mode & 0o777,0o600)
                runtime.grant(fd,uid,4)
                entries=runtime.acl_entries(fd)
                self.assertFalse(runtime.needs_acl(os.fstat(fd).st_mode,entries,uid,4))
                self.assertTrue(any(tag==2 and perm==4 and identity==uid for tag,perm,identity in entries))
                runtime.grant(fd,uid,4)
                self.assertEqual(file.read_bytes(),b"synthetic mail fixture")
            finally:
                os.close(fd)

if __name__=="__main__":
    unittest.main(verbosity=2)
