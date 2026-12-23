-- Version-bound draft ordered tail; no activation or price changes.
ALTER TABLE calculation_versions ADD COLUMN IF NOT EXISTS ordered_tail_draft_json LONGTEXT NULL;
