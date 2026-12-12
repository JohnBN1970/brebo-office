-- Office-test: company-wide immutable revisioned Calc choice list.
CREATE TABLE IF NOT EXISTS office_calc_unit_revisions (
 unit_code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 revision INT UNSIGNED NOT NULL,
 label VARCHAR(100) NOT NULL,
 active TINYINT UNSIGNED NOT NULL,
 created_by BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(255) NOT NULL,
 created_at DATETIME NOT NULL,
 PRIMARY KEY (unit_code,revision),
 CONSTRAINT fk_calc_unit_revision_actor FOREIGN KEY (created_by) REFERENCES office_operator_accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
