import importlib.util
import json
from pathlib import Path
import plistlib
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location("onsite_production", ROOT / "scripts/configure-onsite-production.py")
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class ProductionBuildTest(unittest.TestCase):
    def setUp(self):
        self.env = {
            "ONSITE_PRODUCTION_API_BASE_URL": module.PRODUCTION_BASE,
            "ONSITE_PRODUCTION_RELEASE_SHA": "a" * 40,
            "ONSITE_PRODUCTION_RELEASE_TAG": "release-20261216",
            "ONSITE_PRODUCTION_RUNTIME_VERIFIED": "RELEASE-PRODUCTION",
        }

    def test_explicit_canonical_host_sha_tag_and_approval(self):
        self.assertEqual(module.validate_config(self.env), (module.PRODUCTION_BASE, "a" * 40, "release-20261216"))
        for key in self.env:
            invalid = dict(self.env)
            del invalid[key]
            with self.assertRaises(ValueError):
                module.validate_config(invalid)
        for url in ("https://sboffice.brebobv.nl", "https://office-test.brebobv.nl/office-test",
                    "https://office.brebobv.nl/office-test", "http://office.brebobv.nl",
                    "https://office.brebobv.nl@evil.example"):
            with self.assertRaises(ValueError):
                module.validate_config(dict(self.env, ONSITE_PRODUCTION_API_BASE_URL=url))

    def test_release_checkout_must_match_tag_and_sha(self):
        with patch.object(module.subprocess, "check_output", side_effect=["a" * 40, "a" * 40]):
            module.verify_checkout("a" * 40, "release-20261216")
        with patch.object(module.subprocess, "check_output", side_effect=["a" * 40, "b" * 40]):
            with self.assertRaises(ValueError):
                module.verify_checkout("a" * 40, "release-20261216")

    def test_http_probe_requires_contract_and_non_test_invitation(self):
        denied = (401, json.dumps({"ok": False, "error": "device_not_linked"}).encode())
        with patch.object(module, "read_response", side_effect=[denied] * 3 + [(200, b"<h1>OnSite</h1>")]) as request:
            module.verify_http(module.PRODUCTION_BASE)
            self.assertEqual(request.call_count, 4)
        for result in ((302, b""), (503, b""), (401, b'{"ok":false,"error":"legacy"}')):
            with patch.object(module, "read_response", return_value=result):
                with self.assertRaises(ValueError):
                    module.verify_http(module.PRODUCTION_BASE)
        with patch.object(module, "read_response", side_effect=[denied] * 3 + [(200, b"<h1>OnSite</h1> Office-test")]):
            with self.assertRaises(ValueError):
                module.verify_http(module.PRODUCTION_BASE)

    def test_generated_ios_metadata_only_and_reject_test_app(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "Info.plist"
            original = {"CFBundleDisplayName": "OnSite",
                        "OnSiteAPIBaseURL": "https://sboffice.brebobv.nl",
                        "CFBundleVersion": "5", "NSLocationAlwaysAndWhenInUseUsageDescription": "unchanged"}
            path.write_bytes(plistlib.dumps(original))
            module.configure_ios(path, module.PRODUCTION_BASE)
            expected = dict(original, OnSiteAPIBaseURL=module.PRODUCTION_BASE, OnSiteEnvironment="production")
            self.assertEqual(plistlib.loads(path.read_bytes()), expected)
            module.configure_ios(path, module.PRODUCTION_BASE)
            self.assertEqual(plistlib.loads(path.read_bytes()), expected)
            path.write_bytes(plistlib.dumps(dict(original, CFBundleDisplayName="OnSite Test", OnSiteEnvironment="office-test")))
            before = path.read_bytes()
            with self.assertRaises(ValueError):
                module.configure_ios(path, module.PRODUCTION_BASE)
            self.assertEqual(path.read_bytes(), before)


if __name__ == "__main__":
    unittest.main()
