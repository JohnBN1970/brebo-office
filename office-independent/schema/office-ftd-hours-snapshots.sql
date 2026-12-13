CREATE TABLE IF NOT EXISTS office_ftd_hours_streams (
  source_instance VARBINARY(128) NOT NULL,
  iso_year SMALLINT UNSIGNED NOT NULL,
  iso_week TINYINT UNSIGNED NOT NULL,
  scope_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  mapping_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  latest_revision INT UNSIGNED NOT NULL DEFAULT 0,
  source_watermark VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  last_received_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
  review_required TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY(source_instance,iso_year,iso_week)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_ftd_hours_snapshots (
  source_instance VARBINARY(128) NOT NULL,
  iso_year SMALLINT UNSIGNED NOT NULL,
  iso_week TINYINT UNSIGNED NOT NULL,
  revision_no INT UNSIGNED NOT NULL,
  content_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  raw_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_at VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  received_at BIGINT UNSIGNED NOT NULL,
  review_required TINYINT UNSIGNED NOT NULL,
  raw_envelope LONGBLOB NOT NULL,
  PRIMARY KEY(source_instance,iso_year,iso_week,revision_no),
  CONSTRAINT fk_ftd_hours_stream FOREIGN KEY(source_instance,iso_year,iso_week)
    REFERENCES office_ftd_hours_streams(source_instance,iso_year,iso_week)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
