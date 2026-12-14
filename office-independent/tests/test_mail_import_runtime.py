import importlib.util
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
