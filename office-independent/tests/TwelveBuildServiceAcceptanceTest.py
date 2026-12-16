#!/usr/bin/env python3
"""Isolated fixtures; no real service, journal, credentials or database access."""
import copy
import importlib.util
import json
from pathlib import Path
import tempfile
import time
import unittest
from unittest.mock import patch

source = Path(__file__).resolve().parents[1] / "deployment/vps/twelvebuild-service-acceptance.py"
spec = importlib.util.spec_from_file_location("acceptance", source)
acceptance = importlib.util.module_from_spec(spec)
spec.loader.exec_module(acceptance)


class AcceptanceTest(unittest.TestCase):
    def setUp(self):
        self.cutoff = time.monotonic_ns() // 1000 - 100
        self.ctx = {"release": "a" * 40, "boot": "b" * 32,
                    "uid": 1001, "unit": acceptance.SPECS["details"][0]}
        self.pre, self.success = acceptance.SPECS["details"][4:]
        self.rows = [self.entry(self.pre, 1), self.entry(self.success, 2)]

    def entry(self, message, index):
        return {"MESSAGE": message, "_UID": str(self.ctx["uid"]),
                "_SYSTEMD_UNIT": self.ctx["unit"], "_BOOT_ID": self.ctx["boot"],
                "_SYSTEMD_INVOCATION_ID": "c" * 32,
                "__MONOTONIC_TIMESTAMP": str(self.cutoff + index),
                "__CURSOR": "cursor-" + str(index)}

    def validate(self, rows):
        return acceptance.validate_window(rows, self.ctx, self.cutoff,
                                          self.pre, self.success)

    def test_completed_oneshot_without_live_timestamp(self):
        self.assertEqual(self.validate(self.rows), ("c" * 32, "cursor-2"))

    def test_missing_failed_stale_or_skipped(self):
        for rows in ([], self.rows[:1], [self.rows[1]],
                     [self.rows[0], self.entry("TWELVEBUILD_DETAILS=DEGRADED", 2)],
                     list(reversed(self.rows))):
            with self.subTest(rows=rows), self.assertRaises(ValueError):
                self.validate(rows)
        old = copy.deepcopy(self.rows)
        for row in old:
            row["__MONOTONIC_TIMESTAMP"] = str(self.cutoff - 1)
        with self.assertRaises(ValueError):
            self.validate(old)

    def test_wrong_service_identity_boot_or_invocation(self):
        for key, value in (("_UID", "0"), ("_SYSTEMD_UNIT", "other.service"),
                           ("_BOOT_ID", "d" * 32),
                           ("_SYSTEMD_INVOCATION_ID", "d" * 32),
                           ("_SYSTEMD_INVOCATION_ID", None)):
            rows = copy.deepcopy(self.rows)
            rows[1][key] = value
            with self.subTest(key=key), self.assertRaises(ValueError):
                self.validate(rows)

    def test_duplicate_or_later_invocation(self):
        with self.assertRaises(ValueError):
            self.validate(self.rows + [self.entry(self.success, 3)])
        later = self.entry(self.pre, 3)
        later["_SYSTEMD_INVOCATION_ID"] = "d" * 32
        with self.assertRaises(ValueError):
            self.validate(self.rows + [later])

    def test_second_service_contract(self):
        self.ctx["unit"] = acceptance.SPECS["auto"][0]
        self.pre, self.success = acceptance.SPECS["auto"][4:]
        self.assertEqual(self.validate([self.entry(self.pre, 1),
                                       self.entry(self.success, 2)]),
                         ("c" * 32, "cursor-2"))

    def test_record_invalidates_old_proof_on_failure_or_release_change(self):
        with tempfile.TemporaryDirectory() as folder:
            proof = Path(folder) / "details.json"
            for failure in ("start", "release"):
                proof.write_text("old")
                contexts = [self.ctx, dict(self.ctx, release="d" * 40)]
                with patch.object(acceptance, "proof_path", return_value=proof), \
                     patch.object(acceptance, "context", side_effect=contexts), \
                     patch.object(acceptance, "journal_cursor", return_value="cursor"), \
                     patch.object(acceptance, "command", side_effect=RuntimeError() if failure == "start" else None), \
                     patch.object(acceptance, "window", return_value=("c" * 32, "end")), \
                     patch.object(acceptance, "write_proof") as write:
                    with self.assertRaises((ValueError, RuntimeError)):
                        acceptance.record("details", self.ctx["release"])
                    self.assertFalse(proof.exists())
                    write.assert_not_called()

    def test_proof_rejects_changed_context_or_later_log(self):
        with tempfile.TemporaryDirectory() as folder:
            proof = Path(folder) / "details.json"
            data = {"context": self.ctx, "cursor": "cursor",
                    "cutoff": self.cutoff, "invocation": "c" * 32, "end": "end"}
            proof.write_text(json.dumps(data))
            for current, result, valid in (
                (self.ctx, ("c" * 32, "end"), True),
                (dict(self.ctx, release="e" * 40), ("c" * 32, "end"), False),
                (dict(self.ctx, configuration={"env": "changed"}), ("c" * 32, "end"), False),
                (dict(self.ctx, boot="e" * 32), ("c" * 32, "end"), False),
                (self.ctx, ("c" * 32, "later"), False),
            ):
                with self.subTest(valid=valid, current=current, result=result), \
                     patch.object(acceptance, "proof_path", return_value=proof), \
                     patch.object(acceptance, "private"), \
                     patch.object(acceptance, "context", return_value=current), \
                     patch.object(acceptance, "window", return_value=result):
                    if valid:
                        acceptance.verify("details", self.ctx["release"])
                    else:
                        with self.assertRaises(ValueError):
                            acceptance.verify("details", self.ctx["release"])


if __name__ == "__main__":
    unittest.main()
