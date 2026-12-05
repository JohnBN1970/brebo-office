-- Additive quotation foundation for BREBO Office.
-- Apply only after backup/restore verification. Never populate commercial data here.
CREATE TABLE IF NOT EXISTS office_order_number_series (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    calculation_id BIGINT UNSIGNED NULL UNIQUE,
    direct_project_id BIGINT UNSIGNED NULL UNIQUE,
    CHECK ((calculation_id IS NULL) <> (direct_project_id IS NULL))
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS office_quotations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    relation_id BIGINT UNSIGNED NOT NULL,
    opportunity_id BIGINT UNSIGNED NULL,
    contact_id BIGINT UNSIGNED NULL,
    building_id BIGINT UNSIGNED NULL,
    calculation_id BIGINT UNSIGNED NULL,
    calculation_version INT UNSIGNED NULL,
    quotation_type VARCHAR(24) NOT NULL,
    title VARCHAR(255) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'draft',
    currency CHAR(3) NOT NULL DEFAULT 'EUR',
    version INT UNSIGNED NOT NULL DEFAULT 1,
    amount_ex_vat_cents BIGINT UNSIGNED NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    approved_by BIGINT UNSIGNED NULL,
    approved_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_quotation_relation (relation_id),
    INDEX idx_quotation_opportunity (opportunity_id),
    INDEX idx_quotation_status (status),
    CHECK (quotation_type IN ('project','mjop','regie','compact')),
    CHECK (status IN ('draft','review','approved','sent','accepted','rejected','withdrawn'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS office_quotation_sections (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    quotation_id BIGINT UNSIGNED NOT NULL,
    section_key VARCHAR(64) NOT NULL,
    sort_order INT UNSIGNED NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    body MEDIUMTEXT NOT NULL,
    provenance VARCHAR(64) NOT NULL DEFAULT 'manual',
    UNIQUE KEY uq_quotation_section (quotation_id,section_key),
    CONSTRAINT fk_quotation_section FOREIGN KEY (quotation_id)
      REFERENCES office_quotations(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS office_quotation_instalments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    quotation_id BIGINT UNSIGNED NOT NULL,
    sequence_number INT UNSIGNED NOT NULL,
    trigger_description VARCHAR(255) NOT NULL,
    percentage_basis_points INT UNSIGNED NOT NULL,
    amount_ex_vat_cents BIGINT UNSIGNED NOT NULL,
    UNIQUE KEY uq_quotation_instalment (quotation_id,sequence_number),
    CONSTRAINT fk_quotation_instalment FOREIGN KEY (quotation_id)
      REFERENCES office_quotations(id) ON DELETE CASCADE,
    CHECK (percentage_basis_points BETWEEN 1 AND 10000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS office_quotation_assets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    quotation_id BIGINT UNSIGNED NOT NULL,
    asset_kind VARCHAR(16) NOT NULL,
    source_id BIGINT UNSIGNED NOT NULL,
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    display_text TEXT NULL,
    included_in_pdf TINYINT(1) NOT NULL DEFAULT 1,
    CONSTRAINT fk_quotation_asset FOREIGN KEY (quotation_id)
      REFERENCES office_quotations(id) ON DELETE CASCADE,
    CHECK (asset_kind IN ('reference','attachment'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS office_quotation_versions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    quotation_id BIGINT UNSIGNED NOT NULL,
    version INT UNSIGNED NOT NULL,
    snapshot_json JSON NOT NULL,
    snapshot_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_quotation_version (quotation_id,version),
    CONSTRAINT fk_quotation_version FOREIGN KEY (quotation_id)
      REFERENCES office_quotations(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS office_quotation_budget_bindings (
    quotation_id BIGINT UNSIGNED NOT NULL,
    quotation_version INT UNSIGNED NOT NULL,
    opportunity_id BIGINT UNSIGNED NOT NULL,
    draft_id BIGINT UNSIGNED NOT NULL,
    calculation_version INT UNSIGNED NOT NULL,
    cost_json JSON NOT NULL,
    cost_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (quotation_id,quotation_version),
    UNIQUE KEY uq_quotation_budget_opportunity (opportunity_id,quotation_id,quotation_version),
    KEY idx_quotation_budget_draft (draft_id),
    CONSTRAINT fk_quotation_budget_quotation FOREIGN KEY (quotation_id)
      REFERENCES office_quotations(id) ON DELETE RESTRICT,
    CONSTRAINT fk_quotation_budget_version FOREIGN KEY (quotation_id,quotation_version)
      REFERENCES office_quotation_versions(quotation_id,version) ON DELETE RESTRICT,
    CONSTRAINT fk_quotation_budget_draft FOREIGN KEY (draft_id)
      REFERENCES office_calc_crm_drafts(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS office_order_quotation_numbers (
    quotation_id BIGINT UNSIGNED NOT NULL,
    quotation_version INT UNSIGNED NOT NULL,
    series_id BIGINT UNSIGNED NOT NULL,
    offer_revision INT UNSIGNED NOT NULL,
    calculation_version INT UNSIGNED NOT NULL,
    snapshot_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (quotation_id,quotation_version),
    UNIQUE KEY uq_offer_number (series_id,offer_revision),
    CONSTRAINT fk_offer_number_series FOREIGN KEY (series_id)
      REFERENCES office_order_number_series(id),
    CONSTRAINT fk_offer_number_version FOREIGN KEY (quotation_id,quotation_version)
      REFERENCES office_quotation_versions(quotation_id,version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS office_commercial_acceptances (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    opportunity_id BIGINT UNSIGNED NOT NULL,
    quotation_id BIGINT UNSIGNED NULL,
    acceptance_kind VARCHAR(24) NOT NULL,
    evidence_document_id BIGINT UNSIGNED NULL,
    evidence_reference VARCHAR(255) NULL,
    accepted_by_operator_id BIGINT UNSIGNED NOT NULL,
    accepted_at DATETIME NOT NULL,
    contract_amount_ex_vat_cents BIGINT UNSIGNED NULL,
    idempotency_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_commercial_acceptance_idempotency (idempotency_key),
    UNIQUE KEY uq_commercial_acceptance_opportunity (opportunity_id),
    KEY idx_commercial_acceptance_quotation (quotation_id),
    CHECK (acceptance_kind IN ('quotation','direct_order')),
    CHECK (evidence_document_id IS NOT NULL OR
      (evidence_reference IS NOT NULL AND CHAR_LENGTH(TRIM(evidence_reference)) > 0)),
    CHECK ((acceptance_kind='quotation' AND quotation_id IS NOT NULL) OR
      (acceptance_kind='direct_order' AND quotation_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
