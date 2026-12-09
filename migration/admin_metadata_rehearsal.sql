-- Copy-only schema bootstrap; apply in a dedicated rehearsal database.
-- The loader below verifies the target name and will not replace a populated row.
CREATE TABLE migration_admin_metadata_v1 (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  state_json LONGTEXT NOT NULL,
  updated_at DATETIME(6) NOT NULL,
  source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_contact_count BIGINT UNSIGNED NOT NULL,
  CHECK (id = 1),
  CHECK (JSON_VALID(state_json)),
  CHECK (JSON_TYPE(state_json) = 'OBJECT'),
  CHECK (JSON_CONTAINS_PATH(state_json, 'one', '$.localContacts') = 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
