<?php
declare(strict_types=1);
/*
 * Mass operations of the SQL contact screen, on fictitious data only.
 * Without CONTACT_BULK_TEST_DB_HOST: pure PHP rules only.
 * With it (CI MariaDB service or a disposable local server): full schema, projection,
 * index, metadata and every bulk route, in a database named bulktest_migration that the
 * test drops and recreates. Never point these variables at a real server.
 */
define('SITE_SQL_CONTACT_SCREEN', true);
define('SITE_SQL_ADMIN_COMPACT', true);
define('DB_NAME', 'bulktest_migration');
function can_administer(array $user): bool {return in_array($user['role'] ?? '', ['admin', 'founder', 'super-admin'], true);}
function can_collaborate(array $user): bool {return true;}
require __DIR__.'/../api/contact_sql_bulk.php';
require_once __DIR__.'/load_contact_keyword_index.php';

function bulk_assert(bool $ok, string $label): void {if (!$ok) throw new RuntimeException('Échec : '.$label);}
function bulk_throws(callable $fn, string $class, string $label): void
{
    try {$fn();} catch (Throwable $e) {
        bulk_assert($e instanceof $class, $label.' ('.get_class($e).': '.$e->getMessage().')');
        return;
    }
    throw new RuntimeException('Échec : '.$label.' (aucune exception)');
}

// ---- Pure rules -------------------------------------------------------------------------
bulk_assert(contact_bulk_keyword_values(['keywords' => 'Sport; Culture', 'tags' => [['label' => '', 'name' => 'Bénévole'], ' x ']]) === ['Sport', 'Culture', 'Bénévole', 'x'], 'Valeurs de mots-clés');
bulk_assert(contact_bulk_next_keywords(['keywords' => ['Sport', 'sport']], [], []) === null, 'Aucun changement si rien à faire');
bulk_assert(contact_bulk_next_keywords(['keywords' => ['Sport']], ['benevole' => 'Bénévole'], []) === ['Sport', 'Bénévole'], 'Ajout');
bulk_assert(contact_bulk_next_keywords(['keywords' => ['Sport', 'Culture']], [], ['sport' => 'sport']) === ['Culture'], 'Retrait');
bulk_assert(contact_bulk_next_keywords(['keywords' => ['Sport']], ['deces' => 'Décès'], []) === ['décès'], 'Décès exclusif');
bulk_assert(contact_bulk_next_keywords(['keywords' => ['décès']], [], ['deces' => 'décès']) === [], 'Retrait du décès');
$state = json_decode('{"calendarEvents":[{"id":"E","contactIds":["A","B"],"contactId":"A","attendanceByDate":{"2026-01-01":[{"contactId":"A"},{"contactId":"B"}]},"extra":{}}],
  "campaignEvents":[{"id":"K","participants":[{"contactId":"A"}]}],"savedContactSearches":[{"id":"L","includeIds":["A"],"excludeIds":["B"],"filters":{}}],
  "teamTasks":[{"id":"T","linkedContactId":"A"}],"permanenceRequests":[{"id":"P","contactId":"B"}],
  "deathCases":[{"id":"D","deceasedId":"A","relatives":[{"contactId":"A"},{"contactId":"B"}]}],
  "institutions":[{"id":"I","mayorContactId":"A","legacyContactId":"B","deputyContactIds":["A","B"]}]}', false);
bulk_assert(contact_bulk_clear_references($state, ['A' => true]) === 10, 'Nombre de liens retirés');
$encoded = json_encode($state);
bulk_assert(!str_contains($encoded, '"A"'), 'Liens retirés partout');
bulk_assert(str_contains($encoded, '"extra":{}') && str_contains($encoded, '"filters":{}'), 'Objets vides conservés');
$refs = [];
contact_bulk_scalars(json_decode('{"a":{"B":["x",12]},"long":"'.str_repeat('z', 800).'"}', false), $refs);
bulk_assert(isset($refs['a'], $refs['B'], $refs['x'], $refs['12'], $refs['long']) && count($refs) === 5, 'Inventaire des références');
echo "Contact SQL bulk rules OK\n";

// Identity keys: expected values produced by bulkKey in bulk-contact-update.js.
require __DIR__.'/../api/contact_sql_excel.php';
require __DIR__.'/../api/contact_sql_mail.php';
require __DIR__.'/../api/contact_sql_institutions.php';
require __DIR__.'/../api/contact_sql_letters.php';
require __DIR__.'/../api/contact_sql_terrain.php';
foreach ([
    ["DUPONT", "Jean", "Lure", "city", "[\"dupont\",\"jean\",\"lure\"]"],
    ["D'ARTAGNAN-Été", "  Jean-Pierre  Marie", "Saint-Étienne", "city", "[\"d artagnan ete\",\"jean pierre\",\"saint etienne\"]"],
    ["Œuvre", "Ægir", "L’Haÿ-les-Roses", "city", "[\"uvre\",\"gir\",\"l hay les roses\"]"],
    ["İnce", "Zoé;Anne", "Paris 15e", "city", "[\"ince\",\"zoe\",\"paris 15e\"]"],
    ["Müller", "Jean Paul", "45123", "birth", "[\"muller\",\"jean\",\"2023-07-16\"]"],
    ["Müller", "Jean", "03/07/1980", "birth", "[\"muller\",\"jean\",\"1980-07-03\"]"],
    ["Müller", "Jean", "1980-7-3T00:00", "birth", "[\"muller\",\"jean\",\"1980-07-03\"]"],
    ["Müller", "Jean", 29405, "birth", "[\"muller\",\"jean\",\"1980-07-03\"]"],
    ["0", "0", "0", "city", "[\"0\",\"0\",\"0\"]"],
    ["", "Jean", "Lure", "city", ""],
    ["Ｆｕｌｌ", "ｗｉｄｔｈ", "Ｌｕｒｅ", "city", ""]
] as [$name, $first, $third, $mode, $expected]) {
    bulk_assert(contact_excel_key($name, $first, $third, $mode) === $expected, 'Clé d’identité '.$name.' / '.$third);
}
bulk_assert(contact_excel_contact_keys(['lastName' => 'Martin', 'usageName' => 'MARTIN', 'birthName' => 'Durand', 'firstName' => 'Léa Anne', 'city' => 'Lure'], 'city')
    === ['["martin","lea","lure"]', '["durand","lea","lure"]'], 'Clés de la fiche (nom, usage, naissance)');
