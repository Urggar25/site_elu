-- INSTALLATION NON DESTRUCTIVE. Mettre le site en maintenance (aucune écriture).
-- Ce script est indépendant de contact_search_performance.sql. Réexécutable.
-- Les déclencheurs ne modifient jamais la fiche source ; ils maintiennent la projection.
CREATE TABLE IF NOT EXISTS migration_contact_fast_v1 (
    ordinal BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    retired TINYINT(1) NOT NULL,
    institution TINYINT(1) NULL,
    deceased TINYINT(1) NULL,
    search_first_raw TEXT NOT NULL,
    search_first_norm TEXT GENERATED ALWAYS AS (TRIM(REGEXP_REPLACE(COALESCE(CONVERT(search_first_raw USING utf8mb4),''),'[^[:alnum:]]+',' '))) PERSISTENT,
    search_last_raw TEXT NOT NULL,
    search_last_norm TEXT GENERATED ALWAYS AS (TRIM(REGEXP_REPLACE(COALESCE(CONVERT(search_last_raw USING utf8mb4),''),'[^[:alnum:]]+',' '))) PERSISTENT,
    search_usage_raw TEXT NOT NULL,
    search_usage_norm TEXT GENERATED ALWAYS AS (TRIM(REGEXP_REPLACE(COALESCE(CONVERT(search_usage_raw USING utf8mb4),''),'[^[:alnum:]]+',' '))) PERSISTENT,
    search_birth_raw TEXT NOT NULL,
    search_birth_norm TEXT GENERATED ALWAYS AS (TRIM(REGEXP_REPLACE(COALESCE(CONVERT(search_birth_raw USING utf8mb4),''),'[^[:alnum:]]+',' '))) PERSISTENT,
    city_json LONGTEXT NULL,
    search_city_raw TEXT GENERATED ALWAYS AS (JSON_UNQUOTE(city_json)) PERSISTENT,
    search_city_norm TEXT GENERATED ALWAYS AS (TRIM(REGEXP_REPLACE(COALESCE(CONVERT(JSON_UNQUOTE(city_json) USING utf8mb4),''),'[^[:alnum:]]+',' '))) PERSISTENT,
    city_kind VARCHAR(12) GENERATED ALWAYS AS (JSON_TYPE(city_json)) PERSISTENT,
    KEY idx_fast_first (retired,institution,search_first_norm(191)),
    KEY idx_fast_last (retired,institution,search_last_norm(191)),
    KEY idx_fast_city (retired,institution,search_city_norm(191)),
    KEY idx_fast_status (retired,institution,deceased,ordinal)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS migration_contact_fast_ready_v1 (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY
) ENGINE=InnoDB;
DELETE FROM migration_contact_fast_ready_v1 WHERE id=1;

CREATE TRIGGER IF NOT EXISTS migration_contact_fast_insert_v1 AFTER INSERT ON migration_contacts_work_v1 FOR EACH ROW
    INSERT INTO migration_contact_fast_v1 (ordinal,retired,search_first_raw,search_last_raw,search_usage_raw,search_birth_raw,city_json) VALUES (NEW.ordinal,NEW.retired,COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.firstName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.prenom')),'null'),''),''),COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.lastName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.nom')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.usageName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.nomDusage')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.birthName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.nomDeNaissance')),'null'),''),''),COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.usageName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.nomDusage')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.lastName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.nom')),'null'),''),''),COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.birthName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.nomDeNaissance')),'null'),''),''),JSON_EXTRACT(NEW.payload,'$.city')) ON DUPLICATE KEY UPDATE retired=VALUES(retired), search_first_raw=VALUES(search_first_raw), search_last_raw=VALUES(search_last_raw), search_usage_raw=VALUES(search_usage_raw), search_birth_raw=VALUES(search_birth_raw), city_json=VALUES(city_json);

CREATE TRIGGER IF NOT EXISTS migration_contact_fast_update_v1 AFTER UPDATE ON migration_contacts_work_v1 FOR EACH ROW
    INSERT INTO migration_contact_fast_v1 (ordinal,retired,search_first_raw,search_last_raw,search_usage_raw,search_birth_raw,city_json) VALUES (NEW.ordinal,NEW.retired,COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.firstName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.prenom')),'null'),''),''),COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.lastName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.nom')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.usageName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.nomDusage')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.birthName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.nomDeNaissance')),'null'),''),''),COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.usageName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.nomDusage')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.lastName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.nom')),'null'),''),''),COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.birthName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(NEW.payload,'$.nomDeNaissance')),'null'),''),''),JSON_EXTRACT(NEW.payload,'$.city')) ON DUPLICATE KEY UPDATE retired=VALUES(retired), search_first_raw=VALUES(search_first_raw), search_last_raw=VALUES(search_last_raw), search_usage_raw=VALUES(search_usage_raw), search_birth_raw=VALUES(search_birth_raw), city_json=VALUES(city_json);

