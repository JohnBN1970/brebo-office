"""Read-only dossier structure proposals from a bounded, hashed archive inventory.

Folder and file names are untrusted hints, never authorization, verified addresses,
customer identities, accepted contracts or canonical IDs. No database or AI calls.
"""
from collections import Counter
import hashlib
from pathlib import PurePosixPath
import re
import unicodedata

CONTRACT = "office-project-archive-inventory-v1"
ROLES = {
    "aanvraag": ("offerteaanvraag", "offerteaanvragen", "aanvraag", "aanvragen", "tender", "aanbesteding", "aanbestedingen"),
    "tekeningen": ("tekening", "tekeningen", "bouwtekening", "bouwtekeningen", "plattegrond", "plattegronden", "bim", "cad"),
    "bestek": ("bestek", "bestekken", "werkomschrijving", "werkomschrijvingen", "technische omschrijving"),
    "calculatie": ("calculatie", "calculaties", "begroting", "begrotingen", "raming", "ramingen"),
    "offerte": ("offerte", "offertes", "prijsaanbieding", "prijsaanbiedingen"),
    "opdracht": ("opdracht", "opdrachten", "opdrachtbevestiging", "opdrachtbevestigingen", "contract", "contracten"),
    "werkvoorbereiding": ("werkvoorbereiding", "werkinstructie", "werkinstructies", "werkplan", "werkplannen"),
    "planning": ("planning", "planningen", "uitvoeringsplanning"),
    "inkoop": ("inkoop", "bestelbon", "bestelbonnen", "inkooporder", "inkooporders"),
    "uitvoering": ("uitvoering", "uitvoeringsdossier", "dagrapport", "dagrapporten"),
    "inspectie": ("inspectie", "inspecties", "opname", "opnames", "meetstaat", "meetstaten"),
    "rapportage": ("rapport", "rapporten", "rapportage", "rapportages", "advies", "adviezen"),
    "oplevering": ("oplevering", "opleveringen", "opleverdossier", "garantie", "garanties"),
    "financieel": ("factuur", "facturen", "financieel", "termijnstaat", "termijnstaten"),
    "correspondentie": ("mail", "mails", "email", "emails", "correspondentie", "brief", "brieven"),
    "foto": ("foto", "fotos", "fotografie", "beeldmateriaal"),
}
GENERIC = {"archief", "archieven", "project", "projecten", "klanten", "opdrachtgevers",
           "werk", "werken", "dossier", "dossiers", "documenten", "bestanden", "diversen",
           "algemeen", "backup", "backups", "data", "historie", "historisch"}
DRAWING_EXT = {".dwg", ".dxf", ".ifc", ".rvt", ".dgn"}
MAIL_EXT = {".eml", ".msg"}
IMAGE_EXT = {".jpg", ".jpeg", ".png", ".heic", ".tif", ".tiff", ".webp"}
NESTED_EXT = {".zip", ".tar", ".gz", ".tgz", ".7z", ".rar", ".bz2", ".xz"}


def normalize(value):
    value = unicodedata.normalize("NFKD", value.casefold())
    value = "".join(c for c in value if not unicodedata.combining(c))
    return " ".join(re.sub(r"[\W_]+", " ", value).split())


def folder_token(name):
    name = re.sub(r"^\s*\d{1,3}[\s._-]+", "", name)
    return normalize(name)


def folder_roles(name):
    token = folder_token(name)
    return sorted(role for role, aliases in ROLES.items() if token in aliases)


def filename_roles(stem):
    name = " " + normalize(stem) + " "
    return sorted(role for role, aliases in ROLES.items()
                  if any(" " + alias + " " in name for alias in aliases))


def generic_folder(name):
    token = folder_token(name)
    return (not token or token in GENERIC or bool(re.fullmatch(r"\d{4}", token))
            or bool(folder_roles(name)))


