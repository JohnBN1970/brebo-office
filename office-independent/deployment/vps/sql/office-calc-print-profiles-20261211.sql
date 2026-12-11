CREATE TABLE IF NOT EXISTS office_calc_print_profile_revisions (
  profile_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  revision INT UNSIGNED NOT NULL,
  label VARCHAR(100) NOT NULL,
  show_details TINYINT UNSIGNED NOT NULL,
  columns_mask INT UNSIGNED NOT NULL,
  show_notes TINYINT UNSIGNED NOT NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (profile_key,revision),
  CONSTRAINT fk_calc_print_profile_actor FOREIGN KEY (created_by)
    REFERENCES office_operator_accounts(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