bulk_assert(contact_excel_contact_keys(['lastName' => 'Martin', 'firstName' => 'Léa', 'birthDate' => '1980-07-03'], 'birth') === ['["martin","lea","1980-07-03"]'], 'Clé par date de naissance');
bulk_assert(contact_inst_evidence(['organization' => 'Mairie de Lure', 'email' => 'accueil.mairie@lure.fr', 'firstName' => 'Jean', 'lastName' => 'Dupont']) === ['organisation mairie', 'courriel mairie'], 'Indices institutionnels');
bulk_assert(contact_inst_evidence(['lastName' => 'Hôtel de Ville']) === ['nom institutionnel'] && contact_inst_mayor_tagged(['keywords' => 'Sport; MAIRE']), 'Nom institutionnel et mot-clé maire');
$keys = array_column(contact_excel_all_keys(['firstName' => 'Léa', 'lastName' => 'Nouveau', 'city' => 'Lure (70)', 'institutionId' => 'mairie-lure', 'mandates' => [['institutionId' => 'mairie-x']]]), 1, 0);
bulk_assert(($keys['town'] ?? null) === 'lure' && ($keys['ident'] ?? null) === 'lure|lea nouveau' && ($keys['commune'] ?? null) === 'lure', 'Clés de commune');
$links = array_map(static fn($k) => $k[1], array_filter(contact_excel_all_keys(['institutionId' => 'mairie-lure', 'mandates' => [['institutionId' => 'mairie-x']]]), static fn($k) => $k[0] === 'inst'));
bulk_assert(array_values($links) === ['mairie-lure', 'mairie-x'], 'Clés d’institution');
echo "Contact SQL identity keys OK\n";

$host = getenv('CONTACT_BULK_TEST_DB_HOST');
if (!$host) {echo "MariaDB non configuré : test d'intégration ignoré.\n"; exit(0);}

