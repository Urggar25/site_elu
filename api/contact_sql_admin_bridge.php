<?php
declare(strict_types=1);

require_once __DIR__ . '/contact_sql_lifecycle.php';

/** Only the existing death-case entity-update contract is supported here. */
function contact_sql_death_batch(array $updates): array
{
    if (!array_is_list($updates) || count($updates)<1 || count($updates)>2) {
        throw new InvalidArgumentException('Lot dossier décès invalide.');
    }
    $case=$updates[0];
    $contact=$updates[1] ?? null;
    if (!is_array($case) || ($case['collection'] ?? null)!=='deathCases'
        || (isset($case['lookupId']) && $case['lookupId']!==($case['id'] ?? null))
        || ($contact!==null && (!is_array($contact) || ($contact['collection'] ?? null)!=='localContacts'
            || !empty($case['remove']) || !empty($contact['remove']) || !empty($contact['insertIfMissing'])
            || ($contact['id'] ?? '')!==($case['value']['deceasedId'] ?? null)
            || (isset($contact['lookupId']) && $contact['lookupId']!==$contact['id'])))) {
        throw new InvalidArgumentException('Lot dossier décès invalide.');
    }
    return [$case,$contact];
}

function contact_sql_admin_lock(PDO $db): void
{
    if (!$db->inTransaction()) throw new LogicException('Transaction requise.');
    $name=$db->query('SELECT DATABASE()')->fetchColumn();
    if (!is_string($name) || !preg_match('/^[a-zA-Z0-9_]+_migration$/D',$name)) {
        throw new LogicException('Écriture hors copie de test refusée.');
    }
    if (!$db->query('SELECT id FROM migration_contact_index_lock_v1 WHERE id=1 FOR UPDATE')->fetchColumn()
        || !$db->query('SELECT id FROM migration_contact_index_ready_v1 WHERE id=1')->fetchColumn()) {
        throw new ContactSqlProtected('Index absent.');
    }
}

function contact_sql_admin_resolve(PDO $db, string $alias): int
{
    if ($alias==='' || strlen($alias)>768) throw new InvalidArgumentException('Identifiant de contact invalide.');
    // Include retired ordinals in ambiguity detection; their historic aliases are not reusable.
    $matches=contact_lifecycle_statement($db, 'SELECT ordinal FROM migration_contact_alias_v1 WHERE alias_id=? LIMIT 2', [$alias])->fetchAll(PDO::FETCH_COLUMN);
    if (count($matches)!==1) throw new ContactSqlProtected('Référence de contact absente ou ambiguë.');
    $ordinal=(int) $matches[0];
    if (!contact_lifecycle_statement($db, 'SELECT 1 FROM migration_contacts_work_v1 WHERE ordinal=? AND retired=0', [$ordinal])->fetchColumn()) {
        throw new ContactSqlProtected('Fiche retirée.');
    }
    return $ordinal;
}

function contact_sql_admin_death_refs(PDO $db, array $case, ?string $priorAlias, bool $isNew): void
{
    $alias=$case['deceasedId'] ?? '';
    if (!is_string($alias) || (!$isNew && $priorAlias!==$alias)) throw new ContactSqlProtected('Défunt inchangé requis.');
    if ($alias!=='') {
        $ordinal=contact_sql_admin_resolve($db,$alias);
        if ($isNew) {
            $aliases=contact_lifecycle_statement($db,'SELECT alias_id FROM migration_contact_alias_v1 WHERE ordinal=?',[$ordinal])->fetchAll(PDO::FETCH_COLUMN);
            foreach ($aliases as $knownAlias) {
                if (admin_entity_path($db,'deathCases','deceasedId',$knownAlias,true)!==null) {
                    throw new ContactSqlProtected('Un dossier existe déjà pour ce défunt.');
                }
            }
        }
    } elseif ($isNew) {
        throw new ContactSqlProtected('Le défunt est requis.');
    }
    $relatives=$case['relatives'] ?? [];
    if (!is_array($relatives) || !array_is_list($relatives) || count($relatives)>200) throw new InvalidArgumentException('Liste de proches invalide.');
    $seen=[];
    foreach ($relatives as $relative) {
        $id=$relative['contactId'] ?? null;
        if (!is_string($id)) throw new InvalidArgumentException('Référence de proche invalide.');
        $relativeOrdinal=contact_sql_admin_resolve($db,$id);
        if (isset($seen[$relativeOrdinal])) throw new ContactSqlProtected('Proche en double.');
        $seen[$relativeOrdinal]=true;
    }
}

