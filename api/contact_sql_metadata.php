<?php
declare(strict_types=1);

/** Opt-in scaffold for staging only. No fallback to a different source if enabled. */
function sql_admin_compact_enabled(): bool
{
    return defined('SITE_SQL_ADMIN_COMPACT') && SITE_SQL_ADMIN_COMPACT === true
        && defined('DB_NAME') && preg_match('/^[a-zA-Z0-9_]+_migration$/D', DB_NAME) === 1;
}

function sql_admin_metadata_table(bool $staging): string
{
    return $staging && sql_admin_compact_enabled() ? 'migration_admin_metadata_v1' : 'admin_state';
}

/** Initialize metadata from the same exact state as the populated raw contact mirror. */
function sql_admin_load_compact(PDO $db, bool $reconciled = false): array
{
    $dbName=$db->query('SELECT DATABASE()')->fetchColumn();
    if ($db->inTransaction() || !is_string($dbName) || !preg_match('/^[a-zA-Z0-9_]+_migration$/D',$dbName)) {
        throw new LogicException('Initialisation réservée à une base de répétition.');
    }
    $db->beginTransaction();
    try {
        // Same lock order as the catch-up and index loader.
        if ($reconciled) {
            require_once __DIR__.'/contact_sql_snapshot.php';
            if (!$db->query('SELECT id FROM migration_contact_index_lock_v1 WHERE id=1 FOR UPDATE')->fetchColumn()) {
                throw new RuntimeException('Verrou index absent.');
            }
            $snapshot=contact_snapshot_require_reconciled($db);
            $indexed=$db->query('SELECT indexed_rows FROM migration_contact_index_ready_v1 WHERE id=1')->fetchColumn();
            if ($indexed===false || (int)$indexed!==$snapshot['count']) throw new RuntimeException('Index non vérifié.');
        }
        $sourceTable=$reconciled ? 'migration_contacts_work_v1' : 'migration_contacts_v1';
        $lock=$db->query('SELECT id FROM admin_state WHERE id=1 FOR UPDATE');
        if (!$lock->fetchColumn()) throw new RuntimeException('Source absente.');
        $lock->closeCursor();
        if ($db->query('SELECT id FROM migration_admin_metadata_v1 WHERE id=1 FOR UPDATE')->fetchColumn()) {
            throw new RuntimeException('Métadonnées déjà initialisées.');
        }
        // Verify bytes and order, not a row count alone. Null/empty IDs are deliberately preserved.
        $proof=$db->query("SELECT COUNT(*) AS expected,
            (SELECT COUNT(*) FROM {$sourceTable}) AS copied,
            COALESCE(SUM(m.ordinal IS NULL OR BINARY m.payload<>BINARY j.payload),0) AS mismatches
            FROM admin_state a CROSS JOIN JSON_TABLE(a.state_json,'$.localContacts[*]' COLUMNS (
                ordinal FOR ORDINALITY, payload JSON PATH '$' ERROR ON EMPTY ERROR ON ERROR
            )) j LEFT JOIN {$sourceTable} m ON m.ordinal=j.ordinal WHERE a.id=1")->fetch(PDO::FETCH_ASSOC);
        $source=$db->query("SELECT JSON_TYPE(JSON_EXTRACT(state_json,'$.localContacts')) AS type,
                JSON_LENGTH(state_json,'$.localContacts') AS expected
            FROM admin_state WHERE id=1")->fetch(PDO::FETCH_ASSOC);
        if (!$source || $source['type']!=='ARRAY' || !$proof || (int)$proof['expected']!==(int)$source['expected']
            || (int)$proof['expected']!==(int)$proof['copied'] || (int)$proof['mismatches']!==0) {
            throw new RuntimeException('Le miroir ne correspond pas à la source.');
        }
        $insert=$db->prepare("INSERT INTO migration_admin_metadata_v1 (id,state_json,updated_at,source_sha256,source_contact_count)
            SELECT id, JSON_REMOVE(state_json,'$.localContacts'), updated_at, SHA2(state_json,256), ?
            FROM admin_state WHERE id=1");
        $insert->execute([(int)$proof['expected']]);
        $verified=$db->query("SELECT COUNT(*) FROM migration_admin_metadata_v1 m JOIN admin_state a ON a.id=m.id
            WHERE m.id=1 AND BINARY m.source_sha256=BINARY SHA2(a.state_json,256)
              AND BINARY m.state_json=BINARY JSON_REMOVE(a.state_json,'$.localContacts')")->fetchColumn();
        if ($insert->rowCount()!==1 || (int)$verified!==1) throw new RuntimeException('Métadonnées non vérifiées.');
        $db->commit();
        return ['contacts'=>(int)$proof['expected'],'verified'=>true];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}


final class SqlAdminMetadataConflict extends RuntimeException {}

/** Existing admin "changes" payload, excluding collections not yet adapted to SQL. */
function sql_admin_save_compact(PDO $db,array $changes,string $version,array $actor): string
{
    if (!sql_admin_compact_enabled() || $db->inTransaction()) {
        throw new LogicException('Écriture de répétition indisponible.');
    }
    $dbName=$db->query('SELECT DATABASE()')->fetchColumn();
    if (!is_string($dbName) || !preg_match('/^[a-zA-Z0-9_]+_migration$/D',$dbName)) {
        throw new LogicException('Écriture hors copie de test refusée.');
    }
    // Reference-bearing collections use their own contracts until their validation is ported.
    $paths=['mobileAdminMenu'];
    if (!$changes || array_diff(array_keys($changes),$paths) || !preg_match('/^\d{1,12}\.\d{6}$/D',$version)) {
        throw new InvalidArgumentException('Données compactes ou version invalides.');
    }
    $encode=static fn($v)=>json_encode($v,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $bind=[];
    $clauses=[];
    foreach ($changes as $key=>$value) {
        if (!is_array($value) || !array_is_list($value)) throw new InvalidArgumentException('Collection invalide.');
        $bind[]='$.' . $key;
        $bind[]=$encode($value);
        $clauses[]='?, JSON_EXTRACT(?,\'$\')';
    }
    $bind[]=$encode($actor);
    $db->beginTransaction();
    try {
        $current=$db->query('SELECT CAST(UNIX_TIMESTAMP(updated_at) AS CHAR)
             FROM migration_admin_metadata_v1 WHERE id=1 FOR UPDATE')->fetchColumn();
        if (!is_string($current)) throw new RuntimeException('Métadonnées SQL non initialisées.');
        if (!hash_equals($current,$version)) throw new SqlAdminMetadataConflict('Métadonnées modifiées, recharge la page.');
        $update=$db->prepare("UPDATE migration_admin_metadata_v1 SET state_json=JSON_SET(state_json,"
            . implode(',',$clauses)
            . ",'$.activityLog',JSON_ARRAY_INSERT(COALESCE(JSON_EXTRACT(state_json,'$.activityLog'),JSON_ARRAY()),'$[0]',JSON_EXTRACT(?,'$'))),
             updated_at=GREATEST(NOW(6), updated_at + INTERVAL 1 MICROSECOND) WHERE id=1");
        $update->execute($bind);
        if ($update->rowCount()!==1) throw new RuntimeException('Modification non vérifiée.');
        $next=$db->query('SELECT CAST(UNIX_TIMESTAMP(updated_at) AS CHAR) FROM migration_admin_metadata_v1 WHERE id=1')->fetchColumn();
        if (!is_string($next) || $next===$version) throw new RuntimeException('Version non vérifiée.');
        foreach ($changes as $key=>$sent) {
            $read=$db->prepare('SELECT JSON_EXTRACT(state_json, ?) FROM migration_admin_metadata_v1 WHERE id=1');
            $read->execute(['$.' . $key]);
            $saved=json_decode((string)$read->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
            if ($saved!==$sent) throw new RuntimeException('Collection non vérifiée.');
        }
        $db->commit();
        return $next;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}


/** Compact-only collections whose existing screens do not mutate contacts or their references. */
function sql_screen_independent_keys(): array
{
    return ['documents','documentFolders','mailTemplates','mobileAdminMenu','parliamentWork','calendarEvents','calendarEventCategories','campaignEvents','permanenceRequests','teamTasks','localFolders','teamFolders','permanenceKeywords','savedContactSearches',
        'specialLetters','deathEmailTemplates','deathRelationOptions','deathCases',
        'contactKeywords','contactFields','deletedContactFields','templates','trombinoscopeCategories','trombinoscopePeople',
        'citizenRequests','addons','campaign','photoLibrary'];
}

/** Collections stored as one object rather than a list. */
function sql_screen_object_keys(): array
{
    return ['campaign','photoLibrary'];
}

/**
 * Death cases change through this route only when a relation is renamed or a Word template is
 * removed: same cases, same recipients, only their relation label or template may differ.
 * Everything else (deceased, recipients, letters, dates) goes through its verified route.
 */
function sql_screen_death_case_side_effects(array $old,array $new): void
{
    $strip=static function(array $cases): array {
        foreach ($cases as &$case) {
            if (!is_array($case)||!is_array($case['relatives']??[])) throw new InvalidArgumentException('Dossier décès invalide.');
            foreach ($case['relatives'] as &$relative) {
                if (!is_array($relative)) throw new InvalidArgumentException('Proche invalide.');
                foreach (['relation','templateId'] as $field) if (isset($relative[$field])&&!is_string($relative[$field])) throw new InvalidArgumentException('Proche invalide.');
                unset($relative['relation'],$relative['templateId']);
            }
        }
        return $cases;
    };
    if ($strip($old)!==$strip($new)) throw new InvalidArgumentException('Les dossiers décès s’enregistrent depuis leur fiche.');
}

function sql_screen_save_independent(PDO $db,array $changes,string $version,array $actor): string
{
    if (!sql_admin_compact_enabled() || $db->inTransaction()
        || !preg_match('/^[a-zA-Z0-9_]+_migration$/D',(string)$db->query('SELECT DATABASE()')->fetchColumn())) {
        throw new LogicException('Écriture compacte indisponible.');
    }
    if (!$changes || array_diff(array_keys($changes),sql_screen_independent_keys())
        || !preg_match('/^\d{1,12}\.\d{6}$/D',$version)) {
        throw new InvalidArgumentException('Collection ou version non autorisée.');
    }
    $encode=static fn($v)=>json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    $bind=[];$clauses=[];
    foreach ($changes as $key=>$value) {
        if (!is_array($value)) throw new InvalidArgumentException('Liste attendue.');
        if (in_array($key,sql_screen_object_keys(),true)) {
            if ($value && array_is_list($value)) throw new InvalidArgumentException('Objet attendu.');
            $value=(object)$value;
        } elseif (!array_is_list($value)) throw new InvalidArgumentException('Liste attendue.');
        $bind[]='$.' . $key;
        $bind[]=$encode($value);
        $clauses[]="?, JSON_EXTRACT(?, '$')";
    }
    $bind[]=$encode($actor);
    $db->beginTransaction();
    try {
        $current=$db->query('SELECT CAST(UNIX_TIMESTAMP(updated_at) AS CHAR) FROM migration_admin_metadata_v1 WHERE id=1 FOR UPDATE')->fetchColumn();
        if (!is_string($current)||!hash_equals($current,$version)) throw new SqlAdminMetadataConflict('État modifié par un autre utilisateur. Rechargez la page.');
        // Validate only newly introduced contact references. Existing unresolved links
        // are preserved, not silently deleted or redirected by an unrelated edit.
        $referenceKeys=['calendarEvents','campaignEvents','permanenceRequests','teamTasks','savedContactSearches','specialLetters','trombinoscopePeople'];
        if (isset($changes['deathCases'])) {
            $raw=$db->query("SELECT JSON_EXTRACT(state_json,'$.deathCases') FROM migration_admin_metadata_v1 WHERE id=1")->fetchColumn();
            $old=is_string($raw)&&$raw!=='' ? json_decode($raw,true,512,JSON_THROW_ON_ERROR) : [];
            sql_screen_death_case_side_effects(is_array($old)?$old:[],$changes['deathCases']);
        }
        $readOld=$db->prepare('SELECT JSON_EXTRACT(state_json,?) FROM migration_admin_metadata_v1 WHERE id=1');
        $lookup=$db->prepare('SELECT COUNT(*) FROM migration_contact_alias_v1 a JOIN migration_contacts_work_v1 c ON c.ordinal=a.ordinal WHERE a.alias_id=? AND c.retired=0');
        foreach ($referenceKeys as $key) {
            if (!array_key_exists($key,$changes)) continue;
            $readOld->execute(['$.'.$key]);
            $raw=$readOld->fetchColumn();
            $readOld->closeCursor();
            $old=is_string($raw)&&$raw!=='' ? json_decode($raw,true,512,JSON_THROW_ON_ERROR) : [];
            $existing=sql_screen_business_references($key,is_array($old)?$old:[]);
            foreach (array_diff_key(sql_screen_business_references($key,$changes[$key]),$existing) as $reference) {
                $lookup->execute([$reference]);
                $matches=(int)$lookup->fetchColumn();
                $lookup->closeCursor();
                if ($matches!==1) throw new InvalidArgumentException('Nouvelle référence contact absente ou ambiguë.');
            }
        }
        if (isset($changes['savedContactSearches'])) {
            $candidate=['savedContactSearches'=>$changes['savedContactSearches']];
            $oldState=json_decode((string)$db->query('SELECT state_json FROM migration_admin_metadata_v1 WHERE id=1')->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
            $candidate += $oldState;
            $seen=[];
            foreach ($changes['savedContactSearches'] as $list) {
                if (isset($seen[$list['id']])) throw new InvalidArgumentException('Identifiant de liste en double.');
                $seen[$list['id']]=true;
                $args=[];
                contact_screen_saved_predicate($list['id'],$candidate,$args);
            }
        }
        $stmt=$db->prepare("UPDATE migration_admin_metadata_v1 SET state_json=JSON_SET(state_json,"
            .implode(',',$clauses)
            .",'$.activityLog',JSON_ARRAY_INSERT(COALESCE(JSON_EXTRACT(state_json,'$.activityLog'),JSON_ARRAY()),'$[0]',JSON_EXTRACT(?,'$'))),"
            ."updated_at=GREATEST(NOW(6),updated_at+INTERVAL 1 MICROSECOND) WHERE id=1");
        $stmt->execute($bind);
        if ($stmt->rowCount()!==1) throw new RuntimeException('Écriture non vérifiée.');
        $read=$db->prepare('SELECT JSON_EXTRACT(state_json,?) FROM migration_admin_metadata_v1 WHERE id=1');
        foreach ($changes as $key=>$value) {
            $read->execute(['$.'.$key]);
            $saved=json_decode((string)$read->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
            $read->closeCursor();
            if ($saved!==$value) throw new RuntimeException('Collection non vérifiée.');
        }
        $next=$db->query('SELECT CAST(UNIX_TIMESTAMP(updated_at) AS CHAR) FROM migration_admin_metadata_v1 WHERE id=1')->fetchColumn();
        if (!is_string($next)||$next===$version) throw new RuntimeException('Version non vérifiée.');
        $db->commit();
        return $next;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}


/** Extract links per owner, so moving a dangling ID to another event is not allowed. */
function sql_screen_business_references(string $collection,array $items): array
{
    $result=[];
    $add=static function(string $owner,$id) use (&$result): void {
        if ($id===null||$id==='') return;
        if (!is_string($id)||strlen($id)>768||str_starts_with($id,'sql-row:')) throw new InvalidArgumentException('Identifiant métier invalide.');
        $result[json_encode([$owner,$id],JSON_THROW_ON_ERROR)]=$id;
    };
    foreach ($items as $item) {
        if (!is_array($item)||!is_string($item['id']??null)||$item['id']==='') throw new InvalidArgumentException('Objet métier invalide.');
        $owner=$item['id'];
        if ($collection==='calendarEvents') {
            foreach ($item['contactIds']??[] as $id) $add($owner,$id);
            if (isset($item['contactId'])) $add($owner,$item['contactId']);
            foreach ($item['attendanceByDate']??[] as $day=>$rows) {
                foreach ($rows as $row) $add($owner.'/attendance/'.$day,$row['contactId']??null);
            }
        } elseif ($collection==='campaignEvents') {
            foreach ($item['participants']??[] as $row) $add($owner,$row['contactId']??null);
        } elseif ($collection==='permanenceRequests') $add($owner,$item['contactId']??null);
        elseif ($collection==='teamTasks') $add($owner,$item['linkedContactId']??null);
        elseif ($collection==='specialLetters') $add($owner,$item['contactId']??null);
        elseif ($collection==='trombinoscopePeople') $add($owner,$item['linkedContactId']??null);
        elseif ($collection==='savedContactSearches') {
            foreach (['includeIds','excludeIds','snapshotIds'] as $field) foreach ($item[$field]??[] as $id) $add($owner.'/'.$field,$id);
        }
    }
    return $result;
}
