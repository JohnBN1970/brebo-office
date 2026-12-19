import unittest
from evaluate_hybrid_whisper import evaluate, route


def prediction(text, lang="nl", confidence=0.99):
    return {"transcript": text, "language": lang, "language_probability": confidence, "seconds": 1.0}


class HybridTests(unittest.TestCase):
    def test_numeric_agreement_never_clears_review(self):
        row = prediction("Kozijn 1200 mm")
        self.assertTrue(route(row, row)["review"])

    def test_no_silent_measurement_correction(self):
        result = route(prediction("1200 mm"), prediction("1250 mm"))
        self.assertTrue(result["review"])
        self.assertIn("transcript_disagreement", result["reasons"])

    def test_written_dimension_label(self):
        row = prediction("Breedte twaalfhonderd")
        self.assertTrue(route(row, row)["second_read"])

    def test_low_probability_and_disagreement(self):
        result = route(prediction("Vítejte", "cs", .65), prediction("Вітаю", "uk"))
        self.assertIn("language_disagreement", result["reasons"])
        self.assertTrue(result["review"])

    def test_confident_text_is_only_unflagged_not_verified(self):
        manifest = [{"file": "a.wav", "language": "nl", "reference": "goedemorgen"}]
        result = evaluate(manifest, {"a.wav": prediction("goedenavond")},
                          {"a.wav": prediction("goedemorgen")})["reports"]["turbo_first"]
        self.assertEqual(result["second_read"], 0)
        self.assertEqual(result["unflagged_nonexact_text"], 1)
        self.assertEqual(result["unflagged_wer"], 1.0)

    def test_require_complete_pair(self):
        with self.assertRaises(ValueError):
            evaluate([{"file": "a.wav"}], {}, {})


if __name__ == "__main__":
    unittest.main()