CREATE TRIGGER IF NOT EXISTS migration_contact_fast_delete_v1 AFTER DELETE ON migration_contacts_work_v1 FOR EACH ROW
    DELETE FROM migration_contact_fast_v1 WHERE ordinal=OLD.ordinal;

INSERT INTO migration_contact_fast_v1 (ordinal,retired,search_first_raw,search_last_raw,search_usage_raw,search_birth_raw,city_json)
    SELECT w.ordinal,w.retired,COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.firstName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.prenom')),'null'),''),''),COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.lastName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.nom')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.usageName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.nomDusage')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.birthName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.nomDeNaissance')),'null'),''),''),COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.usageName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.nomDusage')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.lastName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.nom')),'null'),''),''),COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.birthName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.nomDeNaissance')),'null'),''),''),JSON_EXTRACT(w.payload,'$.city') FROM migration_contacts_work_v1 w
    ON DUPLICATE KEY UPDATE retired=VALUES(retired), search_first_raw=VALUES(search_first_raw), search_last_raw=VALUES(search_last_raw), search_usage_raw=VALUES(search_usage_raw), search_birth_raw=VALUES(search_birth_raw), city_json=VALUES(city_json);

-- Status is maintained separately because the authoritative index is updated independently.
CREATE TRIGGER IF NOT EXISTS migration_contact_fast_status_insert_v1 AFTER INSERT ON migration_contact_search_v1 FOR EACH ROW
    UPDATE migration_contact_fast_v1 SET institution=NEW.institution,deceased=NEW.deceased WHERE ordinal=NEW.ordinal;

CREATE TRIGGER IF NOT EXISTS migration_contact_fast_status_update_v1 AFTER UPDATE ON migration_contact_search_v1 FOR EACH ROW
    UPDATE migration_contact_fast_v1 SET institution=NEW.institution,deceased=NEW.deceased WHERE ordinal=NEW.ordinal;

CREATE TRIGGER IF NOT EXISTS migration_contact_fast_status_delete_v1 AFTER DELETE ON migration_contact_search_v1 FOR EACH ROW
    UPDATE migration_contact_fast_v1 SET institution=NULL,deceased=NULL WHERE ordinal=OLD.ordinal;

UPDATE migration_contact_fast_v1 f LEFT JOIN migration_contact_search_v1 s ON s.ordinal=f.ordinal
    SET f.institution=s.institution,f.deceased=s.deceased;

-- Only derived orphan rows can be removed. The original contacts are untouched.
DELETE f FROM migration_contact_fast_v1 f LEFT JOIN migration_contacts_work_v1 w ON w.ordinal=f.ordinal WHERE w.ordinal IS NULL;
ANALYZE TABLE migration_contact_fast_v1;

-- Refuse activation if any row or projected value differs from its source.
INSERT INTO migration_contact_fast_ready_v1 (id)
SELECT 1 WHERE NOT EXISTS (
    SELECT 1 FROM migration_contacts_work_v1 w LEFT JOIN migration_contact_fast_v1 f ON f.ordinal=w.ordinal LEFT JOIN migration_contact_search_v1 s ON s.ordinal=w.ordinal
    WHERE f.ordinal IS NULL OR NOT (f.institution <=> s.institution AND f.deceased <=> s.deceased AND BINARY f.retired <=> BINARY w.retired AND BINARY f.search_first_raw <=> BINARY COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.firstName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.prenom')),'null'),''),'') AND BINARY f.search_last_raw <=> BINARY COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.lastName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.nom')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.usageName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.nomDusage')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.birthName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.nomDeNaissance')),'null'),''),'') AND BINARY f.search_usage_raw <=> BINARY COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.usageName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.nomDusage')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.lastName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.nom')),'null'),''),'') AND BINARY f.search_birth_raw <=> BINARY COALESCE(NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.birthName')),'null'),''),NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(w.payload,'$.nomDeNaissance')),'null'),''),'') AND BINARY f.city_json <=> BINARY JSON_EXTRACT(w.payload,'$.city'))
) AND NOT EXISTS (
    SELECT 1 FROM migration_contact_fast_v1 f LEFT JOIN migration_contacts_work_v1 w ON w.ordinal=f.ordinal WHERE w.ordinal IS NULL
);
SELECT COUNT(*) AS projection_active FROM migration_contact_fast_ready_v1 WHERE id=1;
