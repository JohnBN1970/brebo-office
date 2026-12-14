#!/usr/bin/env python3
"""Synthetic documents; no real client files or AI provider."""
import hashlib
import io
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch
import zipfile

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "calc"))
import import_project_document_evidence as evidence


def docx(text):
    stream = io.BytesIO()
    with zipfile.ZipFile(stream, "w") as archive:
        archive.writestr("word/document.xml", text)
    return stream.getvalue()


def sample_pdf():
    stream = b"BT /F1 12 Tf 40 700 Td (Projectadres: Teststraat 10, 1234 AB Teststad) Tj ET"
    objects = [
        b"<< /Type /Catalog /Pages 2 0 R >>",
        b"<< /Type /Pages /Count 1 /Kids [3 0 R] >>",
        b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>",
        b"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
        b"<< /Length " + str(len(stream)).encode() + b" >>\nstream\n" + stream + b"\nendstream",
    ]
    data = b"%PDF-1.4\n"
    offsets = [0]
    for i, item in enumerate(objects, 1):
        offsets.append(len(data))
        data += str(i).encode() + b" 0 obj\n" + item + b"\nendobj\n"
    xref = len(data)
    data += b"xref\n0 6\n0000000000 65535 f \n"
    for offset in offsets[1:]:
        data += f"{offset:010d} 00000 n \n".encode()
    return data + b"trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n" + str(xref).encode() + b"\n%%EOF\n"


class EvidenceTests(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.scanner = evidence.Scanner(Path(folder.name))

    def scan(self, name, data):
        plan, captured = self.scanner.plan(name, len(data))
        if captured is not None:
            captured.extend(data)
        return self.scanner.inspect(name, hashlib.sha256(data).hexdigest(), plan, captured)

    def test_explicit_site_and_billing_kept_distinct(self):
        raw = ("Offerteaanvraag\nProjectnummer: P-100\nProjectadres:\n"
               "Teststraat 10\n1234 AB Teststad\nFactuuradres: Administratielaan 9\n"
               "5678 CD Elders\nOpdrachtgever: Voorbeeld BV\n").encode()
        result = self.scan("aanvraag.txt", raw)
        self.assertEqual(result["state"], "text_scanned")
        self.assertEqual(result["source_sha256"], hashlib.sha256(raw).hexdigest())
        by_field = {f["field"]: f for f in result["findings"]}
        self.assertEqual(by_field["site_address"]["value"], "Teststraat 10 / 1234 AB Teststad")
        self.assertIn("Administratielaan", by_field["billing_address"]["value"])
        self.assertEqual(by_field["site_address"]["locator"], {"kind":"text","number":1,"line":3})
        self.assertEqual(by_field["project_reference"]["value"], "P-100")
        self.assertTrue(all(f["review_required"] for f in result["findings"]))

    def test_docx_paragraph_and_no_xml_entities(self):
        xml = '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Projectadres: Teststraat 10</w:t></w:r></w:p><w:p><w:r><w:t>1234 AB Teststad</w:t></w:r></w:p></w:body></w:document>'
        result = self.scan("bestek.docx", docx(xml))
        self.assertEqual(result["state"], "text_scanned")
        self.assertEqual(result["findings"][0]["locator"]["kind"], "paragraph")
        self.assertIn("1234 AB", result["findings"][0]["value"])
        hostile = '<!DOCTYPE a [<!ENTITY x SYSTEM "file:///etc/passwd">]>' + xml
        self.assertEqual(self.scan("unsafe.docx", docx(hostile))["state"], "invalid_document")

    def test_unsupported_invalid_and_budget(self):
        self.assertEqual(self.scan("beeld.jpg", b"fixture")["state"], "unsupported_format")
        self.assertEqual(self.scan("a.calc", b"fixture")["state"], "native_calc_review_required")
        self.assertEqual(self.scan("fake.pdf", b"fixture")["state"], "invalid_document")
        self.assertEqual(self.scan("binary.txt", b"\0\1")["state"], "invalid_document_or_parser_failed")
        with patch.object(evidence, "MAX_DOCUMENTS", 0):
            self.assertEqual(self.scan("later.txt", b"Projectadres: Teststraat")["state"], "batch_analysis_limit")

    def test_postcode_alone_not_site_and_no_page_crossing(self):
        r = self.scan("brief.txt", b"Teststraat 10\n1234 AB Teststad")
        self.assertTrue(any(f["field"] == "unclassified_postal_address" for f in r["findings"]))
        self.assertFalse(any(f["field"] == "site_address" for f in r["findings"]))
        r, _ = evidence.find_evidence([("page",1,"Projectadres:"),("page",2,"Teststraat 10")])
        self.assertFalse(any(f["field"] == "site_address" for f in r))

    def test_actual_pdf_text_if_local_parser_available(self):
        if not evidence.PDF_BINARY.is_file():
            self.assertEqual(self.scan("a.pdf", sample_pdf())["state"], "parser_unavailable")
            return
        r = self.scan("a.pdf", sample_pdf())
        self.assertEqual(r["state"], "text_scanned")
        self.assertTrue(any(f["field"] == "site_address" and f["locator"]["kind"] == "page"
                            and "Teststraat" in f["value"] for f in r["findings"]))


if __name__ == "__main__":
    unittest.main()
