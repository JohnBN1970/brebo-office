"""Bounded offline source evidence, never verified business facts.

No OCR, macros, network/provider calls, execution of embedded data or canonical
record writes. PDF text uses a fixed local Poppler executable, if available.
"""
import io
import os
from pathlib import Path, PurePosixPath
import re
import resource
import subprocess
import tempfile
import xml.etree.ElementTree as ET
import zipfile

MAX_DOCUMENT = 16 * 1024 ** 2
MAX_INPUT = 256 * 1024 ** 2
MAX_DOCUMENTS = 250
MAX_TEXT = 1024 ** 2
MAX_XML = 2 * 1024 ** 2
MAX_PDF_PAGES = 20
MAX_LINES = 10000
MAX_FINDINGS = 12
PDF_BINARY = Path("/usr/bin/pdftotext")
SUPPORTED = {".pdf", ".docx", ".txt"}
W = "{http://schemas.openxmlformats.org/wordprocessingml/2006/main}"
LABELS = (
    ("site_address", r"projectadres|projectlocatie|werklocatie|werkadres|bouwlocatie|objectadres|adres van het werk|uitvoeringsadres|locatie van het werk"),
    ("billing_address", r"factuuradres|correspondentieadres|postadres|afzenderadres"),
    ("project_reference", r"projectnummer|projectnr\.?|werknummer|werknr\.?"),
    ("project_name", r"projectnaam|naam project|naam van het werk"),
    ("customer_name", r"opdrachtgever|klant|aanvrager"),
)
LABEL_RE = [(field, re.compile(r"^\s*(" + pattern + r")\s*(?::\s*|[-–]\s*|\s+|$)(.*)$", re.I))
            for field, pattern in LABELS]
NL_POSTAL = re.compile(r"(?<![A-Za-z0-9])([1-9]\d{3})\s?([A-Z]{2})(?![A-Za-z0-9])")
HEADING = re.compile(r"^\s*(offerteaanvraag|offerte|opdrachtbevestiging|bestek|opleverrapport|inspectierapport|werkomschrijving)\s*[:.]?\s*$", re.I)


def clean(value, limit=240):
    return " ".join("".join(c if c.isprintable() or c in "\t\r\n" else " " for c in value).split())[:limit]


def decode(raw):
    text = raw.decode("utf-8-sig", errors="strict")
    if any(ord(c) < 32 and c not in "\t\r\n\f" for c in text):
        raise ValueError("binary_text")
    return text


def pdf_limits():
    resource.setrlimit(resource.RLIMIT_AS, (512 * 1024 ** 2,) * 2)
    resource.setrlimit(resource.RLIMIT_CPU, (8, 8))
    resource.setrlimit(resource.RLIMIT_FSIZE, (MAX_TEXT, MAX_TEXT))
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))


