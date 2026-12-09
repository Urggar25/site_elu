<?php
declare(strict_types=1);

require_once __DIR__ . '/contact_sql_write_model.php';
require_once __DIR__ . '/contact_sql_metadata.php';

final class ContactSqlProtected extends RuntimeException {}

function contact_lifecycle_input(array $input): array
{
    $action = $input['action'] ?? null;
    if (!in_array($action, ['create','rename','retire'], true)) {
        throw new InvalidArgumentException('Opération inconnue.');
    }
    $keys = ['action','receipt'];
    if ($action !== 'create') array_push($keys,'ordinal','revision');
    if ($action !== 'retire') array_push($keys,'firstName','lastName','city');
    contact_sql_only_keys($input,$keys);
    $token=$input['receipt'] ?? null;
    if (!is_string($token) || !preg_match('/^[a-f0-9]{32,64}$/D',$token)) throw new InvalidArgumentException('Reçu invalide.');
    $result=['action'=>$action,'receipt'=>$token];
    if ($action!=='create') {
        $result['ordinal']=contact_sql_pos($input['ordinal'] ?? null,'ordinal',1,PHP_INT_MAX);
        $result['revision']=contact_sql_pos($input['revision'] ?? null,'revision',1,PHP_INT_MAX-1);
    }
    if ($action!=='retire') {
        $result['firstName']=contact_sql_text($input['firstName'] ?? null,'firstName',255,true);
        $result['lastName']=contact_sql_text($input['lastName'] ?? null,'lastName',255,true);
        $city=$input['city'] ?? '';
        if (!is_string($city)) throw new InvalidArgumentException('Commune invalide.');
        $result['city']=trim($city)==='' ? '' : contact_sql_text($city,'city',255,true);
    }
    return $result;
}

function contact_lifecycle_has_reference(array $metadata,array $aliases): bool
{
    $ids=array_fill_keys($aliases,true);
    $todo=[$metadata];
    while ($todo) {
        $value=array_pop($todo);
        if (is_array($value)) {
            foreach ($value as $key=>$nested) {
                if (isset($ids[(string) $key])) return true;
                if (is_array($nested)) $todo[]=$nested;
                elseif ((is_string($nested)||is_int($nested))&&isset($ids[(string) $nested])) return true;
            }
        }
    }
    return false;
}

function contact_lifecycle_statement(PDO $db,string $sql,array $args=[]): PDOStatement
{
    $q=$db->prepare($sql);
    foreach ($args as $i=>$arg) $q->bindValue($i+1,$arg,is_int($arg) ? PDO::PARAM_INT : PDO::PARAM_STR);
    $q->execute();
    return $q;
}

function contact_lifecycle_record(PDO $db,int $ordinal): ?array
{
    $q=contact_lifecycle_statement($db,'SELECT ordinal,contact_id,revision,retired,payload FROM migration_contacts_work_v1 WHERE ordinal=? FOR UPDATE',[$ordinal]);
    $record=$q->fetch(PDO::FETCH_ASSOC);
    return $record ?: null;
}

function contact_lifecycle_reject_unsafe_retirement(PDO $db,array $row): void
{
    $stateTable=sql_admin_metadata_table(true);
    $metadata=$db->query("SELECT JSON_REMOVE(state_json, '$.localContacts') FROM {$stateTable} WHERE id=1 FOR UPDATE")->fetchColumn();
    $state=is_string($metadata) ? json_decode($metadata,true,512,JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING) : null;
    if (!is_array($state)) throw new ContactSqlProtected('Dépendances non vérifiables.');
    $ordinal=(int) $row['ordinal'];
    $values=contact_lifecycle_statement($db,'SELECT alias_id FROM migration_contact_alias_v1 WHERE ordinal=?',[$ordinal])->fetchAll(PDO::FETCH_COLUMN);
    if (!$values || !is_string($row['contact_id']) || $row['contact_id']==='' || !in_array($row['contact_id'],$values,true)) {
        throw new ContactSqlProtected('Identité historique absente ou non indexée.');
    }
    foreach ($values as $alias) {
        $other=contact_lifecycle_statement($db,'SELECT 1 FROM migration_contact_alias_v1 WHERE alias_id=? AND ordinal<>? LIMIT 1',[$alias,$ordinal]);
        if ($other->fetchColumn()) throw new ContactSqlProtected('Identité historique ambiguë.');
    }
    // Fail closed on any value/key equal to a known reference, across all collections.
    // The test rehearsal does not automatically redirect or clear a linked record.
    if (contact_lifecycle_has_reference($state,$values)) throw new ContactSqlProtected('Fiche référencée.');
}