// ---- Integration on MariaDB ---------------------------------------------------------------
$server = new PDO('mysql:host='.$host.';port='.(getenv('CONTACT_BULK_TEST_DB_PORT') ?: '3306').';charset=utf8mb4',
    getenv('CONTACT_BULK_TEST_DB_USER') ?: 'root', getenv('CONTACT_BULK_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$server->exec('DROP DATABASE IF EXISTS bulktest_migration');
$server->exec('CREATE DATABASE bulktest_migration CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$server->exec('USE bulktest_migration');
$db = $server;
$fixture = [
    'localContacts' => [
        ['id' => 'C1', 'firstName' => 'Jean', 'lastName' => 'DUPONT', 'city' => 'Lure', 'keywords' => ['Sport']],
        ['id' => 'C2', 'firstName' => 'ZoÃ©', 'lastName' => 'MARTIN', 'city' => 'Lure', 'keywords' => ['sport', 'Culture'], 'custom' => new stdClass()],
        ['id' => 'C3', 'firstName' => 'Hélène', 'lastName' => 'PETIT', 'city' => 'Vesoul', 'keywords' => []],
        ['id' => 'C4', 'firstName' => "H\u{FFFD}l\u{FFFD}ne", 'lastName' => 'PETIT', 'city' => 'Vesoul', 'tags' => [['label' => 'Bénévole']]],
        ['id' => 'C5', 'firstName' => 'Paul', 'lastName' => 'DUPONT', 'city' => 'Lure', 'keywords' => ['décès']],
        ['id' => 'DUP', 'firstName' => 'Nina', 'city' => 'Vesoul'],
        ['id' => 'DUP', 'firstName' => 'Agathe', 'city' => 'Vesoul'],
        ['id' => 'INST', 'entityType' => 'institution', 'city' => 'Lure'],
    ],
    'contactFields' => [], 'activityLog' => [], 'contactKeywords' => [['id' => 'sport', 'label' => 'Sport', 'color' => '#000000']],
    'calendarEvents' => [['id' => 'E1', 'contactIds' => ['C1', 'C3'], 'attendanceByDate' => ['2026-01-01' => [['contactId' => 'C1', 'status' => 'registered']]], 'extra' => new stdClass()]],
    'campaignEvents' => [['id' => 'K1', 'participants' => [['contactId' => 'C1', 'status' => 'registered']]]],
    'savedContactSearches' => [['id' => 'L1', 'name' => 'Liste', 'listType' => 'manual', 'includeIds' => ['C1', 'C2'], 'excludeIds' => [], 'filters' => new stdClass()]],
    'teamTasks' => [['id' => 'T1', 'linkedContactId' => 'C1']],
    'deathCases' => [['id' => 'D1', 'deceasedId' => 'C5', 'relatives' => [['contactId' => 'C1']]]],
    'institutions' => [['id' => 'I1', 'mayorContactId' => 'C1', 'deputyContactIds' => ['C1', 'C3']]],
    'permanenceRequests' => [['id' => 'P1', 'contactId' => 'DUP']],
];
$db->exec('CREATE TABLE admin_state (id INT PRIMARY KEY,state_json LONGTEXT NOT NULL,updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)) ENGINE=InnoDB');
$db->prepare('INSERT INTO admin_state (id,state_json) VALUES (1,?)')->execute([json_encode($fixture, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
foreach (['contacts_set_based.sql', 'contacts_write_rehearsal.sql', 'contact_keyword_index.sql', 'admin_metadata_rehearsal.sql'] as $file) {
    $sql = preg_replace('/^--[^\r\n]*$/m', '', (string)file_get_contents(__DIR__.'/'.$file));
    foreach (explode(';', $sql) as $statement) {
        if (trim($statement) === '') continue;
        $q = $db->query($statement);
        if ($q->columnCount()) $q->fetchAll();
        $q->closeCursor();
    }
}
$tsv = tempnam(sys_get_temp_dir(), 'bulk');
$out = fopen($tsv, 'wb');
foreach ($db->query('SELECT ordinal,HEX(payload) AS h FROM migration_contacts_v1 ORDER BY ordinal') as $row) fwrite($out, $row['ordinal']."\t".$row['h']."\n");
fclose($out);
$projection = tempnam(sys_get_temp_dir(), 'bulk');
exec('node '.escapeshellarg(__DIR__.'/contact_keyword_projection.cjs').' '.escapeshellarg($tsv).' > '.escapeshellarg($projection), $ignored, $status);
bulk_assert($status === 0, 'Projection');
contact_index_load($db, fopen($projection, 'rb'));
unlink($tsv); unlink($projection);
sql_admin_load_compact($db);

// Check projection parity on the existing fictitious fixture, before and after DDL.
$searchFilters=['rules'=>[['field'=>'firstName','op'=>'contains','value'=>'helene']],'perPage'=>2];
$searchMeta=contact_screen_state($db)['state'];
$oldPage=contact_screen_page($db,$searchFilters,$searchMeta);
foreach (explode(';',preg_replace('/^--[^\\r\\n]*$/m','',file_get_contents(__DIR__.'/contact_search_performance.sql'))) as $statement) {
    if (trim($statement)==='') continue;
    $q=$db->query($statement); if ($q->columnCount()) $q->fetchAll(); $q->closeCursor();
}
$newPage=contact_screen_page($db,$searchFilters,$searchMeta);
bulk_assert($newPage['performance']['projection']===true,'Projection active');
unset($oldPage['performance'],$newPage['performance']);
bulk_assert(json_encode($oldPage,JSON_THROW_ON_ERROR)===json_encode($newPage,JSON_THROW_ON_ERROR),'Parité recherche projetée');
$cases=[
    [],['includeDeceased'=>true],['rules'=>[['field'=>'firstName','value'=>'helene']]],
    ['rules'=>[['field'=>'firstName','op'=>'not_contains','value'=>'jean']]],
    ['rules'=>[['field'=>'lastName','op'=>'starts_with','value'=>'pet']]],
    ['rules'=>[['field'=>'city','value'=>'lure']]],
    ['rules'=>[['field'=>'city','op'=>'not_equals','value'=>'lure']]],
    ['rules'=>[['field'=>'firstName','value'=>'jean'],['field'=>'city','value'=>'vesoul']],'fieldJoinMode'=>'OR'],
    ['keywordIds'=>['sport']],['sortBy'=>'lastName','sortOrder'=>'desc'],['page'=>2,'perPage'=>2],
    ['savedListId'=>'L1','includeDeceased'=>true],['q'=>'jean']
];
$beforeFast=[];
foreach ($cases as $filters) {
    $p=contact_screen_page($db,$filters,$searchMeta);unset($p['performance']);
    $beforeFast[]=json_encode($p,JSON_THROW_ON_ERROR);
}
foreach (explode(';',preg_replace('/^--[^\\r\\n]*$/m','',file_get_contents(__DIR__.'/contact_search_lightweight.sql'))) as $statement) {
    if (trim($statement)==='') continue;
    $q=$db->query($statement); if ($q->columnCount()) $q->fetchAll(); $q->closeCursor();
}
bulk_assert(contact_screen_light_ready($db),'Projection légère activée');
foreach ($cases as $i=>$filters) {
    $p=contact_screen_page($db,$filters,$searchMeta);
    bulk_assert($p['performance']['lightweight']===contact_screen_light_eligible($filters,$searchMeta),'Choix du moteur '.$i);
    unset($p['performance']);
    bulk_assert($beforeFast[$i]===json_encode($p,JSON_THROW_ON_ERROR),'Parité moteur léger '.$i);
}
$db->beginTransaction();
$db->exec("UPDATE migration_contacts_work_v1 SET payload=JSON_SET(payload,'$.firstName','Anne-Marie') WHERE ordinal=1");
$p=contact_screen_page($db,['rules'=>[['field'=>'firstName','value'=>'marie']]],$searchMeta);
bulk_assert($p['total']===1 && $p['rows'][0]['ordinal']==='1','Prénom composé et synchronisation');
$db->exec('UPDATE migration_contact_search_v1 SET deceased=1 WHERE ordinal=1');
bulk_assert(contact_screen_page($db,['rules'=>[['field'=>'firstName','value'=>'marie']]],$searchMeta)['total']===0,'Décès synchronisé');
bulk_assert(contact_screen_page($db,['rules'=>[['field'=>'firstName','value'=>'marie']],'includeDeceased'=>true],$searchMeta)['total']===1,'Décès inclus');
$db->exec('UPDATE migration_contact_search_v1 SET deceased=0,institution=1 WHERE ordinal=1');
bulk_assert(contact_screen_page($db,['rules'=>[['field'=>'firstName','value'=>'marie']],'includeDeceased'=>true],$searchMeta)['total']===0,'Institution synchronisée');
$db->exec('UPDATE migration_contact_search_v1 SET institution=0 WHERE ordinal=1');
$db->exec('UPDATE migration_contacts_work_v1 SET retired=1 WHERE ordinal=1');
bulk_assert(contact_screen_page($db,['rules'=>[['field'=>'firstName','value'=>'marie']]],$searchMeta)['total']===0,'Retrait synchronisé');
$db->rollBack();
bulk_assert(contact_screen_page($db,['rules'=>[['field'=>'firstName','value'=>'jean']]],$searchMeta)['total']===1,'Rollback de la projection');
echo "Contact SQL lightweight search parity OK\n";



$admin = ['id' => 1, 'role' => 'admin', 'login' => 'admin', 'first_name' => 'Fictif', 'last_name' => 'ADMIN'];
$moderator = ['id' => 2, 'role' => 'moderator', 'login' => 'mod'];
$receipt = static fn(): string => bin2hex(random_bytes(16));
$payload = static fn(int $o): array => json_decode((string)$db->query("SELECT payload FROM migration_contacts_work_v1 WHERE ordinal=$o")->fetchColumn(), true);
$revision = static fn(int $o): int => (int)$db->query("SELECT revision FROM migration_contacts_work_v1 WHERE ordinal=$o")->fetchColumn();
$meta = static fn(): array => json_decode((string)$db->query('SELECT state_json FROM migration_admin_metadata_v1 WHERE id=1')->fetchColumn(), true);
$keywords = static fn(int $o): array => $db->query("SELECT CONVERT(keyword_id USING utf8mb4) FROM migration_contact_keyword_v1 WHERE ordinal=$o ORDER BY keyword_id")->fetchAll(PDO::FETCH_COLUMN);
$snapshot = (string)$db->query('SELECT SHA2(GROUP_CONCAT(payload ORDER BY ordinal),256) FROM migration_contacts_v1')->fetchColumn();
$source = (string)$db->query('SELECT SHA2(state_json,256) FROM admin_state')->fetchColumn();

// Encoding repair: paginated scan, candidates, verified apply, replay, stale value.
$scan = contact_bulk_dispatch($db, ['action' => 'repair-scan', 'fields' => ['firstName', 'lastName', 'city'], 'after' => '0'], $admin);
bulk_assert($scan['total'] === 7 && $scan['next'] === null && count($scan['issues']) === 2, 'Diagnostic encodage');
bulk_throws(fn() => contact_bulk_dispatch($db, ['action' => 'repair-scan', 'fields' => ['email'], 'after' => '0'], $admin), InvalidArgumentException::class, 'Champ protégé');
bulk_throws(fn() => contact_bulk_dispatch($db, ['action' => 'repair-scan', 'fields' => ['firstName'], 'after' => '0'], $moderator), ContactSqlProtected::class, 'Réparation réservée');
$candidates = contact_bulk_dispatch($db, ['action' => 'repair-candidates', 'items' => [['field' => 'firstName', 'value' => "H\u{FFFD}l\u{FFFD}ne"]]], $admin);
bulk_assert(in_array('Hélène', $candidates['candidates']['firstName'], true), 'Suggestion par motif');
$fix = ['action' => 'repair-apply', 'receipt' => $receipt(), 'changes' => [['ordinal' => '2', 'field' => 'firstName', 'from' => 'ZoÃ©', 'to' => 'Zoé'], ['ordinal' => '4', 'field' => 'firstName', 'from' => "H\u{FFFD}l\u{FFFD}ne", 'to' => 'Hélène']]];
$result = contact_bulk_dispatch($db, $fix, $admin);
bulk_assert($result['repaired'] === 2 && $payload(2)['firstName'] === 'Zoé' && $payload(4)['firstName'] === 'Hélène' && $revision(2) === 2, 'Corrections enregistrées');
bulk_assert($payload(2)['custom'] === [] && (string)$db->query("SELECT JSON_TYPE(JSON_EXTRACT(payload,'$.custom')) FROM migration_contacts_work_v1 WHERE ordinal=2")->fetchColumn() === 'OBJECT', 'Objet vide conservé dans la fiche');
bulk_assert((string)$db->query('SELECT first_name FROM migration_contacts_work_v1 WHERE ordinal=2')->fetchColumn() === 'Zoé', 'Colonne prénom');
bulk_assert((int)$db->query("SELECT COUNT(*) FROM migration_contacts_journal_v1 WHERE ordinal IN (2,4) AND after_payload_sha256<>REPEAT('0',64)")->fetchColumn() === 2, 'Journal des corrections');
bulk_assert(contact_bulk_dispatch($db, $fix, $admin)['replayed'] === true && $revision(2) === 2, 'Reçu rejoué sans double écriture');
bulk_throws(fn() => contact_bulk_dispatch($db, ['action' => 'repair-apply', 'receipt' => $receipt(), 'changes' => [['ordinal' => '2', 'field' => 'firstName', 'from' => 'ZoÃ©', 'to' => 'Zoe']]], $admin), ContactSqlRevisionConflict::class, 'Valeur périmée refusée');
bulk_throws(fn() => contact_bulk_dispatch($db, ['action' => 'repair-apply', 'receipt' => $receipt(), 'changes' => [['ordinal' => '3', 'field' => 'firstName', 'from' => 'Hélène', 'to' => 'HÃ©lÃ¨ne']]], $admin), ContactSqlProtected::class, 'Correction encore corrompue refusée');

// Keywords: dry run, perimeter check, commit, index and registry.
$lure = ['filters' => ['includeDeceased' => false, 'rules' => [['field' => 'city', 'op' => 'equals', 'value' => 'lure']]]];
$dry = contact_bulk_dispatch($db, ['action' => 'bulk-keywords', 'dryRun' => true, 'scope' => $lure, 'add' => ['Bénévole'], 'remove' => []], $moderator);
bulk_assert($dry['targets'] === 2 && $dry['changed'] === 2 && count($dry['samples']) === 2, 'Prévisualisation des mots-clés');
bulk_throws(fn() => contact_bulk_dispatch($db, ['action' => 'bulk-keywords', 'receipt' => $receipt(), 'scope' => $lure + ['expected' => 3], 'add' => ['Bénévole'], 'remove' => []], $moderator), ContactSqlRevisionConflict::class, 'Périmètre modifié refusé');
$done = contact_bulk_dispatch($db, ['action' => 'bulk-keywords', 'receipt' => $receipt(), 'scope' => $lure + ['expected' => 2], 'add' => ['Bénévole'], 'remove' => ['sport']], $moderator);
bulk_assert($done['changed'] === 2, 'Mots-clés enregistrés');
bulk_assert($payload(1)['keywords'] === ['Bénévole'] && $payload(1)['tags'] === ['Bénévole'] && $payload(2)['keywords'] === ['Culture', 'Bénévole'], 'Mots-clés dans les fiches');
bulk_assert($keywords(1) === ['benevole'] && $keywords(2) === ['benevole', 'culture'] && $payload(5)['keywords'] === ['décès'], 'Index et fiche décédée hors périmètre');
bulk_assert(in_array('benevole', array_column($meta()['contactKeywords'], 'id'), true), 'Registre des mots-clés');
contact_bulk_dispatch($db, ['action' => 'bulk-keywords', 'receipt' => $receipt(), 'scope' => ['ordinals' => ['3'], 'expected' => 1], 'add' => ['décès'], 'remove' => []], $admin);
bulk_assert($keywords(3) === ['deces'] && (int)$db->query('SELECT deceased FROM migration_contact_search_v1 WHERE ordinal=3')->fetchColumn() === 1, 'Statut décès indexé');
contact_bulk_dispatch($db, ['action' => 'bulk-keywords', 'receipt' => $receipt(), 'scope' => ['ordinals' => ['3'], 'expected' => 1], 'add' => [], 'remove' => ['décès']], $admin);
bulk_assert($keywords(3) === [] && (int)$db->query('SELECT deceased FROM migration_contact_search_v1 WHERE ordinal=3')->fetchColumn() === 0, 'Retrait du décès indexé');

// Manual list from a selection containing an ambiguous historical identifier.
// Each record normally owns its canonical alias; strip it from ordinal 6 so only the shared "DUP" remains.
$db->exec("DELETE FROM migration_contact_alias_v1 WHERE ordinal=6 AND alias_id<>'DUP'");
$list = ['action' => 'bulk-list', 'receipt' => $receipt(), 'name' => 'Sélection', 'scope' => ['ordinals' => ['1', '6'], 'expected' => 2]];
$ask = contact_bulk_dispatch($db, $list, $moderator);
bulk_assert($ask['created'] === false && $ask['skipped'] === 1, 'Confirmation des fiches sans identifiant unique');
$created = contact_bulk_dispatch($db, ['allowPartial' => true, 'receipt' => $receipt()] + $list, $moderator);
$first = $meta()['savedContactSearches'][0];
bulk_assert($created['created'] === true && $first['id'] === $created['id'] && $first['includeIds'] === ['C1'] && $first['listType'] === 'manual', 'Liste manuelle');

// Retirement with references.
bulk_throws(fn() => contact_bulk_dispatch($db, ['action' => 'bulk-retire', 'receipt' => $receipt(), 'scope' => ['ordinals' => ['1'], 'expected' => 1]], $moderator), ContactSqlProtected::class, 'Suppression réservée');
bulk_throws(fn() => contact_bulk_dispatch($db, ['action' => 'bulk-retire', 'receipt' => $receipt(), 'scope' => ['ordinals' => ['6'], 'expected' => 1]], $admin), ContactSqlProtected::class, 'Lien partagé par un doublon refusé');
bulk_throws(fn() => contact_bulk_dispatch($db, ['action' => 'bulk-retire', 'receipt' => $receipt(), 'scope' => ['ordinals' => ['8'], 'expected' => 1]], $admin), ContactSqlRevisionConflict::class, 'Institution exclue');
$retired = contact_bulk_dispatch($db, ['action' => 'bulk-retire', 'receipt' => $receipt(), 'scope' => ['ordinals' => ['1', '3'], 'expected' => 2]], $admin);
bulk_assert($retired['retired'] === 2 && (int)$db->query('SELECT SUM(retired) FROM migration_contacts_work_v1 WHERE ordinal IN (1,3)')->fetchColumn() === 2, 'Fiches retirées');
$after = $meta();
bulk_assert($after['calendarEvents'][0]['contactIds'] === [] && $after['calendarEvents'][0]['attendanceByDate']['2026-01-01'] === [], 'Agenda nettoyé');
bulk_assert($after['campaignEvents'][0]['participants'] === [] && $after['teamTasks'][0]['linkedContactId'] === '' && $after['deathCases'][0]['relatives'] === [], 'Campagne, tâches et dossiers nettoyés');
bulk_assert($after['institutions'][0]['mayorContactId'] === '' && $after['institutions'][0]['deputyContactIds'] === [], 'Institutions nettoyées');
bulk_assert(!in_array('C1', $after['savedContactSearches'][1]['includeIds'], true) && $after['permanenceRequests'][0]['contactId'] === 'DUP', 'Listes nettoyées, autres liens intacts');
bulk_assert((string)$db->query("SELECT JSON_TYPE(JSON_EXTRACT(state_json,'$.calendarEvents[0].extra')) FROM migration_admin_metadata_v1")->fetchColumn() === 'OBJECT', 'Objet vide des métadonnées conservé');
bulk_assert(count($after['activityLog']) >= 6, 'Activité journalisée');
bulk_throws(fn() => contact_bulk_dispatch($db, ['action' => 'bulk-retire', 'receipt' => $receipt(), 'scope' => ['ordinals' => ['1'], 'expected' => 1]], $admin), ContactSqlRevisionConflict::class, 'Fiche déjà retirée');

// Excel update: identity index, server matching, verified batches.
do {$step = contact_bulk_dispatch($db, ['action' => 'bulk-identity'], $moderator);} while ($step['remaining'] > 0);
bulk_assert((int)$db->query('SELECT COUNT(*) FROM migration_contact_identity_state_v2')->fetchColumn() === 8, 'Index d’identité préparé');
$key = static fn(string $n, string $f, string $c): string => contact_excel_key($n, $f, $c, 'city');
$all = ['filters' => ['includeDeceased' => true]];
$match = static fn(array $keys, array $scope) => contact_bulk_dispatch($db, ['action' => 'bulk-match', 'mode' => 'city', 'keys' => $keys, 'fields' => ['email'], 'scope' => $scope], $moderator);
$found = $match([$key('MARTIN', 'Zoé', 'Lure'), $key('Dupont', 'Paul', 'LURE'), $key('DUPONT', 'Jean', 'Lure'), $key('NOUVEAU', 'Léa', 'Lure')], $all);
$pairs = array_map(static fn($m) => $m['key'].'='.$m['ordinal'], $found['matches']);
sort($pairs);
bulk_assert($pairs === [$key('Dupont', 'Paul', 'LURE').'=5', $key('MARTIN', 'Zoé', 'Lure').'=2'], 'Rapprochement exact, fiche retirée ignorée');
bulk_assert($found['scopeCount'] === 5 && count($found['contacts']) === 2 && $found['contacts'][0]['inScope'] === true, 'Périmètre complet');
bulk_assert(!property_exists($found['contacts'][0]['contact'], 'custom'), 'Seuls les champs utiles sont renvoyés');
$scoped = $match([$key('DUPONT', 'Paul', 'Lure')], $lure);
bulk_assert($scoped['contacts'][0]['inScope'] === false, 'Fiche hors périmètre signalée');
$r2 = $revision(2);
$batch = ['action' => 'bulk-update', 'mode' => 'city', 'receipt' => $receipt(),
    'items' => [['ordinal' => '2', 'revision' => (string)$r2, 'changes' => ['email' => 'zoe@example.test', 'lastName' => 'MARTIN-DURAND', 'keywords' => ['Culture', 'Bénévole', 'Import'], 'tags' => ['ignoré']]]],
    'creates' => [['row' => 4, 'fields' => ['firstName' => 'Léa', 'lastName' => 'NOUVEAU', 'city' => 'Lure', 'keywords' => ['Import']]]]];
$applied = contact_bulk_dispatch($db, $batch, $moderator);
bulk_assert($applied['updated'] === 1 && $applied['created'] === 1, 'Lot enregistré');
$p2 = $payload(2);
bulk_assert($p2['email'] === 'zoe@example.test' && $p2['lastName'] === 'MARTIN-DURAND' && $p2['tags'] === ['Culture', 'Bénévole', 'Import'] && $revision(2) === $r2 + 1, 'Fiche mise à jour');
bulk_assert($keywords(2) === ['benevole', 'culture', 'import'] && (string)$db->query('SELECT last_name FROM migration_contacts_work_v1 WHERE ordinal=2')->fetchColumn() === 'MARTIN-DURAND', 'Index et colonnes à jour');
$new = (int)$db->query("SELECT ordinal FROM migration_contacts_work_v1 WHERE contact_id LIKE 'SQL\\_%'")->fetchColumn();
$pn = $payload($new);
bulk_assert($new > 8 && $pn['usageName'] === 'NOUVEAU' && $pn['category'] === 'autre' && $pn['keywords'] === ['Import'] && $keywords($new) === ['import'], 'Fiche créée');
bulk_assert((int)$db->query("SELECT COUNT(*) FROM migration_contact_alias_v1 WHERE ordinal=$new")->fetchColumn() === 1, 'Alias de la fiche créée');
bulk_assert(in_array('import', array_column($meta()['contactKeywords'], 'id'), true), 'Mot-clé importé enregistré');
bulk_assert((int)$db->query("SELECT COUNT(*) FROM migration_contacts_journal_v1 WHERE ordinal=2 AND before_revision=$r2 AND after_payload_sha256<>REPEAT('0',64)")->fetchColumn() === 1, 'Journal de la mise à jour');
$again = $match([$key('MARTIN', 'Zoé', 'Lure'), $key('MARTIN-DURAND', 'Zoé', 'Lure'), $key('Nouveau', 'Léa', 'Lure')], $all);
$pairs = array_map(static fn($m) => $m['key'].'='.$m['ordinal'], $again['matches']);
sort($pairs);
$expectedPairs = [$key('MARTIN-DURAND', 'Zoé', 'Lure').'=2', $key('Nouveau', 'Léa', 'Lure').'='.$new];
sort($expectedPairs);
bulk_assert($pairs === $expectedPairs, 'Index d’identité suivi après écriture');
bulk_assert(contact_bulk_dispatch($db, $batch, $moderator)['replayed'] === true && $revision(2) === $r2 + 1, 'Lot rejoué sans double écriture');
bulk_throws(fn() => contact_bulk_dispatch($db, ['receipt' => $receipt(), 'creates' => []] + $batch, $moderator), ContactSqlRevisionConflict::class, 'Révision périmée refusée');
bulk_throws(fn() => contact_bulk_dispatch($db, ['receipt' => $receipt(), 'items' => []] + $batch, $moderator), ContactSqlRevisionConflict::class, 'Homonyme créé entre-temps refusé');
bulk_throws(fn() => contact_bulk_dispatch($db, ['action' => 'bulk-update', 'mode' => 'city', 'receipt' => $receipt(), 'items' => [['ordinal' => '4', 'revision' => (string)$revision(4), 'changes' => ['id' => 'X']]]], $moderator), ContactSqlProtected::class, 'Champ protégé refusé');
bulk_throws(fn() => contact_bulk_dispatch($db, ['action' => 'bulk-update', 'mode' => 'city', 'receipt' => $receipt(), 'items' => [['ordinal' => '2', 'revision' => (string)$revision(2), 'changes' => ['email' => 'x@example.test']]],
    'creates' => [['fields' => ['firstName' => 'Paul', 'lastName' => 'DUPONT', 'city' => 'Lure']]]], $moderator), ContactSqlRevisionConflict::class, 'Lot entier annulé');
bulk_assert($payload(2)['email'] === 'zoe@example.test', 'Aucune écriture partielle');
// A writer that ignores the identity index: the next lookup recomputes the stale entry.
$db->exec("UPDATE migration_contacts_work_v1 SET payload=JSON_SET(payload,'$.city','Gray'),revision=revision+1 WHERE ordinal=4");
$moved = $match([$key('PETIT', 'Hélène', 'Gray'), $key('PETIT', 'Hélène', 'Vesoul')], $all);
bulk_assert(array_column($moved['matches'], 'ordinal') === ['4'] && $moved['matches'][0]['key'] === $key('PETIT', 'Hélène', 'Gray'), 'Index périmé recalculé');

// Mail campaign recipients from an exact SQL list.
$db->exec("UPDATE migration_contacts_work_v1 SET payload=JSON_SET(payload,'$.email','zoe@example.test','$.emailCampaignStatus','oui') WHERE ordinal=2");
$db->exec("UPDATE migration_contacts_work_v1 SET payload=JSON_SET(payload,'$.email','ZOE@example.test','$.emailCampaignStatus','Opt-in') WHERE ordinal=4");
$db->exec("UPDATE migration_contacts_work_v1 SET payload=JSON_SET(payload,'$.email','paul@example.test','$.emailCampaignStatus','oui') WHERE ordinal=5");
$db->exec("UPDATE migration_contacts_work_v1 SET payload=JSON_SET(payload,'$.email','nina@example.test','$.emailCampaignStatus','non') WHERE ordinal=6");
$db->exec("UPDATE migration_admin_metadata_v1 SET state_json=JSON_ARRAY_APPEND(state_json,'$.savedContactSearches',JSON_EXTRACT('{\"id\":\"M1\",\"name\":\"Mail\",\"listType\":\"manual\",\"includeIds\":[\"C2\",\"C4\",\"C5\",\"C1\"],\"excludeIds\":[],\"filters\":{}}','$')) WHERE id=1");
$optedIn = static fn(array $c): bool => in_array(strtolower((string)($c['emailCampaignStatus'] ?? '')), ['oui', 'opt-in'], true);
$mail = contact_mail_recipients($db, $meta(), 'M1', [], $optedIn);
bulk_assert($mail['members'] === 2 && array_column($mail['recipients'], 'email') === ['zoe@example.test'] && $mail['recipients'][0]['firstName'] === 'Zoé', 'Destinataires : doublon, décès et fiche retirée exclus');
bulk_assert(contact_mail_recipients($db, $meta(), 'M1', ['zoe@example.test' => true], $optedIn)['recipients'] === [], 'Désinscription respectée');
bulk_throws(fn() => contact_mail_recipients($db, $meta(), 'absente', [], $optedIn), InvalidArgumentException::class, 'Liste inconnue refusée');

// Excel exports and frozen lists: members by pages, only the requested fields.
$page = contact_bulk_dispatch($db, ['action' => 'bulk-rows', 'id' => 'M1', 'fields' => ['email'], 'after' => '0'], $moderator);
bulk_assert($page['total'] === 3 && $page['next'] === null && array_column($page['rows'], 'ordinal') === ['2', '4', '5'], 'Membres exportés, décédé compris');
bulk_assert($page['rows'][0]['contact']->email === 'zoe@example.test' && $page['rows'][0]['contact']->id === 'C2' && !property_exists($page['rows'][0]['contact'], 'keywords'), 'Seuls les champs demandés');
$count = contact_bulk_dispatch($db, ['action' => 'bulk-rows', 'id' => 'M1', 'fields' => ['id'], 'after' => '0', 'countOnly' => true], $moderator);
bulk_assert($count['total'] === 3 && !isset($count['rows']), 'Comptage seul');
bulk_assert(contact_bulk_dispatch($db, ['action' => 'bulk-rows', 'id' => 'M1', 'fields' => ['email'], 'after' => '4'], $moderator)['rows'][0]['ordinal'] === '5', 'Page suivante');
bulk_throws(fn() => contact_bulk_dispatch($db, ['action' => 'bulk-rows', 'id' => 'M1', 'fields' => ['a-b'], 'after' => '0'], $moderator), InvalidArgumentException::class, 'Champ invalide refusé');
$frozen = contact_bulk_dispatch($db, ['action' => 'bulk-list', 'receipt' => $receipt(), 'name' => 'Mail — figée', 'snapshot' => true, 'scope' => ['filters' => ['savedListId' => 'M1', 'includeDeceased' => true]]], $moderator);
$frozenList = $meta()['savedContactSearches'][0];
bulk_assert($frozen['created'] === true && $frozenList['isSnapshot'] === true && $frozenList['snapshotIds'] === ['C2', 'C4', 'C5'] && !isset($frozenList['listType']), 'Liste figée');
bulk_assert(contact_bulk_dispatch($db, ['action' => 'bulk-rows', 'id' => $frozen['id'], 'fields' => ['email'], 'after' => '0', 'countOnly' => true], $moderator)['total'] === 3, 'Liste figée relue');

// Institutions: directory, mayor change, deputies import, reorganisation.
$inst = static fn(array $input, array $who) => contact_inst_dispatch($db, $input, $who);
$institution = static function(string $id) use ($meta): ?array {foreach ($meta()['institutions'] as $i) if ($i['id'] === $id) return $i; return null;};
$lureItem = ['id' => 'mairie-lure', 'kind' => 'mairie', 'name' => 'Mairie de Lure', 'city' => 'Lure', 'mayorContactId' => '', 'deputyContactIds' => [], 'updatedAt' => 't0'];
$inst(['action' => 'inst-apply', 'kind' => 'directory', 'receipt' => $receipt(), 'institutions' => [['item' => $lureItem, 'base' => null]]], $admin);
bulk_assert($institution('mairie-lure')['name'] === 'Mairie de Lure', 'Mairie créée');
bulk_throws(fn() => $inst(['action' => 'inst-apply', 'kind' => 'directory', 'receipt' => $receipt(), 'institutions' => [['item' => $lureItem, 'base' => null]]], $admin), ContactSqlRevisionConflict::class, 'Création en double refusée');
bulk_throws(fn() => $inst(['action' => 'inst-apply', 'kind' => 'directory', 'receipt' => $receipt(), 'institutions' => [['item' => $lureItem, 'base' => 't0']]], $moderator), ContactSqlProtected::class, 'Annuaire réservé aux administrateurs');
$dir = $inst(['action' => 'inst-directory', 'institutionId' => 'mairie-lure'], $moderator);
bulk_assert(array_map('intval', array_column($dir['contacts'], 'ordinal')) === [2, 5, $new] && $dir['contacts'][0]['contact']->id === 'C2', 'Personnes de la commune');
$r2 = $revision(2);
$mayor = ['action' => 'inst-apply', 'kind' => 'directory', 'receipt' => $receipt(),
    'updates' => [['ordinal' => '2', 'revision' => (string)$r2, 'patch' => ['keywords' => ['Culture', 'Bénévole', 'Import', 'maire'], 'institutionId' => 'mairie-lure', 'entityType' => 'person',
        'mandates' => [['role' => 'maire', 'institutionId' => 'mairie-lure', 'startDate' => '', 'endDate' => '', 'active' => true]]]]],
    'institutions' => [['item' => ['mayorContactId' => 'C2', 'updatedAt' => 't1'] + $lureItem, 'base' => 't0']]];
$inst($mayor, $admin);
bulk_assert($institution('mairie-lure')['mayorContactId'] === 'C2' && $payload(2)['mandates'][0]['active'] === true && in_array('maire', $keywords(2), true), 'Maire changé');
bulk_assert($inst($mayor, $admin)['replayed'] === true && $revision(2) === $r2 + 1, 'Changement rejoué sans double écriture');
bulk_throws(fn() => $inst(['receipt' => $receipt()] + $mayor, $admin), ContactSqlRevisionConflict::class, 'Fiche ou institution périmée refusée');
bulk_throws(fn() => $inst(['action' => 'inst-apply', 'kind' => 'directory', 'receipt' => $receipt(), 'institutions' => [['item' => ['mayorContactId' => 'DUP', 'updatedAt' => 't2'] + $lureItem, 'base' => 't1']]], $admin), ContactSqlProtected::class, 'Référence ambiguë refusée');
bulk_throws(fn() => $inst(['action' => 'inst-apply', 'kind' => 'adjoint', 'receipt' => $receipt(), 'updates' => [['ordinal' => '6', 'revision' => (string)$revision(6), 'patch' => ['entityType' => 'institution']]]], $moderator), ContactSqlProtected::class, 'Transformation réservée à la réorganisation');
$officials = $inst(['action' => 'inst-officials', 'communes' => [['commune' => 'lure', 'names' => ['lea nouveau', 'jean neuf']]]], $moderator);
bulk_assert(array_map('intval', array_column($officials['contacts'], 'ordinal')) === [2, $new], 'Maire actuel et élu nommé retrouvés');
$deputy = ['firstName' => 'Jean', 'lastName' => 'NEUF', 'city' => 'Lure', 'category' => 'elu local', 'keywords' => ['adjoint'], 'entityType' => 'person', 'institutionId' => 'mairie-lure',
    'mandates' => [['role' => 'adjoint', 'institutionId' => 'mairie-lure', 'startDate' => '', 'endDate' => '', 'active' => true]]];
$imported = $inst(['action' => 'inst-apply', 'kind' => 'adjoint', 'receipt' => $receipt(), 'creates' => [['ref' => 'NEUF_JEAN', 'fields' => $deputy]],
    'institutions' => [['item' => ['mayorContactId' => 'C2', 'deputyContactIds' => ['NEUF_JEAN'], 'updatedAt' => 't2'] + $lureItem, 'base' => 't1']]], $moderator);
bulk_assert($imported['ids'] === ['NEUF_JEAN' => 'NEUF_JEAN'] && $institution('mairie-lure')['deputyContactIds'] === ['NEUF_JEAN'], 'Adjoint créé et lié');
$again = $inst(['action' => 'inst-apply', 'kind' => 'adjoint', 'receipt' => $receipt(), 'creates' => [['ref' => 'NEUF_JEAN', 'fields' => ['firstName' => 'Jean', 'lastName' => 'NEUF', 'city' => 'Vesoul']]]], $moderator);
bulk_assert($again['ids'] === ['NEUF_JEAN' => 'NEUF_JEAN_2'], 'Identifiant suffixé comme dans le navigateur');
$linked = $inst(['action' => 'inst-directory', 'institutionId' => 'mairie-lure'], $moderator);
bulk_assert(in_array('NEUF_JEAN', array_map(static fn($r) => $r['contact']->id, $linked['contacts']), true), 'Adjoint visible dans l’annuaire');
$scan = $inst(['action' => 'inst-scan', 'after' => '0'], $admin);
bulk_assert($scan['next'] === null && $scan['people'] >= 7 && in_array('2', array_column($scan['records'], 'ordinal'), true), 'Analyse de réorganisation');
bulk_throws(fn() => $inst(['action' => 'inst-scan', 'after' => '0'], $moderator), ContactSqlProtected::class, 'Analyse réservée');
bulk_throws(fn() => $inst(['action' => 'inst-apply', 'kind' => 'migration', 'receipt' => $receipt(), 'updates' => [['ordinal' => '7', 'revision' => (string)$revision(7),
    'patch' => ['entityType' => 'institution', 'category' => 'institution', 'institutionId' => 'mairie-vesoul', 'keywords' => ['institutionnel']]]],
    'institutions' => [['item' => ['id' => 'mairie-vesoul', 'name' => 'Mairie de Vesoul', 'city' => 'Vesoul', 'mayorContactId' => '', 'deputyContactIds' => [], 'legacyContactId' => 'DUP', 'updatedAt' => 'v0'], 'base' => null]]], $admin), ContactSqlProtected::class, 'Fiche historique ambiguë jamais rattachée');
$migrated = ['action' => 'inst-apply', 'kind' => 'migration', 'receipt' => $receipt(), 'updates' => [['ordinal' => '4', 'revision' => (string)$revision(4),
    'patch' => ['entityType' => 'institution', 'category' => 'institution', 'institutionId' => 'mairie-gray', 'keywords' => ['institutionnel']]]],
    'institutions' => [['item' => ['id' => 'mairie-gray', 'name' => 'Mairie de Gray', 'city' => 'Gray', 'mayorContactId' => '', 'deputyContactIds' => [], 'legacyContactId' => 'C4', 'updatedAt' => 'g0'], 'base' => null]]];
bulk_throws(fn() => $inst($migrated, $moderator), ContactSqlProtected::class, 'Réorganisation réservée');
$inst($migrated, $admin);
bulk_assert((int)$db->query('SELECT institution FROM migration_contact_search_v1 WHERE ordinal=4')->fetchColumn() === 1 && $payload(4)['entityType'] === 'institution' && $institution('mairie-gray')['legacyContactId'] === 'C4', 'Fiche institutionnelle séparée des personnes');

// Letters: generated / response received, with the recipient's note in the same transaction.
$db->prepare("UPDATE migration_admin_metadata_v1 SET state_json=JSON_SET(state_json,'$.deathCases',JSON_EXTRACT(?,'$'),'$.specialLetters',JSON_EXTRACT(?,'$')) WHERE id=1")->execute([
    json_encode([['id' => 'DX', 'deceasedId' => 'C5', 'updatedAt' => 'u0', 'relatives' => [['id' => 'R1', 'contactId' => 'C2', 'relation' => 'fils', 'templateId' => 'T1'], ['id' => 'R2', 'contactId' => 'DUP', 'relation' => 'fille']]]], JSON_THROW_ON_ERROR),
    json_encode([['id' => 'S1', 'contactId' => 'C2', 'title' => 'Invitation', 'updatedAt' => 's0', 'sentAt' => '', 'responseStatus' => 'pending']], JSON_THROW_ON_ERROR)]);
$letter = static fn(array $input) => contact_letter_dispatch($db, ['action' => 'letter-mark'] + $input, $moderator);
$r2 = $revision(2);
$sent = ['receipt' => $receipt(), 'collection' => 'deathCases', 'id' => 'DX', 'relativeId' => 'R1', 'event' => 'sent', 'base' => 'u0', 'note' => 'Condoléances pour fils DUPONT Paul'];
bulk_assert($letter($sent)['noted'] === true, 'Courrier décès enregistré');
$case = $meta()['deathCases'][0];
bulk_assert($case['relatives'][0]['sentAt'] !== '' && $case['relatives'][0]['responseStatus'] === 'pending' && $case['updatedAt'] !== 'u0', 'Proche marqué envoyé');
bulk_assert($revision(2) === $r2 + 1 && str_ends_with($payload(2)['notes'], 'Condoléances pour fils DUPONT Paul'), 'Note ajoutée à la fiche');
bulk_assert($letter($sent)['replayed'] === true && $revision(2) === $r2 + 1, 'Courrier rejoué sans double note');
bulk_throws(fn() => $letter(['receipt' => $receipt()] + $sent), ContactSqlRevisionConflict::class, 'Courrier périmé refusé');
bulk_throws(fn() => $letter(['receipt' => $receipt(), 'relativeId' => 'R2', 'base' => $case['updatedAt']] + $sent), ContactSqlProtected::class, 'Destinataire ambigu refusé');
bulk_assert(($meta()['deathCases'][0]['relatives'][1]['sentAt'] ?? '') === '', 'Rien écrit pour le destinataire ambigu');
$comments = count($payload(2)['comments'] ?? []);
$letter(['receipt' => $receipt(), 'collection' => 'specialLetters', 'id' => 'S1', 'event' => 'response', 'base' => 's0', 'note' => 'Reponse recue au courrier special "Invitation"']);
$special = $meta()['specialLetters'][0];
$last = $payload(2)['comments'];
bulk_assert($special['responseStatus'] === 'answered' && $special['respondedAt'] !== '' && end($last)['body'] === 'Reponse recue au courrier special "Invitation"' && count($payload(2)['comments']) === $comments + 1, 'Réponse et commentaire');
$letter(['receipt' => $receipt(), 'collection' => 'specialLetters', 'id' => 'S1', 'event' => 'response', 'base' => $special['updatedAt'], 'note' => 'x']);
bulk_assert($meta()['specialLetters'][0]['responseStatus'] === 'none' && count($payload(2)['comments']) === $comments + 1, 'Réponse annulée sans commentaire');
// Relation renamed / template removed: only those fields of the cases may change through metadata-changes.
$version = static fn(): string => (string)$db->query('SELECT CAST(UNIX_TIMESTAMP(updated_at) AS CHAR) FROM migration_admin_metadata_v1 WHERE id=1')->fetchColumn();
$activity = ['id' => 'a', 'userId' => 1, 'userName' => 'Fictif', 'action' => 'modification', 'target' => 'relation deces', 'detail' => '', 'createdAt' => gmdate('c')];
$cases = $meta()['deathCases'];
$cases[0]['relatives'][0]['relation'] = 'garçon';
sql_screen_save_independent($db, ['deathCases' => $cases, 'deathRelationOptions' => ['garçon', 'fille']], $version(), $activity);
bulk_assert($meta()['deathCases'][0]['relatives'][0]['relation'] === 'garçon', 'Relation renommée dans les dossiers');
$cases[0]['deceasedId'] = 'C2';
bulk_throws(fn() => sql_screen_save_independent($db, ['deathCases' => $cases], $version(), $activity), InvalidArgumentException::class, 'Dossier décès protégé');
$letters = $meta()['specialLetters'];
$letters[] = ['id' => 'S2', 'contactId' => 'DUP', 'title' => 'x', 'updatedAt' => 'z'];
bulk_throws(fn() => sql_screen_save_independent($db, ['specialLetters' => $letters], $version(), $activity), InvalidArgumentException::class, 'Courrier vers référence ambiguë refusé');
$letters[1]['contactId'] = 'C2';
sql_screen_save_independent($db, ['specialLetters' => $letters], $version(), $activity);
bulk_assert(count($meta()['specialLetters']) === 2, 'Courrier spécial créé');

// Campaign map: counts by exact commune text, attribution of every spelling of a commune.
$groups = contact_terrain_dispatch($db, ['action' => 'terrain-groups'], $moderator)['groups'];
$lureCount = array_sum(array_map(static fn($g) => $g['city'] === 'Lure' && $g['commune'] === '' ? $g['count'] : 0, $groups));
bulk_assert($lureCount >= 2 && array_sum(array_column($groups, 'count')) === (int)$db->query('SELECT COUNT(*) FROM migration_contacts_work_v1 WHERE retired=0')->fetchColumn(), 'Comptage par commune');
bulk_throws(fn() => contact_terrain_dispatch($db, ['action' => 'terrain-assign', 'receipt' => $receipt(), 'cities' => ['Lure'], 'commune' => 'Lure-centre', 'expected' => $lureCount + 1], $moderator), ContactSqlRevisionConflict::class, 'Effectif périmé refusé');
bulk_throws(fn() => contact_terrain_dispatch($db, ['action' => 'terrain-assign', 'receipt' => $receipt(), 'cities' => [''], 'commune' => '__NONE__', 'expected' => 1], $moderator), ContactSqlProtected::class, 'Commune vide refusée');
$assign = ['action' => 'terrain-assign', 'receipt' => $receipt(), 'cities' => ['Lure'], 'commune' => 'Lure-centre', 'expected' => $lureCount];
bulk_assert(contact_terrain_dispatch($db, $assign, $moderator)['updated'] === $lureCount && $payload(2)['campaignMapCommune'] === 'Lure-centre', 'Commune attribuée');
bulk_assert(contact_terrain_dispatch($db, $assign, $moderator)['replayed'] === true, 'Attribution rejouée');
$after2 = $revision(2);
contact_terrain_dispatch($db, ['action' => 'terrain-assign', 'receipt' => $receipt(), 'cities' => ['Lure'], 'commune' => '__AUTO__', 'expected' => $lureCount], $moderator);
bulk_assert(!array_key_exists('campaignMapCommune', $payload(2)) && $revision(2) === $after2 + 1 && contact_excel_stale($db) === 0, 'Attribution automatique rétablie, index à jour');
// Object collections and trombinoscope links through metadata-changes.
sql_screen_save_independent($db, ['campaign' => ['geojson' => null, 'fileName' => 'carte.geojson', 'assignments' => ['f1' => ['porte']], 'importedAt' => ''], 'contactKeywords' => [['id' => 'sport', 'label' => 'Sport', 'color' => '#000000']]], $version(), $activity);
bulk_assert($meta()['campaign']['fileName'] === 'carte.geojson' && (string)$db->query("SELECT JSON_TYPE(JSON_EXTRACT(state_json,'$.campaign')) FROM migration_admin_metadata_v1")->fetchColumn() === 'OBJECT', 'Collection objet enregistrée');
bulk_throws(fn() => sql_screen_save_independent($db, ['campaign' => [1, 2]], $version(), $activity), InvalidArgumentException::class, 'Objet attendu');
bulk_throws(fn() => sql_screen_save_independent($db, ['trombinoscopePeople' => [['id' => 'P', 'linkedContactId' => 'DUP']]], $version(), $activity), InvalidArgumentException::class, 'Trombinoscope vers référence ambiguë refusé');
sql_screen_save_independent($db, ['trombinoscopePeople' => [['id' => 'P', 'linkedContactId' => 'C2']]], $version(), $activity);
bulk_assert($meta()['trombinoscopePeople'][0]['linkedContactId'] === 'C2', 'Trombinoscope lié');

// Historical sources untouched.
bulk_assert((string)$db->query('SELECT SHA2(GROUP_CONCAT(payload ORDER BY ordinal),256) FROM migration_contacts_v1')->fetchColumn() === $snapshot, 'Miroir inchangé');
bulk_assert((string)$db->query('SELECT SHA2(state_json,256) FROM admin_state')->fetchColumn() === $source, 'JSON historique inchangé');
$server->exec('DROP DATABASE bulktest_migration');
echo "Contact SQL bulk MariaDB OK\n";
