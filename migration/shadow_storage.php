<?php
declare(strict_types=1);

/**
 * Shadow storage, phase 1. Never used as live source before validated cutover.
 * Each array element is stored separately, including unknown/custom properties.
 * Ordinals preserve legacy ordering and duplicates; identifiers are indexed, not rewritten.
 */
function shadow_schema(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS admin_shadow_collections (
        collection_name VARBINARY(255) PRIMARY KEY,
        json_kind VARCHAR(12) NOT NULL,
        item_count BIGINT UNSIGNED NOT NULL,
        scalar_json LONGTEXT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS admin_shadow_records (
        collection_name VARBINARY(255) NOT NULL,
        ordinal BIGINT UNSIGNED NOT NULL,
        entity_id VARBINARY(768) NULL,
        related_contact_id VARBINARY(768) NULL,
        payload LONGTEXT NOT NULL,
        PRIMARY KEY(collection_name, ordinal),
        KEY entity_lookup(collection_name, entity_id),
        KEY contact_lookup(collection_name, related_contact_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function shadow_path(string $key): string {
    return '$.' . json_encode($key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function shadow_source(PDO $db, string $path): ?string {
    $q = $db->prepare('SELECT JSON_EXTRACT(state_json, ?) FROM admin_state WHERE id=1');
    $q->execute([$path]);
    $value = $q->fetchColumn();
    $q->closeCursor();
    return is_string($value) ? $value : null;
}

function shadow_keys(PDO $db): array {
    $raw = $db->query('SELECT JSON_KEYS(state_json) FROM admin_state WHERE id=1')->fetchColumn();
    $keys = json_decode((string)$raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($keys)) throw new RuntimeException('Invalid source object');
    foreach ($keys as $key) if (!is_string($key) || strlen($key)>255) throw new RuntimeException('Unsupported collection name');
    return $keys;
}

function shadow_info(PDO $db, string $path): array {
    $q=$db->prepare('SELECT JSON_TYPE(JSON_EXTRACT(state_json, ?)), JSON_LENGTH(JSON_EXTRACT(state_json, ?)) FROM admin_state WHERE id=1');
    $q->execute([$path,$path]);
    $row=$q->fetch(PDO::FETCH_NUM);
    $q->closeCursor();
    if (!$row || $row[0]===null) throw new RuntimeException('Missing source path');
    return [(string)$row[0],(int)$row[1]];
}

function shadow_index_value($value): ?string {
    if (!is_string($value) || strlen($value)>768) return null;
    return $value;
}

/** All callers must stop application writes before running; the row lock protects this transaction. */
function shadow_copy(PDO $db): array {
    shadow_schema($db);
    $db->beginTransaction();
    try {
        if (!$db->query('SELECT id FROM admin_state WHERE id=1 FOR UPDATE')->fetchColumn()) throw new RuntimeException('Missing source');
        // Only shadow tables are cleared; the original is never changed.
        $db->exec('DELETE FROM admin_shadow_records');
        $db->exec('DELETE FROM admin_shadow_collections');
        $meta=$db->prepare('INSERT INTO admin_shadow_collections VALUES (?,?,?,?)');
        $insert=$db->prepare('INSERT INTO admin_shadow_records VALUES (?,?,?,?,?)');
        foreach (shadow_keys($db) as $key) {
            $path=shadow_path($key);
            [$kind,$count]=shadow_info($db,$path);
            if ($kind!=='ARRAY') {
                $meta->execute([$key,$kind,0,shadow_source($db,$path)]);
                continue;
            }
            $meta->execute([$key,$kind,$count,null]);
            for ($i=0;$i<$count;$i++) {
                $raw=shadow_source($db,$path.'['.$i.']');
                if ($raw===null) throw new RuntimeException('Missing array item');
                $value=json_decode($raw,true,512,JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                $id=is_array($value)?shadow_index_value($value['id']??null):null;
                $contact=is_array($value)?shadow_index_value($value['deceasedId']??$value['contactId']??null):null;
                $insert->execute([$key,$i,$id,$contact,$raw]);
            }
        }
        $report=shadow_verify_locked($db);
        $db->commit();
        return $report;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function shadow_verify_locked(PDO $db): array {
    $keys=shadow_keys($db);
    $total=(int)$db->query('SELECT COUNT(*) FROM admin_shadow_collections')->fetchColumn();
    if ($total!==count($keys)) throw new RuntimeException('Collection count mismatch');
    $meta=$db->prepare('SELECT json_kind,item_count,scalar_json FROM admin_shadow_collections WHERE collection_name=?');
    $countQuery=$db->prepare('SELECT COUNT(*) FROM admin_shadow_records WHERE collection_name=?');
    $item=$db->prepare('SELECT payload FROM admin_shadow_records WHERE collection_name=? AND ordinal=?');
    $report=[];
    foreach ($keys as $key) {
        $path=shadow_path($key);
        [$kind,$count]=shadow_info($db,$path);
        $meta->execute([$key]); $m=$meta->fetch(PDO::FETCH_ASSOC); $meta->closeCursor();
        if (!$m || $m['json_kind']!==$kind) throw new RuntimeException('Collection type mismatch');
        $countQuery->execute([$key]); $actual=(int)$countQuery->fetchColumn(); $countQuery->closeCursor();
        if ($kind!=='ARRAY') {
            if ($actual!==0 || (int)$m['item_count']!==0 || $m['scalar_json']!==shadow_source($db,$path)) throw new RuntimeException('Scalar mismatch');
            $report[$key]=0; continue;
        }
        if ($actual!==$count || (int)$m['item_count']!==$count) throw new RuntimeException('Array count mismatch');
        for ($i=0;$i<$count;$i++) {
            $item->execute([$key,$i]); $stored=$item->fetchColumn(); $item->closeCursor();
            if (!is_string($stored) || $stored!==shadow_source($db,$path.'['.$i.']')) throw new RuntimeException('Payload mismatch at ordinal '.$i);
        }
        $report[$key]=$count;
    }
    return $report;
}