def classify(entry):
    path = PurePosixPath(entry["member"])
    extension = path.suffix.casefold()
    folders = [(i, role) for i, part in enumerate(path.parts[:-1]) for role in folder_roles(part)]
    nearest = sorted({role for i, role in folders if i == folders[-1][0]}) if folders else []
    by_name = filename_roles(path.stem)
    by_format = (["calculatie"] if extension == ".calc" else
                 ["tekeningen"] if extension in DRAWING_EXT else
                 ["correspondentie"] if extension in MAIL_EXT else
                 ["foto"] if extension in IMAGE_EXT else [])
    hints = sorted(set(nearest + by_name + by_format))
    conflicts = len(hints) > 1
    # Do not silently classify a file based on conflicting filename/folder hints.
    # An image in a drawing folder may be a scanned drawing; it still needs review.
    role = hints[0] if len(hints) == 1 else "onbekend"
    return {"extension": extension, "suggested_role": role, "role_hints": hints,
            "folder_role_hints": nearest, "filename_role_hints": by_name,
            "format_role_hints": by_format,
            "classification_status": "conflicting_hints" if conflicts else
                                     "suggestion_only" if hints else "unclassified",
            "nested_archive": extension in NESTED_EXT,
            "content_inspected": False}


def candidate_folder(parts, allow_fallback=False):
    # First recognized dossier category separates a possible project folder from
    # subfolders. Generic/year/customer wrappers alone do not prove a project.
    for i, part in enumerate(parts):
        if folder_roles(part):
            if i and not generic_folder(parts[i-1]):
                return parts[:i]
            return None
    if allow_fallback and parts and not generic_folder(parts[-1]):
        return parts
    return None


def build_inventory(archive_hash, entries):
    files, directories = [], set()
    roots = set()
    for entry in entries:
        path = PurePosixPath(entry["member"])
        if entry["kind"] == "directory":
            directories.add(entry["member"])
            folders = path.parts
        else:
            folders = path.parts[:-1]
            record = {**entry, **classify(entry)}
            if record.get("document_evidence", {}).get("state") == "text_scanned":
                record["content_inspected"] = True
            files.append(record)
            candidate = candidate_folder(folders)
            if candidate:
                roots.add(candidate)
        for i in range(1, len(folders)+1):
            directories.add("/".join(folders[:i]))
    # A calc file in an unclassified folder is a weaker candidate, never a
    # building or project identity. Do not split subfolders of a known root.
    for record in files:
        if record["extension"] != ".calc":
            continue
        parts = PurePosixPath(record["member"]).parts[:-1]
        if any(parts[:i] in roots for i in range(1, len(parts)+1)):
            continue
        candidate = candidate_folder(parts, allow_fallback=True)
        if candidate:
            roots.add(candidate)

    # Count the original occurrences separately from unique content. Identical
    # drawings in two folders must not merge those project scopes.
    hashes = Counter(record["sha256"] for record in files if record.get("sha256"))
    groups = {}
    for root in sorted(roots):
        folder = "/".join(root)
        identity = hashlib.sha256((archive_hash + "\0" + folder).encode("utf-8")).hexdigest()
        nested = any(root[:i] in roots for i in range(1, len(root)))
        groups[root] = {"candidate_id": identity, "source_folder": folder,
                        "suggested_name": root[-1], "status": "review_required",
                        "basis": "unverified_folder_context", "file_count": 0,
                        "nested_candidate": nested, "role_counts": Counter(),
                        "proposed_checks": ["match_existing_project_or_deal",
                                            "verify_building_addresses_and_existing_records",
                                            "verify_customer_and_roles",
                                            "verify_project_stage_from_documents",
                                            "review_document_roles_and_revisions"],
                        "verified_building_ids": [], "verified_project_id": None,
                        "verified_relation_id": None}
    unassigned = 0
    for record in files:
        parts = PurePosixPath(record["member"]).parts[:-1]
        group = next((groups[parts[:i]] for i in range(len(parts), 0, -1) if parts[:i] in groups), None)
        record["candidate_id"] = group["candidate_id"] if group else None
        record["identical_content_occurrences"] = hashes.get(record.get("sha256"), 0)
        if group is None:
            unassigned += 1
        else:
            group["file_count"] += 1
            group["role_counts"][record["suggested_role"]] += 1
    for group in groups.values():
        group["role_counts"] = dict(sorted(group["role_counts"].items()))
    return {"contract": CONTRACT, "archive_sha256": archive_hash,
            "directories": sorted(directories), "files": files,
            "project_candidates": list(groups.values()), "unassigned_file_count": unassigned,
            "distinct_hashed_content_count": len(hashes),
            "classification_requires_review": True,
            "document_content_inspected": any(record["content_inspected"] for record in files),
            "canonical_records_created": False, "documents_linked": False,
            "source_archive_must_be_retained": True}
