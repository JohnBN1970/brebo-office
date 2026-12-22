CREATE TABLE IF NOT EXISTS brebo_office_prod.office_operator_recovery_addresses (
    operator_id BIGINT UNSIGNED NOT NULL,
    email VARCHAR(254) NOT NULL,
    verified_at DATETIME DEFAULT NULL,
    PRIMARY KEY (operator_id),
    UNIQUE KEY ux_recovery_email (email),
    CONSTRAINT fk_recovery_operator
        FOREIGN KEY (operator_id)
        REFERENCES brebo_office_prod.office_operator_accounts (id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
