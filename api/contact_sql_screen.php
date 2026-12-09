<?php
declare(strict_types=1);

require_once __DIR__.'/contact_sql_lifecycle.php';
require_once __DIR__.'/contact_sql_search.php';

/** Rehearsal flags on an isolated copy, or the production phase set by the migration procedure. */
function contact_screen_enabled(): bool {
    return (defined('SITE_SQL_CONTACT_SCREEN') && SITE_SQL_CONTACT_SCREEN === true && contact_sql_rehearsal() && sql_admin_compact_enabled())
        || contact_sql_production_serving();
}
function contact_screen_ready(PDO $db): void {
    if (!contact_screen_enabled() || !contact_sql_storage_allowed($db)
        || !$db->query('SELECT id FROM migration_contact_index_ready_v1 WHERE id=1')->fetchColumn()
        || !$db->query('SELECT id FROM migration_admin_metadata_v1 WHERE id=1')->fetchColumn()) {
        throw new ContactSqlProtected('Stockage SQL de recette non initialisé.');
    }
}
function contact_screen_state(PDO $db, bool $lock=false): array {
    $q=$db->query('SELECT state_json,CAST(UNIX_TIMESTAMP(updated_at) AS CHAR) AS version FROM migration_admin_metadata_v1 WHERE id=1'.($lock?' FOR UPDATE':''));
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if (!$row) throw new ContactSqlProtected('Métadonnées indisponibles.');
    return ['state'=>json_decode($row['state_json'],true,512,JSON_THROW_ON_ERROR),'version'=>$row['version']];
}
function contact_screen_fields(array $metadata): array {
    $fields=array_fill_keys(explode(' ','firstName lastName usageName birthName email mobile phone city postalCode streetNumber streetName streetNameFull category organization role profession gender birthDate deathDateApprox emailCampaignStatus keywords notes'),'text');
    $fields['birthDate']='date';
    foreach ($metadata['contactFields'] ?? [] as $field) {
        $id=$field['id'] ?? '';
        if (is_string($id) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,100}$/D',$id)) $fields[$id]=$field['type'] ?? 'text';
    }
    foreach (array_merge($metadata['deletedContactFields'] ?? [],['id','tags','entityType','institutionId','createdAt','updatedAt','comments','__proto__','constructor']) as $id) unset($fields[$id]);
    return $fields;
}
function contact_screen_like(string $v): string {
    return strtr($v,['!'=>'!!','%'=>'!%','_'=>'!_']);
}
/** SQL normalization for the initial screen integration. Collation handles French accents.
 * Not a claim of byte-for-byte Intl.Collator/JS normalization parity.
 */
function contact_screen_normal_sql(string $expr): string {
    return "TRIM(REGEXP_REPLACE(COALESCE($expr,''),'[^[:alnum:]]+',' ')) COLLATE utf8mb4_unicode_ci";
}
function contact_screen_field_sql(string $field): string {
    if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,100}$/D',$field)) throw new InvalidArgumentException('Champ invalide.');
    $aliases=[
        'firstName'=>['firstName','prenom'],
        'lastName'=>['lastName','nom','usageName','nomDusage','birthName','nomDeNaissance'],
        'usageName'=>['usageName','nomDusage','lastName','nom'],
        'birthName'=>['birthName','nomDeNaissance'],
        'birthDate'=>['birthDate','dateNaissance','dateDeNaissance']
    ];
    $p="JSON_EXTRACT(c.payload,'$.".$field."')";
    if (!isset($aliases[$field])) return $p;
    $parts=[];
    foreach ($aliases[$field] as $alias) $parts[]="NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(c.payload,'$.$alias')),'null'),'')";
    return "JSON_QUOTE(COALESCE(".implode(',',$parts).",''))";
}
/** Request-local capability flag. Only the page endpoint enables it after checking the schema.
 * Other callers retain the same legacy predicates until they opt in. */
