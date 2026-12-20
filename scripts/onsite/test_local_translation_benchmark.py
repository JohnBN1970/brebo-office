import unittest

from prepare_translation_benchmark import build_cases
from run_madlad_local import measurement_signature, number_signature, negation_signature, negations_preserved, enforce_input_length, enforce_output_length, TranslationLengthError
from score_translation_benchmark import chrf, score


LANGS = ("nl", "pl", "uk", "cs", "ro", "tr", "en")
SOURCE = "https://huggingface.co/datasets/google/fleurs"
REV = "70bb2e84b976b7e960aa89f1c648e09c59f894dd"


def row(sid, lang, text):
    return {"source": SOURCE, "license": "CC BY 4.0", "revision": REV,
            "source_id": sid, "language": lang, "reference": text}


class LocalTranslationTests(unittest.TestCase):
    def test_builds_both_directions_for_all_languages(self):
        rows = [row("1", lang, f"{lang} tekst 1200 mm") for lang in LANGS]
        cases = build_cases(rows, 1)
        self.assertEqual(len(cases), 12)
        self.assertTrue(all(c["target_language"] == "nl" or c["source_language"] == "nl"
                            for c in cases))
        self.assertEqual(sum(c["source_language"] == "nl" for c in cases), 6)
        self.assertEqual(sum(c["target_language"] == "nl" for c in cases), 6)

    def test_default_uses_ten_parallel_ids_in_both_directions(self):
        rows = [row(str(sid), lang, f"{lang} tekst {sid} mm")
                for sid in range(10) for lang in LANGS]
        cases = build_cases(rows)
        self.assertEqual(len(cases), 120)
        self.assertEqual(len({case["source_id"] for case in cases}), 10)

    def test_incomplete_parallel_id_is_not_used(self):
        rows = [row("1", lang, lang) for lang in LANGS[:-1]]
        with self.assertRaises(ValueError):
            build_cases(rows, 1)

    def test_duplicate_language_is_rejected(self):
        rows = [row("1", lang, lang) for lang in LANGS]
        rows.append(row("1", "nl", "dubbel"))
        with self.assertRaises(ValueError):
            build_cases(rows, 1)

    def test_numbers_are_preserved_exactly(self):
        self.assertEqual(number_signature("maat 1200 x 1250, 3.5 mm"),
                         ["1200", "1250", "3.5"])
        self.assertNotEqual(number_signature("1200 mm"), number_signature("200 mm"))
        self.assertEqual(number_signature("1200mm"), ["1200"])
        self.assertNotEqual(number_signature("1200mm"), number_signature("200mm"))
        self.assertEqual(number_signature("-3.5 mm"), ["-3.5"])
        self.assertNotEqual(number_signature("-3.5 mm"), number_signature("3.5 mm"))
        self.assertEqual(number_signature("3,5mm"), ["3,5"])
        self.assertEqual(number_signature("1 200 x 1\u00a0250 mm"), ["1200", "1250"])
        self.assertEqual(number_signature("1.200,5 mm"), ["1.200,5"])
        self.assertEqual(measurement_signature("1 200 mm"), [("1200", "mm")])
        self.assertEqual(measurement_signature("1\u00a0200 mm"), [("1200", "mm")])
        self.assertEqual(measurement_signature("1200 mm"), [("1200", "mm")])

    def test_chrf_includes_zero_overlap_orders(self):
        self.assertAlmostEqual(chrf("abcdef", "axxxxx"), 1 / 36, places=6)

    def test_measurement_signature_preserves_units_and_attached_units(self):
        self.assertEqual(measurement_signature("maat 1200mm x 1250 mm, 3.5 cm"),
                         [("1200", "mm"), ("1250", "mm"), ("3.5", "cm")])
        self.assertEqual(measurement_signature("1200 millimeters"), [("1200", "mm")])
        self.assertEqual(measurement_signature("1200 milimetrů"), [("1200", "mm")])
        self.assertEqual(measurement_signature("1200 centimetrů"), [("1200", "cm")])
        self.assertEqual(measurement_signature("1200 santimetre"), [("1200", "cm")])
        self.assertEqual(measurement_signature("1200 мм"), [("1200", "mm")])
        self.assertEqual(measurement_signature("1200 мм²"), [("1200", "mm2")])
        self.assertEqual(measurement_signature("1200 см"), [("1200", "cm")])
        self.assertEqual(measurement_signature("1200 см²"), [("1200", "cm2")])
        self.assertEqual(measurement_signature("1200 м"), [("1200", "m")])
        self.assertEqual(measurement_signature("1200 м²"), [("1200", "m2")])
        self.assertNotEqual(measurement_signature("1200 см"),
                            measurement_signature("1200 м"))
        self.assertNotEqual(measurement_signature("1200 мм"),
                            measurement_signature("1200 мм²"))
        self.assertEqual(measurement_signature("-3.5 mm"), [("-3.5", "mm")])
        self.assertNotEqual(measurement_signature("-3.5 mm"),
                            measurement_signature("3.5 mm"))
        self.assertNotEqual(measurement_signature("1200 mm"),
                            measurement_signature("1200 cm"))

    def test_area_exponent_is_not_counted_as_a_separate_number(self):
        self.assertEqual(number_signature("1200 m²"), ["1200"])
        self.assertEqual(number_signature("1200 m2"), ["1200"])
        self.assertEqual(number_signature("1200m2"), ["1200"])
        self.assertEqual(measurement_signature("1200 m²"), [("1200", "m2")])
        self.assertEqual(measurement_signature("1200 m2"), [("1200", "m2")])

    def test_modifier_first_square_units_are_recognized_and_compared(self):
        self.assertEqual(measurement_signature("3 square meters"), [("3", "m2")])
        self.assertEqual(measurement_signature("3 square centimetres"), [("3", "cm2")])
        self.assertEqual(measurement_signature("3 square millimeters"), [("3", "mm2")])
        self.assertNotEqual(measurement_signature("3 square meters"),
                            measurement_signature("3 square centimeters"))

        self.assertNotEqual(measurement_signature("3.5 cm"),
                            measurement_signature("3.5 mm"))

    def test_benchmark_accepts_spelled_out_measurements(self):
        for text, expected in (("1200 milimetre", [("1200", "mm")]),
                               ("12 santimetre", [("12", "cm")]),
                               ("3 square meters", [("3", "m2")])):
            self.assertEqual(measurement_signature(text), expected)
        self.assertNotEqual(measurement_signature("1200 milimetre"),
                            measurement_signature("1200 santimetre"))

    def test_translation_length_limits_reject_possible_truncation(self):
        enforce_input_length([0] * 512)
        with self.assertRaisesRegex(TranslationLengthError, "input_token_limit"):
            enforce_input_length([0] * 513)
        enforce_output_length(["x"] * 254)
        for size in (255, 256):
            with self.assertRaisesRegex(TranslationLengthError, "output_token_limit"):
                enforce_output_length(["x"] * size)

    def test_negation_signature_detects_instruction_reversal(self):
        self.assertEqual(negation_signature("niet monteren", "nl"), ["not"])
        self.assertTrue(negations_preserved("do not install", "niet monteren", "en", "nl"))
        self.assertFalse(negations_preserved("do not install", "monteren", "en", "nl"))
        self.assertTrue(negations_preserved("install now", "nu monteren", "en", "nl"))
        self.assertFalse(negations_preserved("nu monteren", "monteren", "ro", "nl"))
        self.assertFalse(negations_preserved("do not install", "niet monteren", None, "nl"))
        self.assertFalse(negations_preserved("install", "niet monteren", "en", "nl"))

    def test_score_reports_unit_preservation_separately(self):
        manifest = [{"case_id": "1:pl>nl", "source_language": "pl",
                     "target_language": "nl", "source_text": "okno 1200 mm",
                     "reference_text": "raam 1200 mm"}]
        prediction = {"case_id": "1:pl>nl", "source_language": "pl",
                      "target_language": "nl", "translation": "raam 1200 cm",
                      "numbers_preserved": True, "measurements_preserved": False,
                      "negations_preserved": True}
        result = score(manifest, {"1:pl>nl": prediction})
        self.assertEqual(result["pairs"]["pl->nl"]["number_preservation_rate"], 1)
        self.assertEqual(result["pairs"]["pl->nl"]["measurement_preservation_rate"], 0)
        forged = dict(prediction, measurements_preserved=True)
        with self.assertRaises(ValueError):
            score(manifest, {"1:pl>nl": forged})

    def test_score_reports_negation_mismatch_and_rejects_missing_or_incorrect_flag(self):
        manifest = [{"case_id": "1:en>nl", "source_language": "en",
                     "target_language": "nl", "source_text": "do not install 1200 mm",
                     "reference_text": "niet monteren 1200 mm"}]
        prediction = {"case_id": "1:en>nl", "source_language": "en",
                      "target_language": "nl", "translation": "monteren 1200 mm",
                      "numbers_preserved": True, "measurements_preserved": True,
                      "negations_preserved": False}
        result = score(manifest, {"1:en>nl": prediction})
        self.assertEqual(result["pairs"]["en->nl"]["negation_preservation_rate"], 0)
        correct = dict(prediction, translation="niet monteren 1200 mm", negations_preserved=True)
        self.assertEqual(score(manifest, {"1:en>nl": correct})["pairs"]["en->nl"]["negation_preservation_rate"], 1)
        self.assertEqual(result["pairs"]["en->nl"]["measurement_preservation_rate"], 1)
        for invalid in (dict(prediction, negations_preserved=True),
                        {k: v for k, v in prediction.items() if k != "negations_preserved"}):
            with self.assertRaisesRegex(ValueError, "Negation-preservation flag mismatch"):
                score(manifest, {"1:en>nl": invalid})

    def test_score_requires_complete_prediction_set(self):
        manifest = [{"case_id": "1:pl>nl", "source_language": "pl",
                     "target_language": "nl", "source_text": "okno 1200 mm",
                     "reference_text": "raam 1200 mm"}]
        prediction = {"case_id": "1:pl>nl", "source_language": "pl",
                      "target_language": "nl", "translation": "raam 1200 mm",
                      "numbers_preserved": True, "measurements_preserved": True,
                      "negations_preserved": True}
        result = score(manifest, {"1:pl>nl": prediction})
        self.assertEqual(result["total_cases"], 1)
        self.assertEqual(result["pairs"]["pl->nl"]["wer"], 0)
        self.assertEqual(result["pairs"]["pl->nl"]["number_preservation_rate"], 1)
        with self.assertRaises(ValueError):
            score(manifest, {})


if __name__ == "__main__":
    unittest.main()
