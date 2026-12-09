-- PHASE PREPARATOIRE UNIQUEMENT : ne modifie pas admin_state.
-- Tester sur une copie restaurée. Suspendre les écritures pendant la copie.
-- MariaDB 12.3.4 : extraction payload JSON confirmée sur le serveur utilisateur.
CREATE TABLE IF NOT EXISTS migration_contacts_v1 (
    ordinal BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    contact_id VARBINARY(768) NULL,
    first_name VARCHAR(255) NULL,
    last_name VARCHAR(255) NULL,
    city VARCHAR(255) NULL,
    payload LONGTEXT NOT NULL,
    KEY idx_contact_id (contact_id),
    KEY idx_name (last_name(100), first_name(100)),
    KEY idx_city (city(150)),
    CHECK (JSON_VALID(payload))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Exécuter uniquement sur une table miroir vide. En cas d'échec, ne pas
-- modifier la source. Une extraction globale peut dépasser max_statement_time.
INSERT INTO migration_contacts_v1
    (ordinal, contact_id, first_name, last_name, city, payload)
SELECT j.ordinal,
    CASE WHEN JSON_TYPE(JSON_EXTRACT(j.payload,'$.id')) IN ('STRING', 'INTEGER')
              AND OCTET_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.id'))) <= 768
        THEN JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.id')) ELSE NULL END,
    LEFT(JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.firstName')),255),
    LEFT(JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.lastName')),255),
    LEFT(JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.city')),255),
    j.payload
FROM admin_state AS a
CROSS JOIN JSON_TABLE(a.state_json,'$.localContacts[*]' COLUMNS (
    ordinal FOR ORDINALITY,
    payload JSON PATH '$' ERROR ON EMPTY ERROR ON ERROR
)) AS j
WHERE a.id=1;

-- Comparaison des comptages, puis comparaison exacte par ordinal.
SELECT JSON_LENGTH(state_json,'$.localContacts') AS source_count,
       (SELECT COUNT(*) FROM migration_contacts_v1) AS copied_count
FROM admin_state WHERE id=1;

SELECT COUNT(*) AS mismatches
FROM admin_state AS a
CROSS JOIN JSON_TABLE(a.state_json,'$.localContacts[*]' COLUMNS (
    ordinal FOR ORDINALITY,
    payload JSON PATH '$' ERROR ON EMPTY ERROR ON ERROR
)) AS j
LEFT JOIN migration_contacts_v1 AS c ON c.ordinal=j.ordinal
WHERE a.id=1 AND (c.ordinal IS NULL OR BINARY c.payload <> BINARY j.payload);

-- Inventaire des anomalies d'identifiant, sans supprimer ni fusionner.
SELECT COUNT(*) AS missing_ids FROM migration_contacts_v1
WHERE contact_id IS NULL OR contact_id='';
SELECT COUNT(*) AS duplicate_id_groups FROM (
    SELECT contact_id FROM migration_contacts_v1
    WHERE contact_id IS NOT NULL AND contact_id<>''
    GROUP BY contact_id HAVING COUNT(*)>1
) AS duplicates;
-- STOP : aucune activation ni suppression du JSON d'origine.
