<?php
declare(strict_types=1);
require __DIR__.'/../api/contact_sql_screen.php';
function screen_assert(bool $ok,string $label): void {if (!$ok) throw new RuntimeException($label);}
$meta=['contactFields'=>[['id'=>'customFlag','type'=>'boolean'],['id'=>'deletedField','type'=>'text']],'deletedContactFields'=>['deletedField'],
    'calendarEvents'=>[['contactIds'=>['FAKE_A','FAKE_B']]]];
$plan=contact_screen_plan(['q'=>'fictif','keywordIds'=>['art','education'],'keywordMode'=>'AND','keywordExcludeIds'=>['deces'],
    'rules'=>[['field'=>'firstName','op'=>'starts_with','value'=>'elo'],['field'=>'customFlag','op'=>'contains','value'=>'true']],
    'fieldJoinMode'=>'OR','activityKind'=>'calendar','selectedOrdinals'=>['3','5'],'sortBy'=>'city','sortOrder'=>'desc'],$meta);
screen_assert(str_contains($plan['from'],'c.retired=0'),'Retired rows');
screen_assert(str_contains($plan['from'],'s.deceased=0'),'Deceased rows');
screen_assert(substr_count($plan['from'],'?')===count($plan['args']),'Placeholder count');
screen_assert(in_array('elo%',$plan['args'],true),'Prefix escape');
screen_assert(str_contains($plan['order'],'DESC'),'Sorting');
screen_assert(contact_screen_like('A_%!')==='A!_!%!!','LIKE escape');
screen_assert(contact_screen_slug(' A_B ')==='a-b','Slug');
foreach (['deletedField','id','name"'] as $field) {
    $rejected=false;
    try {contact_screen_plan(['rules'=>[['field'=>$field,'op'=>'contains','value'=>'a']]],$meta);}
    catch (InvalidArgumentException $e) {$rejected=true;}
    screen_assert($rejected,'Unsafe field not rejected');
}
screen_assert(contact_screen_activity($meta,'calendar')===['FAKE_A','FAKE_B'],'Activity');
echo "Contact SQL plan tests OK\n";

$listMeta=$meta+['savedContactSearches'=>[
 ['id'=>'manual','listType'=>'manual','includeIds'=>['FAKE_A']],
 ['id'=>'dynamic','filters'=>['q'=>'alpha','includeDeceased'=>'1']],
 ['id'=>'hybrid','listType'=>'hybrid','baseId'=>'dynamic','includeIds'=>['FAKE_B'],'excludeIds'=>['FAKE_C']],
 ['id'=>'merge','sourceIds'=>['manual','hybrid'],'mergeMode'=>'EXCEPT'],
 ['id'=>'cycle','sourceIds'=>['cycle']]
]];
$p=contact_screen_plan(['savedListId'=>'merge','includeDeceased'=>true],$listMeta);
screen_assert(substr_count($p['from'],'?')===count($p['args']),'Saved list arguments');
screen_assert(str_contains($p['from'],'AND NOT'),'Saved list exclusion');
$rejected=false;
try {contact_screen_plan(['savedListId'=>'cycle'],$listMeta);} catch (InvalidArgumentException $e) {$rejected=true;}
screen_assert($rejected,'Saved list cycle');
echo "Saved list SQL plan tests OK\n";

foreach (['firstName','lastName','usageName','birthName'] as $field) {
    foreach (['contains','not_contains','equals','not_equals','starts_with'] as $op) {
        $args=[];$predicate=contact_screen_rule($field,'text',$op,'marie',$args);
        screen_assert(!str_contains($predicate,'JSON_TABLE'),'Scalar identity rule avoids JSON_TABLE');
        screen_assert(count($args)===1 && substr_count($predicate,'?')===1,'Scalar binding');
    }
}
