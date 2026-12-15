-- Registered additive Office-test migration for canonical Calc price-source metadata.
-- Preserve all existing quantities, costs, issued quotations and accepted budgets.
ALTER TABLE calculation_lines
  ADD COLUMN IF NOT EXISTS price_source_type ENUM('manual','article','recipe','supplier_quote') NOT NULL DEFAULT 'manual',
  ADD COLUMN IF NOT EXISTS office_source_id VARCHAR(128) NULL,
  ADD COLUMN IF NOT EXISTS source_reference VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS source_supplier VARCHAR(255) NULL,
  ADD COLUMN IF NOT EXISTS source_unit_price DECIMAL(19,4) NULL,
  ADD COLUMN IF NOT EXISTS source_price_date DATE NULL,
  ADD COLUMN IF NOT EXISTS source_document_id VARCHAR(128) NULL,
  ADD COLUMN IF NOT EXISTS source_details TEXT NULL;
