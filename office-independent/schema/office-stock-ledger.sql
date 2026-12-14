CREATE TABLE IF NOT EXISTS office_stock_locations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  name VARCHAR(190) NOT NULL,
  active TINYINT UNSIGNED NOT NULL DEFAULT 1,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_stock_location_code (code),
  CHECK (active IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_stock_positions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  location_id BIGINT UNSIGNED NOT NULL,
  catalogue_article_id BIGINT UNSIGNED NOT NULL,
  article_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  article_code VARCHAR(191) NOT NULL,
  specification VARCHAR(500) NOT NULL,
  unit VARCHAR(32) NOT NULL,
  physical_milli BIGINT UNSIGNED NULL,
  reserved_milli BIGINT UNSIGNED NOT NULL DEFAULT 0,
  revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_stock_position_identity (location_id,article_key),
  UNIQUE KEY uq_stock_position_catalogue (location_id,catalogue_article_id),
  CONSTRAINT fk_stock_position_location FOREIGN KEY (location_id) REFERENCES office_stock_locations(id),
  CHECK ((physical_milli IS NULL AND reserved_milli=0) OR (physical_milli IS NOT NULL AND reserved_milli<=physical_milli))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_stock_reservations (
  position_id BIGINT UNSIGNED NOT NULL,
  baseline_line_id BIGINT UNSIGNED NOT NULL,
  project_id BIGINT UNSIGNED NOT NULL,
  held_milli BIGINT UNSIGNED NOT NULL,
  issued_milli BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (position_id,baseline_line_id),
  KEY ix_stock_reservation_line (baseline_line_id,position_id),
  KEY ix_stock_reservation_project (project_id,baseline_line_id),
  CONSTRAINT fk_stock_reservation_position FOREIGN KEY (position_id) REFERENCES office_stock_positions(id),
  CONSTRAINT fk_stock_reservation_budget FOREIGN KEY (baseline_line_id) REFERENCES office_calc_work_budget_lines(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_stock_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  position_id BIGINT UNSIGNED NOT NULL,
  baseline_line_id BIGINT UNSIGNED NULL,
  project_id BIGINT UNSIGNED NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  event_type ENUM('count','reserve','release','receive','issue','return','release_receipt','issue_receipt','return_receipt') NOT NULL,
  request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reason VARCHAR(500) NOT NULL,
  result_json LONGTEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_stock_event_request (request_key),
  KEY ix_stock_event_position (position_id,id),
  CONSTRAINT fk_stock_event_position FOREIGN KEY (position_id) REFERENCES office_stock_positions(id),
  CONSTRAINT fk_stock_event_budget FOREIGN KEY (baseline_line_id) REFERENCES office_calc_work_budget_lines(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_stock_procurement_actions (
  request_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  project_id BIGINT UNSIGNED NOT NULL,
  baseline_line_id BIGINT UNSIGNED NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  order_id BIGINT UNSIGNED NULL,
  result_json LONGTEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (request_key),
  UNIQUE KEY uq_stock_procurement_order (order_id),
  KEY ix_stock_procurement_line (baseline_line_id),
  CONSTRAINT fk_stock_procurement_budget FOREIGN KEY (baseline_line_id) REFERENCES office_calc_work_budget_lines(id),
  CONSTRAINT fk_stock_procurement_order FOREIGN KEY (order_id) REFERENCES office_work_budget_purchase_orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_stock_receipt_allocations (
  receipt_id BIGINT UNSIGNED NOT NULL,
  position_id BIGINT UNSIGNED NOT NULL,
  baseline_line_id BIGINT UNSIGNED NOT NULL,
  project_id BIGINT UNSIGNED NOT NULL,
  received_milli BIGINT UNSIGNED NOT NULL,
  held_milli BIGINT UNSIGNED NOT NULL,
  issued_milli BIGINT UNSIGNED NOT NULL DEFAULT 0,
  released_milli BIGINT UNSIGNED NOT NULL DEFAULT 0,
  returned_milli BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (receipt_id),
  KEY ix_stock_receipt_position (position_id,receipt_id),
  KEY ix_stock_receipt_line (baseline_line_id,receipt_id),
  CONSTRAINT fk_stock_receipt_source FOREIGN KEY (receipt_id) REFERENCES office_work_budget_receipts(id),
  CONSTRAINT fk_stock_receipt_position FOREIGN KEY (position_id) REFERENCES office_stock_positions(id),
  CONSTRAINT fk_stock_receipt_budget FOREIGN KEY (baseline_line_id) REFERENCES office_calc_work_budget_lines(id),
  CHECK (received_milli>0 AND held_milli+issued_milli+released_milli=received_milli AND returned_milli<=issued_milli)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_stock_policies (
  position_id BIGINT UNSIGNED NOT NULL,
  mode ENUM('project','min_max') NOT NULL,
  min_milli BIGINT UNSIGNED NOT NULL,
  max_milli BIGINT UNSIGNED NOT NULL,
  revision BIGINT UNSIGNED NOT NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (position_id),
  CONSTRAINT fk_stock_policy_position FOREIGN KEY (position_id) REFERENCES office_stock_positions(id),
  CHECK (revision>0 AND min_milli<=max_milli AND ((mode='project' AND min_milli=0 AND max_milli=0) OR (mode='min_max' AND max_milli>0)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_stock_settings_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_id BIGINT UNSIGNED NOT NULL,
  subject_type ENUM('policy','permissions') NOT NULL,
  subject_id BIGINT UNSIGNED NOT NULL,
  before_json LONGTEXT NOT NULL,
  after_json LONGTEXT NOT NULL,
  reason VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_stock_settings_subject (subject_type,subject_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_stock_purchase_approvals (
  order_id BIGINT UNSIGNED NOT NULL,
  order_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  approved_by BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(500) NOT NULL,
  approved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  issued_by BIGINT UNSIGNED NULL,
  issue_evidence VARCHAR(500) NULL,
  issued_at DATETIME NULL,
  PRIMARY KEY (order_id),
  CONSTRAINT fk_stock_approval_order FOREIGN KEY (order_id) REFERENCES office_work_budget_purchase_orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_stock_material_plan_assignments (
  baseline_line_id BIGINT UNSIGNED NOT NULL,
  project_id BIGINT UNSIGNED NOT NULL,
  activity_id BIGINT UNSIGNED NOT NULL,
  activity_revision INT UNSIGNED NOT NULL,
  revision BIGINT UNSIGNED NOT NULL,
  updated_by BIGINT UNSIGNED NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (baseline_line_id),
  KEY ix_stock_material_plan_activity (project_id,activity_id),
  CONSTRAINT fk_stock_material_plan_budget FOREIGN KEY (baseline_line_id) REFERENCES office_calc_work_budget_lines(id),
  CONSTRAINT fk_stock_material_plan_activity FOREIGN KEY (project_id,activity_id) REFERENCES office_project_plan_activities(project_id,id),
  CHECK (activity_revision>0 AND revision>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_stock_material_plan_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  baseline_line_id BIGINT UNSIGNED NOT NULL,
  project_id BIGINT UNSIGNED NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  revision BIGINT UNSIGNED NOT NULL,
  before_json LONGTEXT NOT NULL,
  after_json LONGTEXT NOT NULL,
  reason VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_stock_material_plan_revision (baseline_line_id,revision),
  CONSTRAINT fk_stock_material_plan_event_budget FOREIGN KEY (baseline_line_id) REFERENCES office_calc_work_budget_lines(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_stock_delivery_confirmations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_line_id BIGINT UNSIGNED NOT NULL,
  order_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  revision BIGINT UNSIGNED NOT NULL,
  open_milli BIGINT UNSIGNED NOT NULL,
  expected_on DATE NULL,
  evidence VARCHAR(500) NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_stock_delivery_revision (order_line_id,revision),
  CONSTRAINT fk_stock_delivery_order_line FOREIGN KEY (order_line_id) REFERENCES office_work_budget_purchase_order_lines(id),
  CHECK (revision>0 AND open_milli>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
