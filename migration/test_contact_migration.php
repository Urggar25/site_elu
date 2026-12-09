<?php
declare(strict_types=1);
/*
 * The ten steps of the production "Migration SQL" procedure, on fictitious data only, in a
 * throwaway database deliberately NOT suffixed _migration: the activation phase is the only switch.
 * Requires CONTACT_BULK_TEST_DB_HOST (CI MariaDB service). Never point it at a real server.
 */
define('DB_NAME', 'migtest_live');
function can_administer(array $user): bool {return in_array($user['role'] ?? '', ['admin', 'founder', 'super-admin'], true);}
function can_collaborate(array $user): bool {return true;}
function db(): PDO {return $GLOBALS['db'];}
require __DIR__.'/../api/contact_sql_migration.php';

function mig_assert(bool $ok, string $label): void {if (!$ok) throw new RuntimeException('Échec : '.$label);}
function mig_throws(callable $fn, string $class, string $label): void
{
    try {$fn();} catch (Throwable $e) {
        mig_assert($e instanceof $class, $label.' ('.get_class($e).': '.$e->getMessage().')');
        return;
    }
    throw new RuntimeException('Échec : '.$label.' (aucune exception)');
}

$host = getenv('CONTACT_BULK_TEST_DB_HOST');
if (!$host) {echo "MariaDB non configuré : test de migration ignoré.\n"; exit(0);}
$db = new PDO('mysql:host='.$host.';port='.(getenv('CONTACT_BULK_TEST_DB_PORT') ?: '3306').';charset=utf8mb4',
    getenv('CONTACT_BULK_TEST_DB_USER') ?: 'root', getenv('CONTACT_BULK_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('DROP DATABASE IF EXISTS migtest_live');
$db->exec('CREATE DATABASE migtest_live CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->exec('USE migtest_live');

$fixture = [
    'localContacts' => [
        ['id' => 'C1', 'firstName' => 'Jean', 'lastName' => 'DUPONT', 'city' => 'Lure', 'keywords' => ['Sport']],
        ['id' => 'C2', 'firstName' => 'Zoé', 'lastName' => 'MARTIN', 'city' => 'Lure (70)', 'keywords' => ['sport', 'Culture']],
        ['id' => 'C3', 'firstName' => 'Hélène', 'lastName' => 'PETIT', 'city' => 'Vesoul'],
        ['id' => 'C5', 'firstName' => 'Paul', 'lastName' => 'DUPONT', 'city' => 'Lure', 'keywords' => ['décès']],
        ['id' => 'DUP', 'firstName' => 'Nina', 'city' => 'Vesoul'],
        ['id' => 'DUP', 'firstName' => 'Agathe', 'city' => 'Vesoul'],
        ['firstName' => 'Sans', 'lastName' => 'IDENTIFIANT', 'city' => 'Gray'],
        ['id' => 'INST', 'entityType' => 'institution', 'city' => 'Lure'],
    ],
    'contactFields' => [], 'activityLog' => [], 'contactKeywords' => [['id' => 'sport', 'label' => 'Sport', 'color' => '#000000']],
    'savedContactSearches' => [['id' => 'L1', 'name' => 'Liste', 'listType' => 'manual', 'includeIds' => ['C1', 'C2'], 'excludeIds' => [], 'filters' => new stdClass()]],
    'teamTasks' => [['id' => 'T1', 'linkedContactId' => 'C1'], ['id' => 'T2', 'linkedContactId' => 'GONE']],
    'deathCases' => [['id' => 'D1', 'deceasedId' => 'C5', 'relatives' => [['contactId' => 'C1']]]],
    'permanenceRequests' => [['id' => 'P1', 'contactId' => 'DUP']],
];
$db->exec('CREATE TABLE admin_state (id INT PRIMARY KEY,state_json LONGTEXT NOT NULL,updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)) ENGINE=InnoDB');
$db->prepare('INSERT INTO admin_state (id,state_json) VALUES (1,?)')->execute([json_encode($fixture, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
// The mirror exists already in production: build it once here with the historical script.
$sql = preg_replace('/^--[^\r\n]*$/m', '', (string)file_get_contents(__DIR__.'/contacts_set_based.sql'));
foreach (explode(';', $sql) as $statement) {
    if (trim($statement) === '') continue;
    $q = $db->query($statement);
    if ($q->columnCount()) $q->fetchAll();
    $q->closeCursor();
}
// The JSON kept living after the mirror: one edited contact, one new contact.
$db->exec("UPDATE admin_state SET state_json=JSON_SET(state_json,'$.localContacts[2].city','Gray') WHERE id=1");
$db->exec("UPDATE admin_state SET state_json=JSON_ARRAY_APPEND(state_json,'$.localContacts',JSON_OBJECT('id','C9','firstName','Léa','lastName','NOUVEAU','city','Lure','keywords',JSON_ARRAY('Culture'))) WHERE id=1");
$mirrorSha = (string)$db->query('SELECT SHA2(GROUP_CONCAT(payload ORDER BY ordinal),256) FROM migration_contacts_v1')->fetchColumn();

$admin = ['id' => 1, 'role' => 'admin', 'login' => 'admin', 'first_name' => 'Fictif', 'last_name' => 'ADMIN'];
$run = static fn(array $input) => contact_migration_dispatch($db, $input, $admin);
$phase = static fn(): string => contact_sql_phase($db);

// Gates before anything: JSON is the authority, nothing SQL may be written or prepared.
mig_assert($phase() === 'legacy' && contact_sql_legacy_writes_open() && !contact_sql_storage_allowed($db)
    && !contact_sql_preparation_allowed($db) && !contact_screen_enabled() && !sql_admin_compact_enabled(), 'Phase initiale');
mig_throws(fn() => contact_snapshot_catchup($db), LogicException::class, 'Rattrapage refusé hors verrou');
mig_throws(fn() => $run(['action' => 'prepare']), ContactSqlProtected::class, 'Ordre des étapes');
mig_throws(fn() => $run(['action' => 'nope']), InvalidArgumentException::class, 'Action inconnue');

// 1–2
mig_assert($run(['action' => 'preconditions'])['passed'] === true, 'Préconditions');
for ($i = 0; $i < 10 && !($prepared = $run(['action' => 'prepare']))['done']; ++$i);
mig_assert($prepared['done'] === true && (int)$db->query('SELECT COUNT(*) FROM migration_contacts_work_v1')->fetchColumn() === 8, 'Copie de travail depuis le miroir');
mig_throws(fn() => $run(['action' => 'catchup']), ContactSqlProtected::class, 'Rattrapage avant verrou refusé');

// 3, rollback, 3 again
$run(['action' => 'lock']);
mig_assert($phase() === 'locked' && !contact_sql_legacy_writes_open() && contact_sql_preparation_allowed($db) && !contact_sql_storage_allowed($db), 'Verrou');
mig_throws(fn() => $run(['action' => 'rollback']), InvalidArgumentException::class, 'Confirmation du retour arrière');
$run(['action' => 'rollback', 'confirm' => 'ANNULER']);
mig_assert($phase() === 'legacy' && contact_sql_legacy_writes_open() && !isset(contact_migration_record($db)['steps']['2']), 'Retour arrière');
mig_assert($run(['action' => 'prepare'])['done'] === true, 'Préparation revalidée');
$run(['action' => 'lock']);

// 4
$caught = $run(['action' => 'catchup']);
// MariaDB may re-serialize every element when JSON_SET rewrites the document: at least the two real changes.
mig_assert($caught['verified'] === true && $caught['contacts'] === 9 && $caught['changedPositions'] >= 2, 'Rattrapage : '.json_encode($caught));
mig_assert(json_decode((string)$db->query('SELECT payload FROM migration_contacts_work_v1 WHERE ordinal=3')->fetchColumn(), true)['city'] === 'Gray'
    && json_decode((string)$db->query('SELECT payload FROM migration_contacts_work_v1 WHERE ordinal=9')->fetchColumn(), true)['id'] === 'C9', 'Fiches rattrapées');

// 5: projection with the legacy client functions, as the browser does, then server checks.
$rows = [];
$after = '0';
do {
    $page = $run(['action' => 'index-rows', 'after' => $after]);
    foreach ($page['rows'] as $row) {$rows[] = $row; $after = $row['ordinal'];}
} while ($page['rows']);
mig_assert(count($rows) === 9, 'Lecture des fiches à projeter');
$tsv = tempnam(sys_get_temp_dir(), 'mig');
file_put_contents($tsv, implode('', array_map(static fn($r) => $r['ordinal']."\t".bin2hex($r['payload'])."\n", $rows)));
exec('node '.escapeshellarg(__DIR__.'/contact_keyword_projection.cjs').' '.escapeshellarg($tsv), $lines, $status);
unlink($tsv);
mig_assert($status === 0 && count($lines) === 9, 'Projection');
$projected = array_map(static fn($l) => json_decode($l, true, 8, JSON_THROW_ON_ERROR), $lines);
mig_throws(fn() => $run(['action' => 'index-load', 'rows' => array_slice($projected, 1, 2)]), ContactSqlProtected::class, 'Lot non contigu refusé');
$forged = $projected[0];
$forged['sha256'] = str_repeat('0', 64);
mig_throws(fn() => $run(['action' => 'index-load', 'rows' => [$forged]]), ContactSqlProtected::class, 'Empreinte différente refusée');
$run(['action' => 'index-load', 'rows' => array_slice($projected, 0, 4)]);
mig_throws(fn() => $run(['action' => 'index-finish']), ContactSqlProtected::class, 'Index incomplet refusé');
$run(['action' => 'index-reset']);
foreach (array_chunk($projected, 4) as $part) $run(['action' => 'index-load', 'rows' => $part]);
for ($i = 0; $i < 10 && !($finished = $run(['action' => 'index-finish']))['done']; ++$i);
mig_assert($finished['done'] === true && contact_excel_stale($db) === 0, 'Index construits');
mig_assert((string)$db->query("SELECT GROUP_CONCAT(CONVERT(keyword_id USING utf8mb4) ORDER BY keyword_id) FROM migration_contact_keyword_v1 WHERE ordinal=2")->fetchColumn() === 'culture,sport', 'Mots-clés projetés');
mig_assert((int)$db->query("SELECT deceased FROM migration_contact_search_v1 WHERE ordinal=4")->fetchColumn() === 1, 'Décès projeté');
mig_throws(fn() => $run(['action' => 'index-reset']), ContactSqlProtected::class, 'Index validé non réinitialisable');

// 6–7
mig_assert($run(['action' => 'metadata'])['verified'] === true, 'Métadonnées');
$integrity = $run(['action' => 'integrity']);
mig_assert($integrity['passed'] === false && $integrity['needsAcknowledge'] === true && !$integrity['blocking']
    && $integrity['warnings']['duplicateIdGroups'] === 1 && $integrity['warnings']['missingIds'] === 1
    && $integrity['warnings']['danglingLinks'] === 1 && $integrity['warnings']['ambiguousLinks'] === 1, 'Anomalies signalées');
mig_assert($run(['action' => 'integrity', 'acknowledge' => true])['passed'] === true, 'Anomalies acceptées sans suppression');
mig_assert((int)$db->query("SELECT COUNT(*) FROM migration_contacts_work_v1 WHERE contact_id='DUP'")->fetchColumn() === 2, 'Doublons conservés');

// 8: a late write to the JSON blocks the activation; the same bytes restored unblock it.
$original = (string)$db->query('SELECT state_json FROM admin_state WHERE id=1')->fetchColumn();
$sourceSha = hash('sha256', $original);
$db->exec("UPDATE admin_state SET state_json=JSON_SET(state_json,'$.localContacts[0].city','Ailleurs') WHERE id=1");
mig_throws(fn() => $run(['action' => 'activate']), RuntimeException::class, 'Activation refusée après écriture tardive');
mig_assert($phase() === 'locked', 'Phase inchangée après refus');
$db->prepare('UPDATE admin_state SET state_json=? WHERE id=1')->execute([$original]);
$run(['action' => 'activate']);
mig_assert($phase() === 'verifying' && contact_sql_storage_allowed($db) && contact_screen_enabled() && sql_admin_compact_enabled()
    && !contact_sql_legacy_writes_open() && !contact_sql_preparation_allowed($db), 'Activation');

// 9–10
$functional = $run(['action' => 'functional']);
mig_assert($functional['passed'] === true, 'Contrôles fonctionnels : '.json_encode($functional['probes'], JSON_UNESCAPED_UNICODE));
$run(['action' => 'reopen']);
mig_assert($phase() === 'active' && contact_screen_enabled() && !contact_sql_legacy_writes_open(), 'Réouverture');
mig_throws(fn() => $run(['action' => 'rollback', 'confirm' => 'ANNULER']), ContactSqlProtected::class, 'Retour arrière fermé après réouverture');
$status = contact_migration_status($db);
mig_assert(count(array_filter($status['steps'], static fn($s) => $s['done'] !== null)) === 10 && $status['history'][0]['by'] === 'Fictif ADMIN', 'Journal des étapes');

// SQL screen write on the activated storage.
$page = contact_screen_page($db, ['perPage' => 50, 'page' => 1], contact_screen_state($db)['state']);
mig_assert($page['total'] === 7 && $page['people'] === 8, 'Lecture SQL après activation');

// Historical sources untouched.
mig_assert((string)$db->query('SELECT SHA2(GROUP_CONCAT(payload ORDER BY ordinal),256) FROM migration_contacts_v1')->fetchColumn() === $mirrorSha, 'Miroir inchangé');
mig_assert((string)$db->query('SELECT SHA2(state_json,256) FROM admin_state')->fetchColumn() === $sourceSha, 'JSON historique inchangé');
$db->exec('DROP DATABASE migtest_live');
echo "Contact SQL migration procedure OK\n";
