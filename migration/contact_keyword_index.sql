-- Install only on the isolated rehearsal database, after contacts_write_rehearsal.sql.
-- This index is loaded and verified atomically by the guarded CLI.
CREATE TABLE migration_contact_search_v1 (
    ordinal BIGINT UNSIGNED NOT NULL,
    institution TINYINT(1) NOT NULL,
    deceased TINYINT(1) NOT NULL,
    PRIMARY KEY (ordinal),
    KEY person_deceased (institution, deceased, ordinal),
    FOREIGN KEY (ordinal) REFERENCES migration_contacts_work_v1(ordinal)
) ENGINE=InnoDB;

CREATE TABLE migration_contact_keyword_v1 (
    ordinal BIGINT UNSIGNED NOT NULL,
    keyword_id VARBINARY(768) NOT NULL,
    PRIMARY KEY (ordinal, keyword_id),
    KEY keyword_ordinal (keyword_id, ordinal),
    FOREIGN KEY (ordinal) REFERENCES migration_contact_search_v1(ordinal)
) ENGINE=InnoDB;

CREATE TABLE migration_contact_alias_v1 (
    ordinal BIGINT UNSIGNED NOT NULL,
    alias_id VARBINARY(768) NOT NULL,
    PRIMARY KEY (ordinal, alias_id),
    KEY alias_ordinal (alias_id, ordinal),
    FOREIGN KEY (ordinal) REFERENCES migration_contacts_work_v1(ordinal)
) ENGINE=InnoDB;

CREATE TABLE migration_contact_lifecycle_v1 (
    receipt VARBINARY(64) NOT NULL PRIMARY KEY,
    operation VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    ordinal BIGINT UNSIGNED NOT NULL,
    revision BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    FOREIGN KEY (ordinal) REFERENCES migration_contacts_work_v1(ordinal)
) ENGINE=InnoDB;

CREATE TABLE migration_contact_index_ready_v1 (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    indexed_rows BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Transactional singleton locks out another simultaneous index loader.
CREATE TABLE migration_contact_index_lock_v1 (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY
) ENGINE=InnoDB;
INSERT INTO migration_contact_index_lock_v1 (id) VALUES (1);
