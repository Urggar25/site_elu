<?php
declare(strict_types=1);

/** Preparation on an isolated copy only. Neither this code nor the marker enables SQL storage. */
function contact_snapshot_guard(PDO $db): void
{
    $name=$db->query('SELECT DATABASE()')->fetchColumn();
    if (!is_string($name) || !preg_match('/^[a-zA-Z0-9_]+_migration$/D',$name)) {
        throw new LogicException('Rattrapage réservé à une base de répétition.');
    }
}

/** Requires a transaction. The historical JSON is never returned to PHP. */
function contact_snapshot_source(PDO $db): array
{
    if (!$db->inTransaction()) throw new LogicException('Transaction requise.');
    $row=$db->query("SELECT JSON_TYPE(JSON_EXTRACT(state_json,'$.localContacts')) AS kind,
        JSON_LENGTH(state_json,'$.localContacts') AS n, SHA2(state_json,256) AS sha
        FROM admin_state WHERE id=1 FOR UPDATE")->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['kind']!=='ARRAY' || !is_string($row['sha']) || !preg_match('/^[0-9a-f]{64}$/D',$row['sha'])) {
        throw new RuntimeException('Source absente ou invalide.');
    }
    return ['count'=>(int)$row['n'],'sha'=>$row['sha']];
}

/** Check that the source has not changed since the reconciliation. Keep lock until commit. */
function contact_snapshot_require_reconciled(PDO $db): array
{
    contact_snapshot_guard($db);
    $source=contact_snapshot_source($db);
    $marker=$db->query('SELECT source_sha256,source_contact_count FROM migration_contact_catchup_v1 WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    if (!$marker || !hash_equals($source['sha'],$marker['source_sha256'])
        || $source['count']!==(int)$marker['source_contact_count']) {
        throw new RuntimeException('La source a changé depuis le rattrapage.');
    }
    return $source;
}

/** One-time preparation of the untouched working copy from the current historical state.
 * Ordinals are positions of the current array, not durable identifiers. No deduplication.
 * The raw mirror, the historical JSON and all reference-bearing metadata remain unchanged.
 */
function contact_snapshot_catchup(PDO $db): array
{
    contact_snapshot_guard($db);
    if ($db->inTransaction()) throw new LogicException('Transaction déjà ouverte.');
    $db->exec('CREATE TEMPORARY TABLE contact_snapshot_delta LIKE migration_contacts_v1');
    try {
        $db->beginTransaction();
        if (!$db->query('SELECT id FROM migration_contact_index_lock_v1 WHERE id=1 FOR UPDATE')->fetchColumn()) {
            throw new RuntimeException('Verrou index absent.');
        }
        $source=contact_snapshot_source($db);
        foreach (['migration_contact_catchup_v1','migration_contact_index_ready_v1',
            'migration_contact_search_v1','migration_contact_keyword_v1','migration_contact_alias_v1',
            'migration_contact_lifecycle_v1','migration_contacts_journal_v1','migration_admin_metadata_v1'] as $table) {
            if ($db->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn()) {
                throw new RuntimeException('Rattrapage interdit sur une copie déjà utilisée ou indexée.');
            }
        }
        $mirrorCount=(int)$db->query('SELECT COUNT(*) FROM migration_contacts_v1')->fetchColumn();
        $workCount=(int)$db->query('SELECT COUNT(*) FROM migration_contacts_work_v1')->fetchColumn();
        $drift=(int)$db->query("SELECT COUNT(*) FROM migration_contacts_work_v1 w
            LEFT JOIN migration_contacts_v1 m ON w.ordinal=m.ordinal
            WHERE m.ordinal IS NULL OR w.revision<>1 OR w.retired<>0 OR BINARY w.payload<>BINARY m.payload
              OR NOT (w.contact_id <=> m.contact_id) OR NOT (BINARY w.first_name <=> BINARY m.first_name)
              OR NOT (BINARY w.last_name <=> BINARY m.last_name) OR NOT (BINARY w.city <=> BINARY m.city)")->fetchColumn();
        if ($mirrorCount!==$workCount || $drift!==0) throw new RuntimeException('Copie de travail déjà modifiée.');
        // Materialize only changed or newly occupied positions, inside MariaDB, not in PHP.
        $db->exec("INSERT INTO contact_snapshot_delta (ordinal,contact_id,first_name,last_name,city,payload)
            SELECT j.ordinal,
              CASE WHEN JSON_TYPE(JSON_EXTRACT(j.payload,'$.id')) IN ('STRING','INTEGER')
                    AND OCTET_LENGTH(JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.id')))<=768
                THEN JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.id')) ELSE NULL END,
              LEFT(JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.firstName')),255),
              LEFT(JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.lastName')),255),
              LEFT(JSON_UNQUOTE(JSON_EXTRACT(j.payload,'$.city')),255),j.payload
            FROM admin_state a CROSS JOIN JSON_TABLE(a.state_json,'$.localContacts[*]' COLUMNS (
              ordinal FOR ORDINALITY, payload JSON PATH '$' ERROR ON EMPTY ERROR ON ERROR
            )) j LEFT JOIN migration_contacts_work_v1 w ON w.ordinal=j.ordinal
            WHERE a.id=1 AND (w.ordinal IS NULL OR BINARY w.payload<>BINARY j.payload)");
        $changed=(int)$db->query('SELECT COUNT(*) FROM contact_snapshot_delta')->fetchColumn();
        $db->exec("INSERT INTO migration_contacts_work_v1 (ordinal,contact_id,first_name,last_name,city,payload)
            SELECT ordinal,contact_id,first_name,last_name,city,payload FROM contact_snapshot_delta
            ON DUPLICATE KEY UPDATE contact_id=VALUES(contact_id),first_name=VALUES(first_name),
              last_name=VALUES(last_name),city=VALUES(city),payload=VALUES(payload)");
        $delete=$db->prepare('DELETE FROM migration_contacts_work_v1 WHERE ordinal>?');
        $delete->execute([$source['count']]);
        $removed=$delete->rowCount();
        $proof=$db->query("SELECT COUNT(*) AS expected,
            (SELECT COUNT(*) FROM migration_contacts_work_v1) AS copied,
            COALESCE(SUM(w.ordinal IS NULL OR BINARY w.payload<>BINARY j.payload),0) AS mismatches
            FROM admin_state a CROSS JOIN JSON_TABLE(a.state_json,'$.localContacts[*]' COLUMNS (
                ordinal FOR ORDINALITY, payload JSON PATH '$' ERROR ON EMPTY ERROR ON ERROR
            )) j LEFT JOIN migration_contacts_work_v1 w ON w.ordinal=j.ordinal WHERE a.id=1")->fetch(PDO::FETCH_ASSOC);
        if (!$proof || (int)$proof['expected']!==$source['count'] || (int)$proof['copied']!==$source['count']
            || (int)$proof['mismatches']!==0 || contact_snapshot_source($db)!==$source) {
            throw new RuntimeException('Rattrapage non vérifié.');
        }
        $mark=$db->prepare('INSERT INTO migration_contact_catchup_v1 (id,source_sha256,source_contact_count) VALUES (1,?,?)');
        $mark->execute([$source['sha'],$source['count']]);
        $db->commit();
        return ['verified'=>true,'contacts'=>$source['count'],'changedPositions'=>$changed,'removedPositions'=>$removed];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    } finally {
        $db->exec('DROP TEMPORARY TABLE IF EXISTS contact_snapshot_delta');
    }
}
