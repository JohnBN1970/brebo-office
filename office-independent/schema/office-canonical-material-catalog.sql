-- Office-test canonical catalogue relocation candidate; no automatic activation.
-- Mirrors web/modules/custom/brebo_article/brebo_article.install.
-- Install only after source reconciliation and backup; never replace existing data.
CREATE TABLE IF NOT EXISTS brebo_supplier (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 code VARCHAR(64) NOT NULL,
 name VARCHAR(255) NOT NULL,
 branch VARCHAR(255) NULL,
 active TINYINT NOT NULL DEFAULT 1,
 created INT UNSIGNED NOT NULL DEFAULT 0,
 changed INT UNSIGNED NOT NULL DEFAULT 0,
 UNIQUE KEY code (code),
 KEY name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS brebo_catalog_import (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 supplier_id INT UNSIGNED NOT NULL,
 standard VARCHAR(32) NOT NULL,
 source_name VARCHAR(255) NOT NULL,
 source_hash VARCHAR(64) NOT NULL,
 price_date VARCHAR(10) NULL,
 status VARCHAR(32) NOT NULL DEFAULT 'concept',
 record_count INT UNSIGNED NOT NULL DEFAULT 0,
 created INT UNSIGNED NOT NULL DEFAULT 0,
 UNIQUE KEY source_hash (source_hash),
 KEY supplier_date (supplier_id,price_date),
 CONSTRAINT fk_catalog_supplier FOREIGN KEY (supplier_id) REFERENCES brebo_supplier(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS brebo_article (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 code VARCHAR(64) NOT NULL,
 description VARCHAR(512) NOT NULL,
 search_text LONGTEXT NULL,
 base_unit VARCHAR(16) NOT NULL,
 cost_category VARCHAR(32) NOT NULL DEFAULT 'Materiaal',
 nlsfb_code VARCHAR(32) NULL,
 active TINYINT NOT NULL DEFAULT 1,
 created INT UNSIGNED NOT NULL DEFAULT 0,
 changed INT UNSIGNED NOT NULL DEFAULT 0,
 UNIQUE KEY code (code),
 KEY description (description(191)),
 KEY nlsfb (nlsfb_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS brebo_supplier_article (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 article_id INT UNSIGNED NOT NULL,
 supplier_id INT UNSIGNED NOT NULL,
 supplier_article_no VARCHAR(128) NOT NULL,
 gtin VARCHAR(32) NULL,
 order_unit VARCHAR(16) NULL,
 use_unit VARCHAR(16) NULL,
 conversion_factor DECIMAL(18,6) NOT NULL DEFAULT 1,
 minimum_order DECIMAL(18,4) NOT NULL DEFAULT 1,
 product_group VARCHAR(255) NULL,
 product_url VARCHAR(1024) NULL,
 active TINYINT NOT NULL DEFAULT 1,
 UNIQUE KEY supplier_article (supplier_id,supplier_article_no),
 KEY article (article_id),
 KEY gtin (gtin),
 KEY product_group (product_group(191)),
 CONSTRAINT fk_supplier_article_article FOREIGN KEY (article_id) REFERENCES brebo_article(id),
 CONSTRAINT fk_supplier_article_supplier FOREIGN KEY (supplier_id) REFERENCES brebo_supplier(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS brebo_article_price (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 supplier_article_id INT UNSIGNED NOT NULL,
 catalog_import_id INT UNSIGNED NOT NULL,
 valid_from VARCHAR(10) NOT NULL,
 valid_until VARCHAR(10) NULL,
 quantity_from DECIMAL(18,4) NOT NULL DEFAULT 1,
 net_price DECIMAL(18,4) NOT NULL,
 gross_price DECIMAL(18,4) NULL,
 currency VARCHAR(3) NOT NULL DEFAULT 'EUR',
 vat_rate DECIMAL(5,2) NULL,
 UNIQUE KEY price_version (supplier_article_id,catalog_import_id,valid_from,quantity_from),
 KEY current_price (supplier_article_id,valid_from,valid_until),
 CONSTRAINT fk_article_price_supplier_article FOREIGN KEY (supplier_article_id) REFERENCES brebo_supplier_article(id),
 CONSTRAINT fk_article_price_import FOREIGN KEY (catalog_import_id) REFERENCES brebo_catalog_import(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
