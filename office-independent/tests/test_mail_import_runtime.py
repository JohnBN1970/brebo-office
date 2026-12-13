import importlib.util
import pathlib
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
"""

class RuntimeTest(unittest.TestCase):
    def test_only_required_environment(self):
        env=runtime.pool_environment(FIXTURE)
        self.assertEqual(env["OFFICE_MAIL_IMPORT_COLLECTOR"],"beheer@testmail.brebobv.nl")
        self.assertEqual(env["OFFICE_MAIL_BOARD_SCHEMA_VERIFIED"],"enabled")
        self.assertNotIn("OPENAI_API_KEY",env)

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

if __name__=="__main__":
    unittest.main()
