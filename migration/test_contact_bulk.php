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

// Historical sources untouched.
bulk_assert((string)$db->query('SELECT SHA2(GROUP_CONCAT(payload ORDER BY ordinal),256) FROM migration_contacts_v1')->fetchColumn() === $snapshot, 'Miroir inchangé');
bulk_assert((string)$db->query('SELECT SHA2(state_json,256) FROM admin_state')->fetchColumn() === $source, 'JSON historique inchangé');
$server->exec('DROP DATABASE bulktest_migration');
echo "Contact SQL bulk MariaDB OK\n";
