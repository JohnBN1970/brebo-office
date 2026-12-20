CREATE TABLE office_building_model_revisions (
    building_id BIGINT UNSIGNED NOT NULL,
    revision BIGINT UNSIGNED NOT NULL,
    operator_id BIGINT UNSIGNED NOT NULL,
    model_json MEDIUMTEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (building_id,revision),
    CONSTRAINT fk_model_building FOREIGN KEY (building_id) REFERENCES office_buildings(id),
    CONSTRAINT fk_model_operator FOREIGN KEY (operator_id) REFERENCES office_operator_accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
