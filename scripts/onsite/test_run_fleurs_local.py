import hashlib
import json
import sys
import tempfile
import unittest
import wave
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

from run_fleurs_local import main, select_rows


class Samples:
    def astype(self, dtype):
        return self

    def __truediv__(self, value):
        return self


class LocalBenchmarkTests(unittest.TestCase):
    def test_subset_is_deterministic(self):
        rows = [{"file": name, "language": lang} for name, lang in
                [("a.wav", "nl"), ("b.wav", "pl"), ("c.wav", "nl")]]
        self.assertEqual(select_rows(rows, 1), rows[:2])
        self.assertEqual(select_rows(rows, None), rows)
        with self.assertRaises(ValueError):
            select_rows(rows + [rows[-1]], 1)
        with self.assertRaises(ValueError):
            select_rows([], 1)

    def test_local_benchmark_contract(self):
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            model = root / "model"
            model.mkdir()
            for name in ("model.bin", "config.json", "tokenizer.json"):
                (model / name).write_bytes(b"fixture")
            rows = []
            for name, lang in (("uk-0.wav", "uk"), ("uk-1.wav", "uk"), ("cs-0.wav", "cs")):
                path = root / name
                with wave.open(str(path), "wb") as audio:
                    audio.setparams((1, 2, 16000, 0, "NONE", "NONE"))
                    audio.writeframes(b"\x00\x00" * 3200)
                rows.append(dict(file=name, language=lang, reference="1200 mm",
                                 samples=3200, sha256=hashlib.sha256(path.read_bytes()).hexdigest()))
            (root / "manifest.json").write_text(json.dumps(rows))
            calls = []
            def model_factory(path, **kwargs):
                self.assertEqual(Path(path), model)
                self.assertEqual(kwargs, dict(device="cpu", compute_type="int8",
                                              cpu_threads=2, num_workers=1, local_files_only=True))
                def transcribe(samples, **options):
                    self.assertIsNone(options["language"])
                    self.assertEqual(options["task"], "transcribe")
                    self.assertEqual(options["beam_size"], 5)
                    calls.append(options)
                    return iter([SimpleNamespace(text="1200 mm")]), SimpleNamespace(
                        language="uk", language_probability=0.8)
                return SimpleNamespace(transcribe=transcribe)
            out = root / "predictions.jsonl"
            selected = root / "selected.json"
            summary = root / "summary.json"
            argv = ["run_fleurs_local.py", str(root), str(model), str(out),
                    "--workers", "1", "--cpu-threads", "2", "--beam-size", "5",
                    "--per-language", "1", "--selected-manifest", str(selected),
                    "--summary", str(summary)]
            with patch.dict(sys.modules, {"numpy": SimpleNamespace(frombuffer=lambda *a, **k: Samples()),
                                          "faster_whisper": SimpleNamespace(WhisperModel=model_factory)}), \
                 patch.object(sys, "argv", argv), patch("run_fleurs_local.version", return_value="test"):
                main()
            self.assertEqual(len(calls), 2)
            self.assertEqual(json.loads(selected.read_text()), [rows[0], rows[2]])
            result = json.loads(summary.read_text())
            self.assertEqual(result["files"], 2)
            self.assertAlmostEqual(result["audio_seconds"], 0.4)
            self.assertEqual(result["languages"]["uk"]["language_accuracy"], 1)
            self.assertEqual(result["languages"]["cs"]["language_accuracy"], 0)
            self.assertEqual(result["languages"]["cs"]["wer"], 0)
            self.assertTrue(all("language_probability" in json.loads(line)
                                for line in out.read_text().splitlines()))


if __name__ == "__main__":
    unittest.main()