def pdf_segments(raw, staging):
    if not raw.startswith(b"%PDF-"):
        return "invalid_document", []
    if not PDF_BINARY.is_file() or not os.access(PDF_BINARY, os.X_OK):
        return "parser_unavailable", []
    try:
        with tempfile.TemporaryDirectory(prefix="document-text-", dir=staging) as folder:
            root = Path(folder)
            source, output = root / "source.pdf", root / "text.txt"
            fd = os.open(source, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
            with os.fdopen(fd, "wb") as stream:
                stream.write(raw)
            result = subprocess.run(
                [str(PDF_BINARY), "-f", "1", "-l", str(MAX_PDF_PAGES),
                 "-enc", "UTF-8", "-layout", str(source), str(output)],
                cwd=root, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                stderr=subprocess.DEVNULL, env={"PATH": "/usr/bin:/bin", "LANG": "C.UTF-8"},
                preexec_fn=pdf_limits, timeout=12, check=False)
            if result.returncode or not output.is_file() or output.stat().st_size > MAX_TEXT:
                return "parser_failed_or_limited", []
            with output.open("rb") as stream:
                text = decode(stream.read(MAX_TEXT + 1))
            return "text_scanned", [("page", i + 1, page) for i, page in enumerate(text.split("\f")[:MAX_PDF_PAGES])]
    except subprocess.TimeoutExpired:
        return "parser_failed_or_limited", []


def docx_segments(raw):
    # Read only the bounded main document XML. No relationships, embedded
    # objects, macros, links, or secondary archive extraction.
    with zipfile.ZipFile(io.BytesIO(raw)) as archive:
        entries = [item for item in archive.infolist() if item.filename == "word/document.xml"]
        if len(entries) != 1 or entries[0].file_size > MAX_XML:
            return "invalid_or_limited_document", []
        with archive.open(entries[0]) as stream:
            xml = stream.read(MAX_XML + 1)
        if len(xml) > MAX_XML:
            return "invalid_or_limited_document", []
    text = decode(xml)
    if re.search(r"<!\s*(?:DOCTYPE|ENTITY)\b", text, re.I):
        return "invalid_document", []
    root = ET.fromstring(text)
    if root.tag != W + "document":
        return "invalid_document", []
    segments = []
    total = 0
    for i, paragraph in enumerate(root.iter(W + "p"), 1):
        content = "".join(node.text or "" if node.tag == W + "t" else
                          "\t" if node.tag == W + "tab" else
                          "\n" if node.tag == W + "br" else ""
                          for node in paragraph.iter())
        total += len(content.encode("utf-8"))
        if i > MAX_LINES or total > MAX_TEXT:
            return "parser_failed_or_limited", []
        segments.append(("paragraph", i, content))
    return "text_scanned", segments


def find_evidence(segments):
    lines = []
    for kind, number, text in segments:
        for index, value in enumerate(text.splitlines(), 1):
            value = clean(value, 400)
            if value:
                lines.append(({"kind": kind, "number": number, "line": index}, value))
                if len(lines) >= MAX_LINES:
                    break
        if len(lines) >= MAX_LINES:
            break
    findings, seen = [], set()

    def add(field, value, locator, label):
        value = clean(value)
        key = (field, value.casefold(), locator["kind"], locator["number"], locator["line"])
        if value and key not in seen and len(findings) < MAX_FINDINGS:
            seen.add(key)
            findings.append({"field": field, "value": value, "label": clean(label, 80),
                             "locator": locator, "review_required": True})

    # Explicit labels take precedence. An address label does not prove that
    # the physical building is a unique register object.
    for i, (loc, text) in enumerate(lines):
        for field, matcher in LABEL_RE:
            match = matcher.match(text)
            if not match:
                continue
            value = match[2].strip()
            if field in ("site_address", "billing_address"):
                # Include up to two adjacent lines, stopping at another
                # label or heading. Never cross a PDF page.
                parts = [value] if value else []
                for next_loc, next_text in lines[i + 1:i + 3]:
                    if loc["kind"] == "page" and next_loc["number"] != loc["number"]:
                        break
                    if any(m.match(next_text) for _, m in LABEL_RE) or HEADING.match(next_text):
                        break
                    if len(next_text) > 160:
                        break
                    if parts and NL_POSTAL.search(" ".join(parts)):
                        break
                    parts.append(next_text)
                    if len(parts) >= 2:
                        break
                value = " / ".join(parts)
            add(field, value, loc, match[1])
            break
        heading = HEADING.match(text)
        if heading:
            add("document_role_hint", heading[1], loc, "documentkop")
    # Other NL postcode observations are unclassified, not project addresses.
    for loc, text in lines:
        if NL_POSTAL.search(text):
            add("unclassified_postal_address", text, loc, "postcodepatroon")
    return findings, bool(lines)


class Scanner:
    def __init__(self, staging):
        self.staging = staging
        self.planned = 0
        self.input_bytes = 0

    def plan(self, member, size):
        extension = PurePosixPath(member).suffix.lower()
        if extension == ".calc":
            return "native_calc_review_required", None
        if extension not in SUPPORTED:
            return "unsupported_format", None
        if not 0 < size <= MAX_DOCUMENT:
            return "document_size_limit", None
        if self.planned >= MAX_DOCUMENTS or self.input_bytes + size > MAX_INPUT:
            return "batch_analysis_limit", None
        self.planned += 1
        self.input_bytes += size
        return "planned", bytearray()

    def inspect(self, member, digest, plan, capture):
        evidence = {"state": plan, "source_sha256": digest, "review_required": True,
                    "findings": [], "coverage": "none"}
        if plan != "planned":
            return evidence
        extension = PurePosixPath(member).suffix.lower()
        try:
            if extension == ".txt":
                if len(capture) > MAX_TEXT:
                    evidence["state"] = "document_size_limit"
                    return evidence
                status, segments = "text_scanned", [("text", 1, decode(bytes(capture)))]
            elif extension == ".docx":
                status, segments = docx_segments(capture)
            else:
                status, segments = pdf_segments(capture, self.staging)
            evidence["state"] = status
            if status == "text_scanned":
                findings, has_text = find_evidence(segments)
                evidence["state"] = "text_scanned" if has_text else "no_text_ocr_or_review_required"
                evidence["coverage"] = {".pdf": "first_20_pages_bounded", ".docx": "main_document_paragraphs_bounded"}.get(extension, "text_lines_bounded")
                evidence["findings"] = findings
        except (OSError, ValueError, UnicodeError, ET.ParseError, zipfile.BadZipFile,
                NotImplementedError, RuntimeError, EOFError, subprocess.SubprocessError):
            evidence["state"] = "invalid_document_or_parser_failed"
        return evidence