function contact_sql_admin_apply_death(PDO $db, string $alias, array $case, array $submitted): void
{
    $ordinal=contact_sql_admin_resolve($db,$alias);
    $before=contact_lifecycle_record($db,$ordinal);
    if (!$before || (int)$before['retired']===1) throw new ContactSqlProtected('Fiche retirée.');
    $date=$case['deathDate'] ?? '';
    if (!is_string($date) || ($date!=='' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)
        || !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))))) {
        throw new InvalidArgumentException('Date de décès invalide.');
    }
    $old=json_decode($before['payload'],true,512,JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    if (!is_array($old)) throw new ContactSqlProtected('Fiche illisible.');
    // Ignore the browser's stale full contact object. Only modify the fields the legacy death flow owns.
    $fields=['keywords'=>['décès'],'tags'=>['décès'],
        'deathDateApprox'=>$date!=='' ? $date : ($old['deathDateApprox'] ?? ''),
        'updatedAt'=>$case['updatedAt'] ?? null];
    if (!is_string($fields['updatedAt']) || $fields['updatedAt']==='' || strlen($fields['updatedAt'])>40
        || (($submitted['deathDateApprox'] ?? '')!==$fields['deathDateApprox'])) {
        throw new InvalidArgumentException('Métadonnées décès incohérentes.');
    }
    $revision=(int)$before['revision'];
    $q=contact_lifecycle_statement($db,
        "UPDATE migration_contacts_work_v1 SET revision=revision+1,
         payload=JSON_SET(payload,'$.keywords',JSON_EXTRACT(?,'$'),'$.tags',JSON_EXTRACT(?,'$'),
          '$.deathDateApprox',JSON_EXTRACT(?,'$'),'$.updatedAt',JSON_EXTRACT(?,'$'))
         WHERE ordinal=? AND revision=? AND retired=0",
        array_merge(array_map(fn($v)=>json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),array_values($fields)),[$ordinal,$revision]));
    if ($q->rowCount()!==1) throw new ContactSqlRevisionConflict('Fiche modifiée ou absente.');
    $after=contact_lifecycle_record($db,$ordinal);
    if (!$after || (int)$after['revision']!==$revision+1 || $after['contact_id']!==$before['contact_id']) {
        throw new RuntimeException('Fiche non vérifiée.');
    }
    $saved=json_decode($after['payload'],true,512,JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    if ($saved!==array_replace($old,$fields)) {
        throw new RuntimeException('Le contenu de la fiche ne correspond pas à la modification.');
    }
    $index=contact_lifecycle_statement($db,'SELECT deceased FROM migration_contact_search_v1 WHERE ordinal=? FOR UPDATE',[$ordinal])->fetchColumn();
    if ($index===false) throw new ContactSqlProtected('Index de fiche absent.');
    contact_lifecycle_statement($db,'UPDATE migration_contact_search_v1 SET deceased=1 WHERE ordinal=?',[$ordinal]);
    contact_lifecycle_statement($db,'DELETE FROM migration_contact_keyword_v1 WHERE ordinal=?',[$ordinal]);
    contact_lifecycle_statement($db,'INSERT INTO migration_contact_keyword_v1 (ordinal,keyword_id) VALUES (?,?)',[$ordinal,'deces']);
    contact_lifecycle_statement($db,'INSERT INTO migration_contacts_journal_v1 (ordinal,before_revision,before_payload,after_payload_sha256) VALUES (?,?,?,?)',
        [$ordinal,$revision,$before['payload'],hash('sha256',$after['payload'])]);
}
