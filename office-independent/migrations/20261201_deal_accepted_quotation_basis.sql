-- Review only: verify quotation schema and canonical identities before activation.
CREATE TABLE IF NOT EXISTS office_deal_accepted_quotation_basis (
  transfer_id BIGINT UNSIGNED NOT NULL,
  quotation_id BIGINT UNSIGNED NOT NULL,
  quotation_version INT UNSIGNED NOT NULL,
  calculation_id BIGINT UNSIGNED NOT NULL,
  calculation_version INT UNSIGNED NOT NULL,
  accepted_sale_cents BIGINT UNSIGNED NOT NULL,
  currency CHAR(3) NOT NULL,
  recorded_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (transfer_id),
  UNIQUE KEY uq_deal_accepted_quotation_version (quotation_id,quotation_version),
  CONSTRAINT fk_deal_accepted_basis_transfer FOREIGN KEY (transfer_id)
    REFERENCES office_calc_crm_acceptance_transfers(id)
) ENGINE=InnoDB;
