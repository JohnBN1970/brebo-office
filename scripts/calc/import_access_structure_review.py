"""Read-only structural candidate; never interprets source labels as approved headings."""
from import_access_financial_review import NULL, number
from import_access_native_candidate import require, candidate_with_commercial

def structure(tables, digest):
    report = candidate_with_commercial(tables, digest)
    rows = tables["data"]
    require(len(rows) <= 10000, "structure_limit")
    groups, paragraphs, closures, leaves = {}, {}, {}, []
    priced = {int(p["source_key"].split(":")[1]) for p in report["pairs"]}
    seen = set()
    for ordinal, row in enumerate(rows, 1):
        kind = row["rectype"]
        require(kind in ("0", "4", "8", "16"), "unknown_structure_type")
        group, paragraph = row.get("groep"), row.get("paragraaf")
        require(isinstance(group, str) and group not in ("", NULL), "missing_group")
        require(isinstance(paragraph, str), "missing_paragraph")
        key = (group, paragraph)
        if kind in ("8", "16"):
            target = groups if kind == "8" else closures
            require(group not in target, "ambiguous_group")
            target[group] = ordinal
        elif kind == "4":
            require(key not in paragraphs, "ambiguous_paragraph")
            paragraphs[key] = ordinal
        else:
            position = (key, row.get("volgnr"), row.get("tabs"))
            require(all(isinstance(v, str) and v not in ("", NULL) for v in position[1:]), "missing_position")
            require(position not in seen, "ambiguous_leaf_position")
            seen.add(position)
            leaves.append((ordinal, key))
        if ordinal not in priced and kind == "0":
            require(all(number(row, field, True) == 0 for field in
                        ("aantal", "prijs", "kosteneh", "norm", "minuten")),
                    "unmapped_financial_leaf")
    require(set(groups) == set(closures) and bool(groups), "group_closure_mismatch")
    require(all(g in groups for g, _ in paragraphs), "orphan_paragraph")
    require(all(key in paragraphs for _, key in leaves), "orphan_leaf")
    links = []
    for key, ordinal in paragraphs.items():
        links.append({"ordinal": ordinal, "parent_ordinal": groups[key[0]], "kind": "paragraph_candidate"})
    for ordinal, key in leaves:
        links.append({"ordinal": ordinal, "parent_ordinal": paragraphs[key],
                      "kind": "priced_leaf" if ordinal in priced else "nonfinancial_leaf_candidate"})
    for group, ordinal in groups.items():
        links.append({"ordinal": ordinal, "parent_ordinal": None, "kind": "group_candidate"})
        links.append({"ordinal": closures[group], "parent_ordinal": ordinal, "kind": "closure_candidate"})
    require(sorted(x["ordinal"] for x in links) == list(range(1, len(rows)+1)), "incomplete_structure")
    return {"contract": "office-calc-access-structure-evidence-v1", "source_sha256": digest,
            "records": sorted(links, key=lambda x: x["ordinal"]),
            "source_records": rows, "structure_semantics_verified": False,
            "canonical_import_performed": False, "import_approved": False}
