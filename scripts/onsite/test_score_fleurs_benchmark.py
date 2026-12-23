import unittest
from score_fleurs_benchmark import score, tokens, distance


class BenchmarkTests(unittest.TestCase):
    def test_unicode(self):
        self.assertEqual(tokens("Příliš, ŻÓŁĆ!"), ["příliš", "żółć"])
        self.assertEqual(tokens("Україна"), ["україна"])

    def test_distance(self):
        self.assertEqual(distance(["1200", "mm"], ["1250", "mm"]), 1)
        self.assertEqual(distance(["a"], ["a", "b"]), 1)

    def test_missing_and_wrong_language(self):
        manifest = [
            {"file": "pl.wav", "language": "pl", "reference": "dwa okna"},
            {"file": "uk.wav", "language": "uk", "reference": "два вікна"},
        ]
        result = score(manifest, {"pl.wav": {"language": "nl", "transcript": "dwa okna"}})
        self.assertEqual(result["pl"]["wer"], 0)
        self.assertEqual(result["pl"]["language_accuracy"], 0)
        self.assertEqual(result["uk"]["wer"], 1)
        self.assertEqual(result["uk"]["missing"], 1)

    def test_unknown_prediction(self):
        with self.assertRaises(ValueError):
            score([], {"unknown.wav": {}})


if __name__ == "__main__":
    unittest.main()
