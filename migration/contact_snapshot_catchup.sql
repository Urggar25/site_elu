-- Isolated rehearsal only. No production activation; no modifications to the original mirror.
CREATE TABLE migration_contact_catchup_v1 (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY CHECK (id=1),
    source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_contact_count BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
) ENGINE=InnoDB;
