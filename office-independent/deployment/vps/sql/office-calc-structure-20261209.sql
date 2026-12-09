-- Additive Office-test extension of existing canonical calculation headings.
-- Existing identities, codes, line links and financial values remain intact.
ALTER TABLE office_calc_version_headings
  ADD COLUMN IF NOT EXISTS parent_heading_id BIGINT UNSIGNED NULL,
  ADD KEY IF NOT EXISTS ix_calc_heading_parent (version_id,parent_heading_id,sort_order,id);
