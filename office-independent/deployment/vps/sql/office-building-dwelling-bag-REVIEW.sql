-- REVIEW ONLY: Office-test additive extension of the existing dwelling register.
-- Apply through approved VPS schema/backup/verify procedure, not during source deployment.
-- No data backfill, synthetic BAG IDs, or production writes.
ALTER TABLE office_building_dwellings
  ADD COLUMN bag_vbo_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN bag_address_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
  ADD COLUMN bag_street VARCHAR(255) NULL,
  ADD COLUMN bag_postal_code VARCHAR(32) NULL,
  ADD COLUMN bag_city VARCHAR(160) NULL,
  ADD COLUMN bag_area_m2 INT UNSIGNED NULL,
  ADD COLUMN bag_use VARCHAR(255) NULL,
  ADD COLUMN bag_pand_ids JSON NULL,
  ADD COLUMN bag_verified_at TIMESTAMP NULL DEFAULT NULL,
  ADD COLUMN entrance_label VARCHAR(80) NULL,
  ADD UNIQUE KEY uq_dwelling_bag_vbo (bag_vbo_id),
  ADD UNIQUE KEY uq_dwelling_bag_address (bag_address_id);
-- Enable OFFICE_TEST_BUILDING_DWELLING_BAG_SCHEMA_VERIFIED only after schema and unique-index verification.
