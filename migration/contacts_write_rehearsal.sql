-- COPIE DE TEST UNIQUEMENT. Ne rend pas le stockage SQL actif.
-- DDL volontairement séparé des transactions applicatives : MariaDB fait un commit implicite pour le DDL.
CREATE TABLE migration_contacts_work_v1 LIKE migration_contacts_v1;
ALTER TABLE migration_contacts_work_v1
    MODIFY ordinal BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ADD COLUMN revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
    ADD COLUMN retired TINYINT(1) NOT NULL DEFAULT 0;
CREATE TABLE migration_contacts_journal_v1 (
    ordinal BIGINT UNSIGNED NOT NULL,
    before_revision BIGINT UNSIGNED NOT NULL,
    before_payload LONGTEXT NOT NULL CHECK (JSON_VALID(before_payload)),
    after_payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (ordinal, before_revision)
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO migration_contacts_work_v1 (ordinal, contact_id, first_name, last_name, city, payload)
SELECT ordinal, contact_id, first_name, last_name, city, payload FROM migration_contacts_v1;
