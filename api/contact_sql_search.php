<?php
declare(strict_types=1);

require_once __DIR__ . '/contact_sql_read_model.php';

function contact_sql_search_plan(array $request): array
{
    contact_sql_only_keys($request, [
        'action','after','limit','city','firstNamePrefix','lastNamePrefix',
        'keywordIds','keywordExcludeIds','keywordMode','includeDeceased',
    ]);
    $action = $request['action'] ?? 'search-page';
    $projections = [
        'search-page' => 'c.ordinal,c.revision,c.payload',
        'search-select' => 'c.ordinal',
        'search-export' => 'c.ordinal,c.revision,c.payload',
        'search-count' => 'COUNT(*) AS total',
    ];
    if (!is_string($action) || !isset($projections[$action])) throw new InvalidArgumentException('Action inconnue.');
    $count = $action === 'search-count';
    if ($count && (array_key_exists('after',$request) || array_key_exists('limit',$request))) {
        throw new InvalidArgumentException('Le comptage ne dépend pas de la pagination.');
    }
    $includeDeceased = $request['includeDeceased'] ?? false;
    $mode = $request['keywordMode'] ?? 'OR';
    if (!is_bool($includeDeceased) || !in_array($mode, ['OR','AND'], true)) throw new InvalidArgumentException('Filtre invalide.');
    $where = ['f.institution=0','c.retired=0'];
    $args = [];
    if (!$count) {
        $limit = contact_sql_pos($request['limit'] ?? 50,'limit',1,200);
        $where[] = 'c.ordinal > ?';
        $args[] = contact_sql_pos($request['after'] ?? 0,'after',0,PHP_INT_MAX);
    }
    if (!$includeDeceased) $where[] = 'f.deceased=0';
    if (isset($request['city'])) {
        $where[] = 'c.city = ?';
        $args[] = contact_sql_text($request['city'],'city',255,true);
    }
    foreach (['lastNamePrefix'=>'last_name','firstNamePrefix'=>'first_name'] as $key=>$column) {
        if (!isset($request[$key])) continue;
        $where[] = "c.$column LIKE ? ESCAPE '!'";
        $args[] = strtr(contact_sql_text($request[$key],$key,255,true),['!'=>'!!','%'=>'!%','_'=>'!_']) . '%';
    }
    $wanted = contact_sql_keyword_ids($request['keywordIds'] ?? []);
    $excluded = contact_sql_keyword_ids($request['keywordExcludeIds'] ?? []);
    if ($excluded) {
        $in = implode(',',array_fill(0,count($excluded),'?'));
        $where[] = "NOT EXISTS (SELECT 1 FROM migration_contact_keyword_v1 k WHERE k.ordinal=c.ordinal AND k.keyword_id IN ($in))";
        array_push($args,...$excluded);
    }
    if ($wanted) {
        $in=implode(',',array_fill(0,count($wanted),'?'));
        if ($mode==='AND') {
            // The index primary key ensures each normalized keyword counts once.
            $where[]="(SELECT COUNT(*) FROM migration_contact_keyword_v1 k WHERE k.ordinal=c.ordinal AND k.keyword_id IN ($in)) = ?";
            array_push($args,...$wanted);
            $args[]=count($wanted);
        } else {
            $where[]="EXISTS (SELECT 1 FROM migration_contact_keyword_v1 k WHERE k.ordinal=c.ordinal AND k.keyword_id IN ($in))";
            array_push($args,...$wanted);
        }
    }
    $sql='SELECT ' . $projections[$action] . ' FROM migration_contacts_work_v1 c'
       . ' JOIN migration_contact_search_v1 f ON f.ordinal=c.ordinal WHERE ' . implode(' AND ',$where);
    if (!$count) {
        $args[]=$limit+1;
        $sql.=' ORDER BY c.ordinal LIMIT ?';
    }
    return ['kind'=>$action,'limit'=>$limit ?? 0,'sql'=>$sql,'args'=>$args];
}

function contact_sql_keyword_ids($values): array
{
    if (!is_array($values) || !array_is_list($values) || count($values)>100) throw new InvalidArgumentException('Liste de mots-clés invalide.');
    foreach ($values as $v) {
        if (!is_string($v) || strlen($v)>768 || $v==='item' || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',$v)) {
            throw new InvalidArgumentException('Identifiant de mot-clé invalide.');
        }
    }
    // Numeric-string keys otherwise become PHP integers and get bound as SQL ints.
    return array_values(array_unique($values,SORT_STRING));
}

/** Three read actions use the same matcher. No data writes or full-set PHP materialization. */
function contact_sql_search_reply(array $plan,array $rows): array
{
    if ($plan['kind']==='search-count') {
        return [200,json_encode(['ok'=>true,'total'=>(int) $rows[0]['total']],JSON_THROW_ON_ERROR)];
    }
    if ($plan['kind']==='search-select') {
        $more=count($rows)>$plan['limit'];
        if ($more) array_pop($rows);
        $ids=array_map(static fn(array $r): string => (string) $r['ordinal'],$rows);
        return [200,json_encode(['ok'=>true,'ordinals'=>$ids,'nextCursor'=>$more ? $ids[count($ids)-1] : null],JSON_THROW_ON_ERROR)];
    }
    return contact_sql_read_result(['kind'=>'page','limit'=>$plan['limit']],$rows);
}
