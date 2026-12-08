-- Engineering ownership: building is the durable source of technical history.
-- Deal and project are contextual consumers, never the canonical owner.
-- Proposed migration only; do not apply without central installer review.
ALTER TABLE office_engineering_memos
  ADD COLUMN engineering_building_scope VARCHAR(32) NOT NULL DEFAULT 'building',
  ADD KEY ix_engineering_building_history (building_id, updated_at, id);

ALTER TABLE office_engineering_questions
  ADD COLUMN zone_ref VARCHAR(190) DEFAULT NULL,
  ADD KEY ix_engineering_building_part (building_part_ref);

-- Existing rows must be reconciled before enforcing NOT NULL on building_id.
-- Do not infer building from project when multiple buildings are linked.