function contact_screen_projection(?PDO $db=null): bool {
    static $ready=false;
    if ($db!==null) {
        $ready=(int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='migration_contacts_work_v1' AND COLUMN_NAME IN ('search_first_norm','search_last_norm','search_usage_norm','search_birth_norm','search_city_norm','search_first_raw','search_last_raw','search_usage_raw','search_birth_raw','search_city_raw')")->fetchColumn()===10;
    }
    return $ready;
}
function contact_screen_projection_column(string $field,string $suffix,bool $light=false): ?string {
    $map=['firstName'=>'first','lastName'=>'last','usageName'=>'usage','birthName'=>'birth','city'=>'city'];
    return ($light || contact_screen_projection()) && isset($map[$field]) ? 'c.search_'.$map[$field].'_'.$suffix : null;
}
function contact_screen_rule(string $field,string $type,string $op,string $value,array &$args,bool $light=false): string {
    $p=$light && $field==='city' ? 'c.city_json' : contact_screen_field_sql($field);
    $array="CASE WHEN JSON_TYPE($p)='ARRAY' THEN $p ELSE JSON_ARRAY($p) END";
    $rows="JSON_TABLE($array,'$[*]' COLUMNS (v TEXT PATH '$' NULL ON EMPTY NULL ON ERROR)) fval";
    $norm=contact_screen_normal_sql('CONVERT(fval.v USING utf8mb4)');
    if ($op==='empty' || $op==='not_empty') return ($op==='empty'?'NOT ':'')."EXISTS (SELECT 1 FROM $rows WHERE TRIM(COALESCE(fval.v,''))<>'')";
    if ($value==='') return '1=1';
    if ($op==='before' || $op==='after') {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)) return '0=1';
        $args[]=$value;
        return "LEFT(JSON_UNQUOTE($p),10) ".($op==='before'?'<':'>')." ?";
    }
    if ($op==='contains' && $field==='birthDate' && preg_match('/^(\d{1,3})(?:\s*-\s*(\d{1,3}))?$/D',$value,$m)) {
        $min=(int)$m[1];$max=isset($m[2])?(int)$m[2]:$min;
        $args[]=min($min,$max);$args[]=max($min,$max);
        return "TIMESTAMPDIFF(YEAR,STR_TO_DATE(LEFT(JSON_UNQUOTE($p),10),'%Y-%m-%d'),CURDATE()) BETWEEN ? AND ?";
    }
    if ($op==='contains' && $type==='boolean') {
        if ($value==='all') return '1=1';
        return ($value==='true'?'':'NOT ')."COALESCE(JSON_UNQUOTE($p) NOT IN ('false','0','','null'),0)";
    }
    if (!in_array($op,['contains','not_contains','equals','not_equals','starts_with'],true)) throw new InvalidArgumentException('Opérateur invalide.');
    $neg=in_array($op,['not_contains','not_equals'],true);
    // City retains its array/null fallback: historical non-scalar values must not change semantics.
    $projected=$type==='text' && $field!=='city' ? contact_screen_projection_column($field,'norm',$light) : null;
    if ($projected!==null) $norm=$projected;
    if (in_array($op,['equals','not_equals'],true)) {
        $test="$norm = ?";$args[]=$value;
    } else {
        $test="$norm LIKE ? ESCAPE '!'";$args[]=($op==='starts_with'?'':'%').contact_screen_like($value).'%';
    }
    if ($light && $field==='city') {
        // Only strings use the scalar shortcut. Preserve the old array/null/object matcher.
        $scalar=str_replace($norm,'c.search_city_norm',$test);
        $args[]=$args[count($args)-1];
        return ($neg?'NOT ':'')."(CASE WHEN c.city_kind='STRING' THEN ($scalar) ELSE EXISTS (SELECT 1 FROM $rows WHERE $test) END)";
    }
    if ($projected!==null) return ($neg?'NOT ':'')."($test)";
    // Alias fields are scalar by construction (contact_screen_field_sql returns JSON_QUOTE).
    // Avoid a correlated JSON_TABLE for every contact; preserve the exact normalization and LIKE pattern.
    if (in_array($field,['firstName','lastName','usageName','birthName','birthDate'],true)) {
        $scalar=contact_screen_normal_sql("CONVERT(JSON_UNQUOTE($p) USING utf8mb4)");
        $test=str_replace($norm,$scalar,$test);
        return ($neg?'NOT ':'')."($test)";
    }
    return ($neg?'NOT ':'')."EXISTS (SELECT 1 FROM $rows WHERE $test)";
}
function contact_screen_activity(array $metadata,string $kind): array {
    $ids=[];
    if (in_array($kind,['campaign','attendance','absence'],true)) {
        foreach ($metadata['campaignEvents'] ?? [] as $event) foreach ($event['participants'] ?? [] as $p)
            if ($kind==='campaign' || ($p['status'] ?? '')===($kind==='attendance'?'attended':'absent')) $ids[]=$p['contactId'] ?? '';
    } elseif ($kind==='calendar') {
        foreach ($metadata['calendarEvents'] ?? [] as $event) foreach ($event['contactIds'] ?? [] as $id) $ids[]=$id;
    } elseif ($kind==='task') {
        foreach ($metadata['teamTasks'] ?? [] as $item) $ids[]=$item['linkedContactId'] ?? '';
    } elseif ($kind==='permanence') {
        foreach ($metadata['permanenceRequests'] ?? [] as $item) $ids[]=$item['contactId'] ?? '';
    } else throw new InvalidArgumentException('Activité inconnue.');
    return array_values(array_unique(array_filter($ids,'is_string')));
}
function contact_screen_plan(array $filters,array $metadata,bool $light=false): array {
    $fields=contact_screen_fields($metadata);
    $status=$light?'c':'s';
    $where=['c.retired=0',"$status.institution=0"];$args=[];
    if (($filters['includeDeceased'] ?? false)!==true) $where[]="$status.deceased=0";
    foreach (['keywordIds','keywordExcludeIds'] as $key) {
        $ids=contact_sql_keyword_ids($filters[$key] ?? []);
        if (!$ids) continue;
        $in=implode(',',array_fill(0,count($ids),'?'));
        $sub="SELECT 1 FROM migration_contact_keyword_v1 k WHERE k.ordinal=c.ordinal AND k.keyword_id IN ($in)";
        if ($key==='keywordIds' && ($filters['keywordMode'] ?? 'OR')==='AND') {
            $where[]="(SELECT COUNT(*) FROM migration_contact_keyword_v1 k WHERE k.ordinal=c.ordinal AND k.keyword_id IN ($in))=?";
            array_push($args,...$ids);$args[]=count($ids);
        } else {
            $where[]=($key==='keywordExcludeIds'?'NOT ':'')."EXISTS ($sub)";array_push($args,...$ids);
        }
    }
    $q=$filters['q'] ?? '';
    if (!is_string($q) || strlen($q)>500) throw new InvalidArgumentException('Recherche invalide.');
    if ($q!=='') {
        // Search the name/address tuple and individual JSON string values, not JSON property names.
        $norm=contact_screen_normal_sql("CONCAT_WS(' ',c.first_name,c.last_name,c.city,JSON_UNQUOTE(JSON_EXTRACT(c.payload,'$.email')),JSON_UNQUOTE(JSON_EXTRACT(c.payload,'$.phone')))");
        $where[]="($norm LIKE ? ESCAPE '!' OR JSON_SEARCH(c.payload,'one',?,'!') IS NOT NULL OR EXISTS (SELECT 1 FROM migration_contact_alias_v1 a WHERE a.ordinal=c.ordinal AND CONVERT(a.alias_id USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE ? ESCAPE '!'))";
        $v='%'.contact_screen_like($q).'%';array_push($args,$v,$v,$v);
    }
    $rules=$filters['rules'] ?? [];
    if (!is_array($rules)||!array_is_list($rules)||count($rules)>150) throw new InvalidArgumentException('Critères invalides.');
    $parts=[];
    foreach ($rules as $rule) {
        $field=$rule['field'] ?? '';$op=$rule['op'] ?? 'contains';$v=$rule['value'] ?? '';
        if (!is_string($field)||!isset($fields[$field])||!is_string($op)||!is_string($v)||strlen($v)>1000) throw new InvalidArgumentException('Critère invalide.');
        $parts[]=contact_screen_rule($field,$fields[$field],$op,$v,$args,$light);
    }
    if ($parts) $where[]='('.implode(($filters['fieldJoinMode'] ?? 'AND')==='OR'?' OR ':' AND ',$parts).')';
    foreach (['pickerName'=>['lastName','usageName','birthName'],'pickerCity'=>['city','postalCode']] as $key=>$columns) {
        $v=$filters[$key] ?? '';
        if ($v==='') continue;
        if (!is_string($v)||strlen($v)>500) throw new InvalidArgumentException('Recherche de référence invalide.');
        $parts=[];
        foreach ($columns as $field) $parts[]=contact_screen_rule($field,'text','contains',$v,$args,$light);
        $where[]='('.implode(' OR ',$parts).')';
    }
    $activity=$filters['activityKind'] ?? '';
    if ($activity!=='') {
        if (!is_string($activity)) throw new InvalidArgumentException('Activité invalide.');
        $ids=contact_screen_activity($metadata,$activity);
        $where[]="EXISTS (SELECT 1 FROM migration_contact_alias_v1 a JOIN JSON_TABLE(?, '$[*]' COLUMNS (ref VARCHAR(768) PATH '$')) j ON a.alias_id=BINARY j.ref WHERE a.ordinal=c.ordinal)";
        $args[]=json_encode($ids,JSON_THROW_ON_ERROR);
    }
    if (array_key_exists('selectedOrdinals',$filters)) {
        $selected=$filters['selectedOrdinals'];
        if (!is_array($selected)||!array_is_list($selected)||count($selected)>10000) throw new InvalidArgumentException('Sélection invalide.');
        $selected=array_values(array_unique(array_map(static fn($v)=>contact_sql_pos($v,'ordinal',1,PHP_INT_MAX),$selected)));
        $where[]="c.ordinal IN (SELECT j.ord FROM JSON_TABLE(?, '$[*]' COLUMNS (ord BIGINT UNSIGNED PATH '$')) j)";
        $args[]=json_encode($selected,JSON_THROW_ON_ERROR);
    }
    if (isset($filters['savedListId'])) {
        if (!is_string($filters['savedListId'])) throw new InvalidArgumentException('Liste invalide.');
        $where[]=contact_screen_saved_predicate($filters['savedListId'],$metadata,$args);
    }
    if (($filters['linkOnly'] ?? false)===true) {
        $where[]='EXISTS (SELECT 1 FROM migration_contact_alias_v1 a WHERE a.ordinal=c.ordinal AND NOT EXISTS (SELECT 1 FROM migration_contact_alias_v1 o WHERE o.alias_id=a.alias_id AND o.ordinal<>c.ordinal))';
    }
    $sort=$filters['sortBy'] ?? '';
    // Historical positions keep their order; newly created rows appear first as in the existing UI.
    $boundary='(SELECT source_contact_count FROM migration_admin_metadata_v1 WHERE id=1)';
    $order="CASE WHEN c.ordinal>$boundary THEN 0 ELSE 1 END, CASE WHEN c.ordinal>$boundary THEN c.ordinal ELSE 0 END DESC,c.ordinal";
    if ($sort!=='') {
        if (!is_string($sort)||!isset($fields[$sort])) throw new InvalidArgumentException('Tri invalide.');
        $sortExpr=contact_screen_projection_column($sort,'raw',$light) ?? ('JSON_UNQUOTE('.contact_screen_field_sql($sort).')');
        $order=$sortExpr.' COLLATE utf8mb4_unicode_ci '.(($filters['sortOrder'] ?? '')==='desc'?'DESC':'ASC').', c.ordinal';
    }
    $from=$light?' FROM migration_contact_fast_v1 c WHERE ':' FROM migration_contacts_work_v1 c JOIN migration_contact_search_v1 s ON c.ordinal=s.ordinal WHERE ';
    return ['from'=>$from.implode(' AND ',$where),'args'=>$args,'order'=>$order];
}
/** A separate small table is used only for filters that can be compiled without the payload. */
function contact_screen_light_ready(PDO $db): bool {
    try {return (bool)$db->query('SELECT id FROM migration_contact_fast_ready_v1 WHERE id=1')->fetchColumn();}
    catch (PDOException $e) {if ((int)($e->errorInfo[1]??0)===1146) return false;throw $e;}
}
function contact_screen_light_eligible(array $filters,array $metadata): bool {
    $allowed=['q','includeDeceased','keywordIds','keywordExcludeIds','keywordMode','rules','fieldJoinMode','activityKind','sortBy','sortOrder','page','perPage','selectedOrdinals','linkOnly','pickerName','pickerCity','savedListId'];
    if (array_diff(array_keys($filters),$allowed)) return false;
    foreach (['q','activityKind','pickerCity'] as $key) if (($filters[$key]??'')!=='') return false;
    if (isset($filters['savedListId'])) return false;
    $fields=contact_screen_fields($metadata);
    $identity=['firstName','lastName','usageName','birthName','city'];
    if (($filters['sortBy']??'')!=='' && !in_array($filters['sortBy'],$identity,true)) return false;
    if (!is_array($filters['rules']??[])) return false;
    foreach ($filters['rules']??[] as $rule) {
        if (!is_array($rule)) return false;
        $field=$rule['field']??'';
        if (!in_array($field,$identity,true)||($fields[$field]??null)!=='text'||!in_array($rule['op']??'contains',['contains','not_contains','equals','not_equals','starts_with'],true)) return false;
    }
    return true;
}
function contact_screen_page(PDO $db,array $filters,array $metadata): array {
    $limit=contact_sql_pos($filters['perPage'] ?? 100,'perPage',1,1000);
    $page=contact_sql_pos($filters['page'] ?? 1,'page',1,1000000);
    $started=hrtime(true);
    $light=contact_screen_light_ready($db);
    $fast=$light && contact_screen_light_eligible($filters,$metadata);
    $projected=$fast || contact_screen_projection($db);
    $plan=contact_screen_plan($filters,$metadata,$fast);
    $planned=hrtime(true);
    $total=(int)contact_lifecycle_statement($db,'SELECT COUNT(*)'.$plan['from'],$plan['args'])->fetchColumn();
    $counted=hrtime(true);
    $page=min($page,max(1,(int)ceil($total/$limit)));
    // Resolve only the page ordinals before reading wide payloads and computing link IDs.
    $offset=($page-1)*$limit;
    if ($total===0) $ids=[];
    elseif ($fast && ($filters['sortBy']??'')==='') {
        // Two index-ordered ranges preserve the historical order without CASE/filesort.
        // Query the new rows first, then the historic rows. Count the new range only for deep pages.
        $boundary=(int)$db->query('SELECT source_contact_count FROM migration_admin_metadata_v1 WHERE id=1')->fetchColumn();
        $newFrom=$plan['from'].' AND c.ordinal>?';
        $oldFrom=$plan['from'].' AND c.ordinal<=?';
        $newArgs=array_merge($plan['args'],[$boundary]);
        $oldArgs=array_merge($plan['args'],[$boundary]);
        if ($offset===0) {
            $ids=contact_lifecycle_statement($db,'SELECT c.ordinal'.$newFrom.' ORDER BY c.ordinal DESC LIMIT ?',array_merge($newArgs,[$limit]))->fetchAll(PDO::FETCH_COLUMN);
            if (count($ids)<$limit) $ids=array_merge($ids,contact_lifecycle_statement($db,'SELECT c.ordinal'.$oldFrom.' ORDER BY c.ordinal LIMIT ?',array_merge($oldArgs,[$limit-count($ids)]))->fetchAll(PDO::FETCH_COLUMN));
        } else {
            $newCount=(int)contact_lifecycle_statement($db,'SELECT COUNT(*)'.$newFrom,$newArgs)->fetchColumn();
            $ids=$offset<$newCount?contact_lifecycle_statement($db,'SELECT c.ordinal'.$newFrom.' ORDER BY c.ordinal DESC LIMIT ? OFFSET ?',array_merge($newArgs,[$limit,$offset]))->fetchAll(PDO::FETCH_COLUMN):[];
            if (count($ids)<$limit) $ids=array_merge($ids,contact_lifecycle_statement($db,'SELECT c.ordinal'.$oldFrom.' ORDER BY c.ordinal LIMIT ? OFFSET ?',array_merge($oldArgs,[$limit-count($ids),max(0,$offset-$newCount)]))->fetchAll(PDO::FETCH_COLUMN));
        }
    } else $ids=contact_lifecycle_statement($db,'SELECT c.ordinal'.$plan['from'].' ORDER BY '.$plan['order'].' LIMIT ? OFFSET ?',array_merge($plan['args'],[$limit,$offset]))->fetchAll(PDO::FETCH_COLUMN);
    $paged=hrtime(true);
    $rows=[];
    if ($ids) {
        $in=implode(',',array_fill(0,count($ids),'?'));
        $rows=contact_lifecycle_statement($db,"SELECT c.ordinal,c.revision,c.contact_id,c.payload,
            (SELECT CONVERT(a.alias_id USING utf8mb4) FROM migration_contact_alias_v1 a WHERE a.ordinal=c.ordinal
             AND NOT EXISTS (SELECT 1 FROM migration_contact_alias_v1 o WHERE o.alias_id=a.alias_id AND o.ordinal<>c.ordinal)
             ORDER BY (a.alias_id=c.contact_id) DESC,a.alias_id LIMIT 1) AS link_id
            FROM migration_contacts_work_v1 c WHERE c.ordinal IN ($in)",$ids)->fetchAll(PDO::FETCH_ASSOC);
        $byId=[];
        foreach ($rows as $row) $byId[(string)$row['ordinal']]=$row;
        $rows=array_map(static fn($id)=>$byId[(string)$id],$ids);
    }
    $loaded=hrtime(true);
    $result=[];
    foreach ($rows as $row) {
        $result[]=['ordinal'=>(string)$row['ordinal'],'revision'=>(string)$row['revision'],'historicalId'=>$row['contact_id'],'linkId'=>$row['link_id'],'contact'=>json_decode($row['payload'],false,512,JSON_THROW_ON_ERROR)];
    }
    $decoded=hrtime(true);
    // Reuse the exact filtered count when the predicates are identical.
    $allPeople=$light?' FROM migration_contact_fast_v1 c WHERE c.retired=0 AND c.institution=0':' FROM migration_contacts_work_v1 c JOIN migration_contact_search_v1 s ON c.ordinal=s.ordinal WHERE c.retired=0 AND s.institution=0';
    $people=$plan['from']===$allPeople ? $total : (int)$db->query('SELECT COUNT(*)'.$allPeople)->fetchColumn();
    $finished=hrtime(true);
    $ms=static fn($a,$b)=>round(($b-$a)/1000000,2);
    return ['total'=>$total,'people'=>$people,'page'=>$page,'rows'=>$result,'performance'=>[
        'projection'=>$projected,'lightweight'=>$fast,'planMs'=>$ms($started,$planned),'countMs'=>$ms($planned,$counted),
        'pageMs'=>$ms($counted,$paged),'payloadMs'=>$ms($paged,$loaded),'decodeMs'=>$ms($loaded,$decoded),
        'peopleMs'=>$ms($decoded,$finished),'totalMs'=>$ms($started,$finished)]];
}
function contact_screen_slug(string $v): string {
    if (class_exists('Normalizer')) {
        $v=Normalizer::normalize($v,Normalizer::FORM_D);
        if (!is_string($v)) throw new InvalidArgumentException('Mot-clé invalide.');
        $v=preg_replace('/[\x{0300}-\x{036f}]/u','',$v);
    } elseif (preg_match('/[^\x00-\x7f]/',$v)) {
        throw new ContactSqlProtected('Extension PHP intl requise pour modifier les mots-clés accentués.');
    }
    return trim(preg_replace('/[^a-z0-9]+/','-',strtolower($v)),'-') ?: 'item';
}
function contact_screen_value($value,int $depth=0): void {
    if ($depth>4 || is_object($value) || (is_string($value)&&strlen($value)>65536) || (is_array($value)&&count($value)>500)) throw new InvalidArgumentException('Valeur de champ invalide.');
    if (is_array($value)) {
        if (!array_is_list($value)) throw new InvalidArgumentException('Liste invalide.');
        foreach ($value as $v) contact_screen_value($v,$depth+1);
    }
}
function contact_screen_mutate(PDO $db,array $input,array $actor,bool $import=false): array {
    $action=$input['action'] ?? '';
    $receipt=$input['receipt'] ?? '';
    if (!in_array($action,['create','edit','retire'],true)||!is_string($receipt)||!preg_match('/^[a-f0-9]{32,64}$/D',$receipt)) throw new InvalidArgumentException('Opération invalide.');
    if ($action==='retire'&&!can_administer($actor)) throw new ContactSqlProtected('Suppression réservée aux administrateurs.');
    $hash=hash('sha256',json_encode($input,JSON_THROW_ON_ERROR));
    if (!$import) $db->beginTransaction();
    elseif (!$db->inTransaction()) throw new LogicException('Transaction import requise.');
    try {
        if (!$db->query('SELECT id FROM migration_contact_index_lock_v1 WHERE id=1 FOR UPDATE')->fetchColumn()) throw new ContactSqlProtected('Index absent.');
        contact_screen_ready($db);
        $meta=contact_screen_state($db,true);
        $prior=contact_lifecycle_statement($db,'SELECT ordinal,revision,request_sha256 FROM migration_contact_lifecycle_v1 WHERE receipt=?',[$receipt])->fetch(PDO::FETCH_ASSOC);
        if ($prior) {
            if (!hash_equals($prior['request_sha256'],$hash)) throw new ContactSqlProtected('Reçu réutilisé.');
            if (!$import) $db->commit();return ['ordinal'=>(string)$prior['ordinal'],'revision'=>(string)$prior['revision'],'version'=>$meta['version'],'replayed'=>true];
        }
        $patch=$input['fields'] ?? [];
        if (!is_array($patch)||count($patch)>150||($action==='retire'&&$patch)) throw new InvalidArgumentException('Champs invalides.');
        $allowed=contact_screen_fields($meta['state']);
        foreach ($patch as $field=>$v) {
            if (!isset($allowed[$field])) throw new InvalidArgumentException('Champ non modifiable.');
            contact_screen_value($v);
        }
        if ($action==='create') {
            if (!$import && (!is_string($patch['lastName'] ?? null)||trim($patch['lastName'])==='')) throw new InvalidArgumentException('Nom requis.');
            $id=$import && isset($input['importId']) ? $input['importId'] : 'SQL_'.strtoupper(bin2hex(random_bytes(16)));
            if (!is_string($id)||$id===''||strlen($id)>768) throw new InvalidArgumentException('Identifiant importé invalide.');
            if (contact_lifecycle_statement($db,'SELECT 1 FROM migration_contact_alias_v1 WHERE alias_id=?',[$id])->fetchColumn()) throw new RuntimeException('Identifiant déjà attribué.');
            $base=['id'=>$id,'createdAt'=>gmdate('c'),'comments'=>[],'category'=>'autre','keywords'=>[],'tags'=>[]];
            $payload=json_encode((object)$base,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            contact_lifecycle_statement($db,'INSERT INTO migration_contacts_work_v1 (contact_id,payload) VALUES (?,?)',[$id,$payload]);
            $ordinal=(int)$db->lastInsertId();$revision=1;
            contact_lifecycle_statement($db,'INSERT INTO migration_contact_search_v1 (ordinal,institution,deceased) VALUES (?,0,0)',[$ordinal]);
            contact_lifecycle_statement($db,'INSERT INTO migration_contact_alias_v1 (ordinal,alias_id) VALUES (?,?)',[$ordinal,$id]);
        } else {
            $ordinal=contact_sql_pos($input['ordinal'] ?? null,'ordinal',1,PHP_INT_MAX);
            $expected=contact_sql_pos($input['revision'] ?? null,'revision',1,PHP_INT_MAX-1);
            $before=contact_lifecycle_record($db,$ordinal);
            if (!$before||(int)$before['retired']!==0||(int)$before['revision']!==$expected) throw new ContactSqlRevisionConflict('Fiche modifiée ou absente.');
            if ((int)contact_lifecycle_statement($db,'SELECT institution FROM migration_contact_search_v1 WHERE ordinal=?',[$ordinal])->fetchColumn()!==0) throw new ContactSqlProtected('Fiche institutionnelle non modifiable ici.');
            $revision=$expected+1;
        }
        if ($action==='retire') {
            contact_lifecycle_reject_unsafe_retirement($db,$before);
            $stmt=contact_lifecycle_statement($db,'UPDATE migration_contacts_work_v1 SET retired=1,revision=? WHERE ordinal=? AND revision=?',[$revision,$ordinal,$expected]);
            if ($stmt->rowCount()!==1) throw new ContactSqlRevisionConflict('Suppression non vérifiée.');
        } else {
            $keywordIds=null;
            if (array_key_exists('keywords',$patch)) {
                if (!is_array($patch['keywords'])||!array_is_list($patch['keywords'])) throw new InvalidArgumentException('Mots-clés invalides.');
                $labels=[];$keywordIds=[];
                foreach ($patch['keywords'] as $label) {
                    if (!is_string($label)) throw new InvalidArgumentException('Mot-clé invalide.');
                    $slug=contact_screen_slug($label);
                    if ($slug==='item') continue;
                    if (strlen($slug)>768) throw new InvalidArgumentException('Mot-clé trop long.');
                    $keywordIds[$slug]=$slug;$labels[]=$label;
                }
                if (isset($keywordIds['deces'])) {$keywordIds=['deces'=>'deces'];$labels=['décès'];}
                else $patch['deathDateApprox']='';
                $patch['keywords']=array_values(array_unique($labels));$patch['tags']=$patch['keywords'];
            }
            // Keep historical aliases synchronized without changing the historical identifier.
            $original=isset($before)?json_decode($before['payload'],true,512,JSON_THROW_ON_ERROR):[];
            foreach (['firstName'=>['prenom'],'lastName'=>['nom'],'usageName'=>['nomDusage'],'birthName'=>['nomDeNaissance'],'birthDate'=>['dateNaissance','dateDeNaissance']] as $key=>$aliases)
                if (array_key_exists($key,$patch)) foreach ($aliases as $alias) if (array_key_exists($alias,$original)) $patch[$alias]=$patch[$key];
            $patch['updatedAt']=gmdate('c');
            $clauses=[];$bind=[];
            foreach ($patch as $key=>$v) {
                $clauses[]="?,JSON_EXTRACT(?,'$')";
                $bind[]='$."'.$key.'"';$bind[]=json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            }
            $bind[]=$revision;$bind[]=$ordinal;$bind[]=$action==='create'?1:$expected;
            $stmt=contact_lifecycle_statement($db,'UPDATE migration_contacts_work_v1 SET payload=JSON_SET(payload,'.implode(',',$clauses).'),revision=? WHERE ordinal=? AND revision=? AND retired=0',$bind);
            if ($stmt->rowCount()!==1) throw new ContactSqlRevisionConflict('Écriture non vérifiée.');
            contact_lifecycle_statement($db,"UPDATE migration_contacts_work_v1 SET first_name=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.firstName')),255),last_name=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.lastName')),255),city=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.city')),255) WHERE ordinal=?",[$ordinal]);
            if ($keywordIds!==null) {
                contact_lifecycle_statement($db,'DELETE FROM migration_contact_keyword_v1 WHERE ordinal=?',[$ordinal]);
                foreach ($keywordIds as $slug) contact_lifecycle_statement($db,'INSERT INTO migration_contact_keyword_v1 (ordinal,keyword_id) VALUES (?,?)',[$ordinal,$slug]);
                contact_lifecycle_statement($db,'UPDATE migration_contact_search_v1 SET deceased=? WHERE ordinal=?',[(int)isset($keywordIds['deces']),$ordinal]);
            }
        }
        $after=contact_lifecycle_record($db,$ordinal);
        if (!$after||(int)$after['revision']!==$revision||(int)$after['retired']!==(int)($action==='retire')||(isset($before)&&$after['contact_id']!==$before['contact_id'])) throw new RuntimeException('État final non vérifié.');
        if ($action!=='retire') {
            $saved=json_decode($after['payload'],true,512,JSON_THROW_ON_ERROR);
            foreach ($patch as $key=>$v) if (!array_key_exists($key,$saved)||$saved[$key]!==$v) throw new RuntimeException('Champ non vérifié.');
        }
        if (isset($before)) contact_lifecycle_statement($db,'INSERT INTO migration_contacts_journal_v1 (ordinal,before_revision,before_payload,after_payload_sha256) VALUES (?,?,?,?)',[$ordinal,$expected,$before['payload'],hash('sha256',$after['payload'])]);
        contact_lifecycle_statement($db,'INSERT INTO migration_contact_lifecycle_v1 (receipt,operation,request_sha256,ordinal,revision) VALUES (?,?,?,?,?)',[$receipt,$action,$hash,$ordinal,$revision]);
        $activity=['id'=>bin2hex(random_bytes(12)),'userId'=>$actor['id'],'userName'=>trim(($actor['first_name']??'').' '.($actor['last_name']??''))?:$actor['login'],'action'=>$action,'target'=>'contact','detail'=>'SQL','createdAt'=>gmdate('c')];
        contact_lifecycle_statement($db,"UPDATE migration_admin_metadata_v1 SET state_json=JSON_SET(state_json,'$.activityLog',JSON_ARRAY_INSERT(COALESCE(JSON_EXTRACT(state_json,'$.activityLog'),JSON_ARRAY()),'$[0]',JSON_EXTRACT(?,'$'))),updated_at=GREATEST(NOW(6),updated_at+INTERVAL 1 MICROSECOND) WHERE id=1",[json_encode($activity,JSON_THROW_ON_ERROR)]);
        $version=(string)$db->query('SELECT CAST(UNIX_TIMESTAMP(updated_at) AS CHAR) FROM migration_admin_metadata_v1 WHERE id=1')->fetchColumn();
        if (!$import) $db->commit();return ['ordinal'=>(string)$ordinal,'revision'=>(string)$revision,'version'=>$version,'replayed'=>false];
    } catch (Throwable $e) {if (!$import&&$db->inTransaction()) $db->rollBack();throw $e;}
}

/** Build a verified export into a private, automatically removed temporary stream. */
function contact_screen_export(PDO $db,array $input,array $metadata) {
    $format=$input['format'] ?? '';
    if (!in_array($format,['csv','json'],true)) throw new InvalidArgumentException('Format invalide.');
    $filters=$input['filters'] ?? null;
    if (!is_array($filters)) throw new InvalidArgumentException('Critères requis.');
    $fields=$input['headers'] ?? [];
    $allowed=contact_screen_fields($metadata)+['id'=>'text'];
    if (!is_array($fields)||!array_is_list($fields)||count($fields)>150) throw new InvalidArgumentException('Colonnes invalides.');
    foreach ($fields as $field) if (!is_string($field)||!isset($allowed[$field])) throw new InvalidArgumentException('Colonne invalide.');
    $plan=contact_screen_plan($filters,$metadata);
    $expected=(int)contact_lifecycle_statement($db,'SELECT COUNT(*)'.$plan['from'],$plan['args'])->fetchColumn();
    $file=tmpfile();
    if (!$file) throw new RuntimeException('Export indisponible.');
    try {
        $write=static function(string $value) use ($file): void {
            if (fwrite($file,$value)!==strlen($value)) throw new RuntimeException('Export incomplet.');
        };
        if ($format==='json') $write('[');
        elseif (fputcsv($file,$fields,';','"','')===false) throw new RuntimeException('Export incomplet.');
        $count=0;
        while ($count<$expected) {
            $rows=contact_lifecycle_statement($db,'SELECT c.payload'.$plan['from'].' ORDER BY '.$plan['order'].' LIMIT ? OFFSET ?',array_merge($plan['args'],[500,$count]))->fetchAll(PDO::FETCH_COLUMN);
            if (!$rows) throw new RuntimeException('Export incomplet.');
            foreach ($rows as $raw) {
                if ($format==='json') $write(($count?',':'').$raw);
                else {
                    $record=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
                    $values=[];
                    foreach ($fields as $field) {
                        $v=$record[$field] ?? '';
                        if (is_array($v)) $v=array_is_list($v)?implode(', ',array_map(static fn($x)=>is_scalar($x)?(string)$x:json_encode($x,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$v)):json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                        $v=(string)$v;
                        if (preg_match('/^[\s\x00-\x1f]*[=+\-@]/u',$v)) $v="'".$v;
                        $values[]=$v;
                    }
                    if (fputcsv($file,$values,';','"','')===false) throw new RuntimeException('Export incomplet.');
                }
                $count++;
            }
        }
        if ($count!==$expected) throw new RuntimeException('Export incomplet.');
        if ($format==='json') $write(']');
        rewind($file);
        return [$file,$format,$count];
    } catch (Throwable $e) {fclose($file);throw $e;}
}

/** Imported IDs are resolved exactly against the alias table; never guess on ambiguity.
 * A row without an ID is a new row, even if its names match another row.
 * Bound the isolated rehearsal batch; all rows commit together or none do.
 */
function contact_screen_import(PDO $db,array $rows,array $actor): array {
    if (!$rows||count($rows)>5000) throw new InvalidArgumentException('Import limité à 5 000 fiches par lot en recette.');
    $db->beginTransaction();
    try {
        if (!$db->query('SELECT id FROM migration_contact_index_lock_v1 WHERE id=1 FOR UPDATE')->fetchColumn()) throw new ContactSqlProtected('Index absent.');
        contact_screen_ready($db);
        $meta=contact_screen_state($db,true);
        $allowed=contact_screen_fields($meta['state']);
        $seen=[];$created=0;$edited=0;
        foreach ($rows as $record) {
            if (!is_array($record)) throw new InvalidArgumentException('Fiche importée invalide.');
            $id=$record['id'] ?? '';
            if (is_int($id)) $id=(string)$id;
            if ($id===null) $id='';
            if (!is_string($id)||strlen($id)>768) throw new InvalidArgumentException('Identifiant importé invalide.');
            $patch=array_intersect_key($record,$allowed);
            if (!$patch) throw new InvalidArgumentException('Fiche importée vide.');
            if (isset($patch['keywords'])&&!is_array($patch['keywords'])) $patch['keywords']=array_values(array_filter(array_map('trim',preg_split('/[,;]/',(string)$patch['keywords'])?:[]),'strlen'));
            $request=['action'=>'create','receipt'=>bin2hex(random_bytes(16)),'fields'=>$patch];
            if ($id!=='') {
                if (isset($seen[$id])) throw new ContactSqlProtected('Identifiant répété dans le fichier : import annulé.');
                $seen[$id]=true;
                $matches=contact_lifecycle_statement($db,'SELECT ordinal FROM migration_contact_alias_v1 WHERE alias_id=? LIMIT 2',[$id])->fetchAll(PDO::FETCH_COLUMN);
                if (count($matches)>1) throw new ContactSqlProtected('Identifiant importé ambigu : import annulé.');
                if ($matches) {
                    $old=contact_lifecycle_record($db,(int)$matches[0]);
                    if (!$old||(int)$old['retired']===1) throw new ContactSqlProtected('Identifiant importé retiré.');
                    $request['action']='edit';$request['ordinal']=(string)$old['ordinal'];$request['revision']=(string)$old['revision'];
                } else $request['importId']=$id;
            }
            contact_screen_mutate($db,$request,$actor,true);
            if ($request['action']==='create') $created++;else $edited++;
        }
        $db->commit();
        return ['imported'=>$created+$edited,'created'=>$created,'edited'=>$edited,'verified'=>true];
    } catch (Throwable $e) {if ($db->inTransaction()) $db->rollBack();throw $e;}
}

/** Resolve only unique historical aliases. An ambiguous reference is never silently reassigned. */
function contact_screen_lookup(PDO $db,array $ids): array {
    if (!array_is_list($ids)||count($ids)>200) throw new InvalidArgumentException('Lot de références invalide.');
    foreach ($ids as $id) if (!is_string($id)||$id===''||strlen($id)>768) throw new InvalidArgumentException('Référence invalide.');
    $ids=array_values(array_unique($ids));
    $rows=contact_lifecycle_statement($db,"SELECT CONVERT(a.alias_id USING utf8mb4) AS link_id,c.ordinal,c.revision,c.contact_id,c.payload
        FROM JSON_TABLE(?, '$[*]' COLUMNS (ref_id VARCHAR(768) PATH '$')) j
        JOIN migration_contact_alias_v1 a ON a.alias_id=BINARY j.ref_id
        JOIN migration_contacts_work_v1 c ON c.ordinal=a.ordinal AND c.retired=0
        WHERE NOT EXISTS (SELECT 1 FROM migration_contact_alias_v1 o WHERE o.alias_id=a.alias_id AND o.ordinal<>a.ordinal)",
        [json_encode($ids,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)])->fetchAll(PDO::FETCH_ASSOC);
    return array_map(static fn($r)=>['linkId'=>$r['link_id'],'ordinal'=>(string)$r['ordinal'],'revision'=>(string)$r['revision'],
        'historicalId'=>$r['contact_id'],'contact'=>json_decode($r['payload'],false,512,JSON_THROW_ON_ERROR)],$rows);
}


/** Compile a saved list into SQL membership, without materializing contact payloads. */
function contact_screen_saved_predicate(string $id,array $metadata,array &$args,array $visiting=[],?int &$budget=null): string {
    if ($budget===null) $budget=0;
    if (++$budget>100||count($visiting)>16||isset($visiting[$id])) throw new InvalidArgumentException('Dépendance de liste trop complexe ou circulaire.');
    $item=null;
    foreach ($metadata['savedContactSearches']??[] as $candidate) if (($candidate['id']??null)===$id) {$item=$candidate;break;}
    if (!$item) throw new InvalidArgumentException('Liste source introuvable.');
    $visiting[$id]=true;
    $members=static function($ids) use (&$args): string {
        if (!is_array($ids)||count($ids)>1000000) throw new InvalidArgumentException('Membres invalides.');
        foreach ($ids as $v) if (!is_string($v)||strlen($v)>768) throw new InvalidArgumentException('Référence invalide.');
        $args[]=json_encode(array_values($ids),JSON_THROW_ON_ERROR);
        return "EXISTS (SELECT 1 FROM migration_contact_alias_v1 a JOIN JSON_TABLE(?, '$[*]' COLUMNS (ref VARCHAR(768) PATH '$')) j ON a.alias_id=BINARY j.ref WHERE a.ordinal=c.ordinal AND NOT EXISTS (SELECT 1 FROM migration_contact_alias_v1 o WHERE o.alias_id=a.alias_id AND o.ordinal<>c.ordinal))";
    };
    $type=$item['listType']??'dynamic';
    if ($type==='manual') return $members($item['includeIds']??[]);
    if ($type==='hybrid') {
        $base=contact_screen_saved_predicate((string)($item['baseId']??''),$metadata,$args,$visiting,$budget);
        $include=$members($item['includeIds']??[]);
        $exclude=$members($item['excludeIds']??[]);
        return "(($base OR $include) AND NOT $exclude)";
    }
    if (!empty($item['isSnapshot'])) return $members($item['snapshotIds']??[]);
    if (!empty($item['sourceIds'])) {
        $parts=[];
        foreach ($item['sourceIds'] as $source) $parts[]=contact_screen_saved_predicate((string)$source,$metadata,$args,$visiting,$budget);
        if (($item['mergeMode']??'OR')==='EXCEPT') {
            $first=array_shift($parts);
            return $parts?"($first AND NOT (".implode(' OR ',$parts).'))':$first;
        }
        return '('.implode(($item['mergeMode']??'OR')==='AND'?' AND ':' OR ',$parts).')';
    }
    // The browser supplies normalized criteria when saving; historical filters are normalized here.
    $raw=$item['filters']??[];
    $norm=static function($v): string {
        $v=(string)$v;
        if (!class_exists('Normalizer') && preg_match('/[^\\x00-\\x7f]/',$v)) throw new InvalidArgumentException('Extension intl requise pour les critères accentués.');
        if (class_exists('Normalizer')) $v=preg_replace('/[\\x{0300}-\\x{036f}]/u','',Normalizer::normalize($v,Normalizer::FORM_D));
        return trim(preg_replace('/[^a-z0-9]+/',' ',strtolower($v)));
    };
    $filters=['q'=>$norm($raw['q']??''),'includeDeceased'=>($raw['includeDeceased']??'')==='1',
        'keywordIds'=>$raw['keywordIds']??[],'keywordExcludeIds'=>$raw['keywordExcludeIds']??[],
        'keywordMode'=>$raw['keywordMode']??'OR','fieldJoinMode'=>$raw['fieldJoinMode']??'AND','activityKind'=>$raw['activityKind']??'','rules'=>[]];
    $fields=contact_screen_fields($metadata);
    $add=static function($field,$op,$value) use (&$filters,$fields,$norm): void {
        if (!isset($fields[$field])) return;
        $value=(string)$value;
        $special=in_array($op,['before','after'],true)||($op==='contains'&&($fields[$field]==='boolean'||($field==='birthDate'&&preg_match('/^\\d+(?:\\s*-\\s*\\d+)?$/D',$value))));
        $filters['rules'][]=['field'=>$field,'op'=>$op,'value'=>$special?$value:$norm($value)];
    };
    foreach ($raw as $key=>$v) if (str_starts_with($key,'field_')) {$field=substr($key,6);$add($field,$raw['op_'.$field]??'contains',$v);}
    foreach ($raw['extraRules']??[] as $r) $add($r['field']??'',$r['op']??'contains',$r['value']??'');
    $plan=contact_screen_plan($filters,$metadata);
    array_push($args,...$plan['args']);
    $prefix=' FROM migration_contacts_work_v1 c JOIN migration_contact_search_v1 s ON c.ordinal=s.ordinal WHERE ';
    if (!str_starts_with($plan['from'],$prefix)) throw new LogicException('Plan inattendu.');
    return '('.substr($plan['from'],strlen($prefix)).')';
}
