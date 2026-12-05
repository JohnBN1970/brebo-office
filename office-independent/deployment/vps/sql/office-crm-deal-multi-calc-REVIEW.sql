-- Review only. Do not execute until all launch, access and acceptance paths
-- support multiple drafts and the isolated backup/restore test has passed.
-- Verify actual index names and foreign keys against information_schema first.
-- Add the replacement lookup index before dropping the unique index supporting
-- the opportunity foreign key. Keep uq_calc_draft_calculation unchanged.
ALTER TABLE office_calc_crm_drafts
  ADD INDEX ix_calc_draft_opportunity (opportunity_id),
  DROP INDEX uq_calc_draft_opportunity;
-- No existing rows, calculation identities or versions are modified.
-- Enable OFFICE_CRM_DEAL_MULTI_CALC_SCHEMA_VERIFIED only after verification.