function contact_lifecycle_apply(PDO $db,array $input): array
{
    $request=contact_lifecycle_input($input);
    $dbName=$db->query('SELECT DATABASE()')->fetchColumn();
    if ($db->inTransaction() || !is_string($dbName) || !preg_match('/^[a-zA-Z0-9_]+_migration$/D',$dbName)) {
        throw new LogicException('Opération réservée à une copie isolée sans transaction préexistante.');
    }
    $hash=hash('sha256',json_encode($request,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    $db->beginTransaction();
    try {
        $guard=$db->query('SELECT id FROM migration_contact_index_lock_v1 WHERE id=1 FOR UPDATE')->fetchColumn();
        if (!$guard || !$db->query('SELECT id FROM migration_contact_index_ready_v1 WHERE id=1')->fetchColumn()) throw new ContactSqlProtected('Index absent.');
        $old=contact_lifecycle_statement($db,'SELECT ordinal,revision,request_sha256 FROM migration_contact_lifecycle_v1 WHERE receipt=?',[$request['receipt']])->fetch(PDO::FETCH_ASSOC);
        if ($old) {
            if (!hash_equals($old['request_sha256'],$hash)) throw new ContactSqlProtected('Reçu déjà utilisé pour une autre opération.');
            $db->commit();
            return ['ordinal'=>(string) $old['ordinal'],'revision'=>(string) $old['revision'],'replayed'=>true];
        }

        $action=$request['action'];
        if ($action==='create') {
            do {
                $id='SQLTEST_' . strtoupper(bin2hex(random_bytes(16)));
                $collision=contact_lifecycle_statement($db,'SELECT 1 FROM migration_contact_alias_v1 WHERE alias_id=? LIMIT 1',[$id])->fetchColumn();
            } while ($collision);
            $payload=json_encode(['id'=>$id,'firstName'=>$request['firstName'],'lastName'=>$request['lastName'],
                'usageName'=>$request['lastName'],'city'=>$request['city'],'keywords'=>[],'tags'=>[],'comments'=>[],'category'=>'autre'],
                JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            contact_lifecycle_statement($db,'INSERT INTO migration_contacts_work_v1 (contact_id,first_name,last_name,city,payload) VALUES (?,?,?,?,?)',
                [$id,$request['firstName'],$request['lastName'],$request['city'],$payload]);
            $ordinal=contact_sql_pos($db->lastInsertId(),'ordinal',1,PHP_INT_MAX);
            $revision=1;
            contact_lifecycle_statement($db,'INSERT INTO migration_contact_search_v1 (ordinal,institution,deceased) VALUES (?,0,0)',[$ordinal]);
            contact_lifecycle_statement($db,'INSERT INTO migration_contact_alias_v1 (ordinal,alias_id) VALUES (?,?)',[$ordinal,$id]);
        } else {
            $ordinal=$request['ordinal'];
            $before=contact_lifecycle_record($db,$ordinal);
            if (!$before || (int) $before['retired']===1 || (int) $before['revision']!==$request['revision']) {
                throw new ContactSqlRevisionConflict('Fiche modifiée ou absente.');
            }
            $revision=$request['revision']+1;
            if ($action==='retire') {
                contact_lifecycle_reject_unsafe_retirement($db,$before);
                $update=contact_lifecycle_statement($db,'UPDATE migration_contacts_work_v1 SET retired=1,revision=? WHERE ordinal=? AND revision=? AND retired=0',[$revision,$ordinal,$request['revision']]);
            } else {
                // SQL-native identities stay stable. Existing snapshot identities still need a canonical transition.
                if (!contact_lifecycle_statement($db,"SELECT 1 FROM migration_contact_lifecycle_v1 WHERE ordinal=? AND operation='create' LIMIT 1",[$ordinal])->fetchColumn()) {
                    throw new ContactSqlProtected('L’identité importée nécessite une réconciliation avant modification.');
                }
                $update=contact_lifecycle_statement($db,
                    "UPDATE migration_contacts_work_v1 SET first_name=?,last_name=?,city=?,revision=?,
                        payload=JSON_SET(payload,'$.firstName',JSON_EXTRACT(?,'$'),'$.lastName',JSON_EXTRACT(?,'$'),'$.usageName',JSON_EXTRACT(?,'$'),'$.city',JSON_EXTRACT(?,'$'))
                     WHERE ordinal=? AND revision=? AND retired=0",
                    [$request['firstName'],$request['lastName'],$request['city'],$revision,
                     json_encode($request['firstName'],JSON_THROW_ON_ERROR),json_encode($request['lastName'],JSON_THROW_ON_ERROR),
                     json_encode($request['lastName'],JSON_THROW_ON_ERROR),json_encode($request['city'],JSON_THROW_ON_ERROR),
                     $ordinal,$request['revision']]);
            }
            if ($update->rowCount()!==1) throw new ContactSqlRevisionConflict('Fiche modifiée ou absente.');
            $changed=contact_lifecycle_record($db,$ordinal);
            if (!$changed || (int) $changed['revision']!==$revision || $changed['contact_id']!==$before['contact_id']) {
                throw new RuntimeException('Modification non vérifiée.');
            }
            contact_lifecycle_statement($db,'INSERT INTO migration_contacts_journal_v1 (ordinal,before_revision,before_payload,after_payload_sha256) VALUES (?,?,?,?)',
                [$ordinal,$request['revision'],$before['payload'],hash('sha256',$changed['payload'])]);
        }
        $after=contact_lifecycle_record($db,$ordinal);
        if (!$after || (int) $after['revision']!==$revision || (int) $after['retired']!==(int) ($action==='retire')) {
            throw new RuntimeException('État final non vérifié.');
        }
        if ($action!=='retire') {
            $record=json_decode($after['payload'],true,512,JSON_THROW_ON_ERROR);
            foreach (['firstName','lastName','city'] as $field) {
                if (($record[$field]??null)!==$request[$field]) throw new RuntimeException('État final non vérifié.');
            }
        }
        contact_lifecycle_statement($db,'INSERT INTO migration_contact_lifecycle_v1 (receipt,operation,request_sha256,ordinal,revision) VALUES (?,?,?,?,?)',
            [$request['receipt'],$action,$hash,$ordinal,$revision]);
        $db->commit();
        return ['ordinal'=>(string) $ordinal,'revision'=>(string) $revision,'replayed'=>false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
