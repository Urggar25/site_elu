<?php
declare(strict_types=1);

/*
 * "Migration SQL" administrator procedure for the production database.
 *
 * Ten steps, each one recorded with its author and result in migration_activation_v1:
 *   1 preconditions   read-only checks, creation of the activation record (phase legacy)
 *   2 prepare         SQL tables, working copy taken from the existing mirror (never from the JSON again)
 *   3 lock            phase locked: every historical write of api/admin.php is refused
 *   4 catchup         working copy aligned on the current JSON, under lock, verified line by line
 *   5 index           keyword/alias/search index projected in the administrator's browser with the
 *                     legacy client functions, verified by SHA-256 per contact, then identity index
 *   6 metadata        administrative state without contacts, verified against the same JSON
 *   7 integrity       counts, coverage, unchanged source, duplicates, missing IDs, dangling links
 *   8 activate        phase verifying: SQL becomes the authority, for administrators only
 *   9 functional      probes of the SQL screen routes on the real data
 *  10 reopen          phase active: SQL for everyone
 * Rollback to the historical JSON is possible until step 10. The mirror and the JSON are never
 * modified; duplicated or missing identifiers are reported, never deleted or merged.
 */

require_once __DIR__.'/contact_sql_activation.php';
require_once __DIR__.'/contact_sql_excel.php';
require_once __DIR__.'/contact_sql_snapshot.php';

const CONTACT_MIGRATION_COPY = 10000;
const CONTACT_MIGRATION_INDEX_ROWS = 1000;
const CONTACT_MIGRATION_STEPS = [
    1 => 'Préconditions', 2 => 'Préparation des tables', 3 => 'Verrou des écritures', 4 => 'Rattrapage',
    5 => 'Construction des index', 6 => 'Métadonnées', 7 => 'Contrôles d’intégrité', 8 => 'Activation',
    9 => 'Contrôles fonctionnels', 10 => 'Réouverture des écritures',
];
/** Derived tables, children first. The mirror and admin_state are deliberately absent. */
const CONTACT_MIGRATION_DERIVED = [
    'migration_contact_identity_v2', 'migration_contact_identity_state_v2', 'migration_contact_keyword_v1',
    'migration_contact_search_v1', 'migration_contact_alias_v1', 'migration_contact_lifecycle_v1',
    'migration_contacts_journal_v1', 'migration_contact_index_ready_v1', 'migration_contact_catchup_v1',
    'migration_admin_metadata_v1', 'migration_contacts_work_v1',
];
const CONTACT_MIGRATION_DDL = [
    "CREATE TABLE IF NOT EXISTS migration_contacts_work_v1 LIKE migration_contacts_v1",
    "CREATE TABLE IF NOT EXISTS migration_contacts_journal_v1 (
        ordinal BIGINT UNSIGNED NOT NULL, before_revision BIGINT UNSIGNED NOT NULL,
        before_payload LONGTEXT NOT NULL CHECK (JSON_VALID(before_payload)),
        after_payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), PRIMARY KEY (ordinal, before_revision)
    ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS migration_contact_search_v1 (
        ordinal BIGINT UNSIGNED NOT NULL, institution TINYINT(1) NOT NULL, deceased TINYINT(1) NOT NULL,
        PRIMARY KEY (ordinal), KEY person_deceased (institution, deceased, ordinal),
        FOREIGN KEY (ordinal) REFERENCES migration_contacts_work_v1(ordinal)
    ) ENGINE=InnoDB",
    "CREATE TABLE IF NOT EXISTS migration_contact_keyword_v1 (
        ordinal BIGINT UNSIGNED NOT NULL, keyword_id VARBINARY(768) NOT NULL,
        PRIMARY KEY (ordinal, keyword_id), KEY keyword_ordinal (keyword_id, ordinal),
        FOREIGN KEY (ordinal) REFERENCES migration_contact_search_v1(ordinal)
    ) ENGINE=InnoDB",
    "CREATE TABLE IF NOT EXISTS migration_contact_alias_v1 (
        ordinal BIGINT UNSIGNED NOT NULL, alias_id VARBINARY(768) NOT NULL,
        PRIMARY KEY (ordinal, alias_id), KEY alias_ordinal (alias_id, ordinal),
        FOREIGN KEY (ordinal) REFERENCES migration_contacts_work_v1(ordinal)
    ) ENGINE=InnoDB",
    "CREATE TABLE IF NOT EXISTS migration_contact_lifecycle_v1 (
        receipt VARBINARY(64) NOT NULL PRIMARY KEY,
        operation VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        request_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        ordinal BIGINT UNSIGNED NOT NULL, revision BIGINT UNSIGNED NOT NULL,
        created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        FOREIGN KEY (ordinal) REFERENCES migration_contacts_work_v1(ordinal)
    ) ENGINE=InnoDB",
    "CREATE TABLE IF NOT EXISTS migration_contact_index_ready_v1 (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY, indexed_rows BIGINT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB",
    "CREATE TABLE IF NOT EXISTS migration_contact_index_lock_v1 (id TINYINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB",
    "INSERT IGNORE INTO migration_contact_index_lock_v1 (id) VALUES (1)",
    "CREATE TABLE IF NOT EXISTS migration_admin_metadata_v1 (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY, state_json LONGTEXT NOT NULL, updated_at DATETIME(6) NOT NULL,
        source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, source_contact_count BIGINT UNSIGNED NOT NULL,
        CHECK (id = 1), CHECK (JSON_VALID(state_json)), CHECK (JSON_TYPE(state_json) = 'OBJECT'),
        CHECK (JSON_CONTAINS_PATH(state_json, 'one', '$.localContacts') = 0)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS migration_contact_catchup_v1 (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY CHECK (id=1),
        source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        source_contact_count BIGINT UNSIGNED NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
    ) ENGINE=InnoDB",
];

function contact_migration_table_exists(PDO $db, string $table): bool
{
    $q = $db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');
    $q->execute([$table]);
    return (bool)$q->fetchColumn();
}

function contact_migration_activation_schema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS migration_activation_v1 (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY CHECK (id=1),
        phase VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        steps_json LONGTEXT NOT NULL CHECK (JSON_VALID(steps_json)),
        history_json LONGTEXT NOT NULL CHECK (JSON_VALID(history_json)),
        updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
    ) ENGINE=InnoDB");
    $db->exec("INSERT IGNORE INTO migration_activation_v1 (id,phase,steps_json,history_json) VALUES (1,'legacy','{}','[]')");
}

/** Activation record, locked when inside a transaction. */
function contact_migration_record(PDO $db, bool $lock = false): array
{
    if (!contact_migration_table_exists($db, 'migration_activation_v1')) return ['phase' => 'legacy', 'steps' => [], 'history' => []];
    $row = $db->query('SELECT phase,steps_json,history_json FROM migration_activation_v1 WHERE id=1'.($lock ? ' FOR UPDATE' : ''))->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['phase' => 'legacy', 'steps' => [], 'history' => []];
    return ['phase' => $row['phase'], 'steps' => json_decode($row['steps_json'], true, 64, JSON_THROW_ON_ERROR) ?: [],
        'history' => json_decode($row['history_json'], true, 64, JSON_THROW_ON_ERROR) ?: []];
}

function contact_migration_actor(array $actor): string
{
    return trim(($actor['first_name'] ?? '').' '.($actor['last_name'] ?? '')) ?: (string)($actor['login'] ?? $actor['id'] ?? '');
}

/** Store a completed step (and optionally a new phase). Caller holds the record lock. */
function contact_migration_save(PDO $db, array $record, array $actor, string $event, ?int $step, ?array $result, ?string $phase = null, ?int $clearFrom = null): void
{
    $steps = $record['steps'];
    if ($clearFrom !== null) foreach (array_keys($steps) as $n) if ((int)$n >= $clearFrom) unset($steps[$n]);
    if ($step !== null) $steps[(string)$step] = ['at' => gmdate('c'), 'by' => contact_migration_actor($actor), 'result' => $result ?? []];
    $history = array_slice(array_merge([['at' => gmdate('c'), 'by' => contact_migration_actor($actor), 'event' => $event]], $record['history']), 0, 200);
    $encode = static fn($v) => json_encode($v ?: new stdClass(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $stmt = $db->prepare('UPDATE migration_activation_v1 SET phase=?,steps_json=?,history_json=?,updated_at=NOW(6) WHERE id=1');
    $stmt->execute([$phase ?? $record['phase'], $encode($steps), json_encode($history, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
}

function contact_migration_require(array $record, int $step, array $phases): void
{
    if (!in_array($record['phase'], $phases, true)) throw new ContactSqlProtected('Étape indisponible dans la phase « '.$record['phase'].' ».');
    for ($n = 1; $n < $step; ++$n) {
        if (!isset($record['steps'][(string)$n])) throw new ContactSqlProtected('Terminez d’abord l’étape '.$n.' : '.CONTACT_MIGRATION_STEPS[$n].'.');
    }
}

/** Run $fn in a transaction holding the activation record; it returns [event, step, result, phase, clearFrom, payload]. */
function contact_migration_tx(PDO $db, array $actor, callable $fn): array
{
    $db->beginTransaction();
    try {
        $record = contact_migration_record($db, true);
        [$event, $step, $result, $phase, $clearFrom, $payload] = $fn($record) + [null, null, null, null, null, []];
        if ($event !== null) contact_migration_save($db, $record, $actor, $event, $step, $result, $phase, $clearFrom);
        $db->commit();
        return $payload;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function contact_migration_count(PDO $db, string $sql, array $args = []): int
{
    $q = $db->prepare($sql);
    $q->execute($args);
    return (int)$q->fetchColumn();
}

/** Light status for the screen: phase, steps, history, progress of the resumable steps. */
function contact_migration_status(PDO $db): array
{
    $record = contact_migration_record($db);
    $progress = [];
    if (contact_migration_table_exists($db, 'migration_contacts_v1')) {
        $progress['mirror'] = contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contacts_v1');
    }
    if (contact_migration_table_exists($db, 'migration_contacts_work_v1')) {
        $progress['work'] = contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contacts_work_v1');
    }
    if (contact_migration_table_exists($db, 'migration_contact_search_v1')) {
        $progress['indexed'] = contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contact_search_v1');
        $progress['indexReady'] = (bool)contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contact_index_ready_v1');
    }
    if ($record['phase'] === 'locked' && contact_migration_table_exists($db, 'migration_contact_identity_state_v2')
        && isset($record['steps']['4'])) {
        $progress['identityStale'] = contact_excel_stale($db);
    }
    $steps = [];
    foreach (CONTACT_MIGRATION_STEPS as $n => $label) $steps[] = ['step' => $n, 'label' => $label, 'done' => $record['steps'][(string)$n] ?? null];
    return ['phase' => $record['phase'], 'steps' => $steps, 'history' => array_slice($record['history'], 0, 30), 'progress' => $progress];
}

// ---- 1. Preconditions ------------------------------------------------------------------------

function contact_migration_preconditions(PDO $db, array $actor): array
{
    $checks = [];
    $add = static function (string $label, bool $ok, string $detail, bool $blocking = true) use (&$checks): void {
        $checks[] = ['label' => $label, 'ok' => $ok, 'detail' => $detail, 'blocking' => $blocking];
    };
    $version = (string)$db->query('SELECT VERSION()')->fetchColumn();
    preg_match('/^(\d+)\.(\d+)/', $version, $m);
    $add('MariaDB 10.6 ou plus (JSON_TABLE)', stripos($version, 'mariadb') !== false && (int)($m[1] ?? 0) * 100 + (int)($m[2] ?? 0) >= 1006, $version);
    $add('Extension PHP intl', class_exists('Normalizer'), PHP_VERSION);
    $add('Extension PHP pdo_mysql', extension_loaded('pdo_mysql'), '');
    $mirror = contact_migration_table_exists($db, 'migration_contacts_v1');
    $mirrorCount = $mirror ? contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contacts_v1') : 0;
    $add('Table miroir existante', $mirror && $mirrorCount > 0, $mirror ? number_format($mirrorCount, 0, ',', ' ').' fiches' : 'absente');
    $source = $db->query("SELECT JSON_TYPE(JSON_EXTRACT(state_json,'$.localContacts')) AS kind, JSON_LENGTH(state_json,'$.localContacts') AS n,
        OCTET_LENGTH(state_json) AS bytes FROM admin_state WHERE id=1")->fetch(PDO::FETCH_ASSOC);
    $sourceOk = $source && $source['kind'] === 'ARRAY';
    $add('JSON historique lisible', $sourceOk, $sourceOk ? number_format((int)$source['n'], 0, ',', ' ').' fiches, '.round((int)$source['bytes'] / 1048576).' Mio' : 'invalide');
    if ($sourceOk && $mirror) {
        $add('Écart miroir / JSON actuel (repris par le rattrapage)', true, (string)((int)$source['n'] - $mirrorCount).' fiche(s)', false);
    }
    $packet = (int)$db->query('SELECT @@max_allowed_packet')->fetchColumn();
    $add('max_allowed_packet', $packet >= 16777216, round($packet / 1048576).' Mio');
    $add('Phase actuelle', true, contact_sql_phase($db), false);
    $blocked = (bool)array_filter($checks, static fn($c) => $c['blocking'] && !$c['ok']);
    if ($blocked) return ['checks' => $checks, 'passed' => false];
    contact_migration_activation_schema($db);
    contact_migration_tx($db, $actor, static function (array $record) use ($checks, $mirrorCount): array {
        contact_migration_require($record, 1, ['legacy']);
        return ['Préconditions validées', 1, ['checks' => $checks, 'mirror' => $mirrorCount], null, 2];
    });
    return ['checks' => $checks, 'passed' => true];
}

// ---- 2. Tables and working copy --------------------------------------------------------------

/** Empty every derived table (never the mirror nor admin_state). DDL: outside any transaction. */
function contact_migration_reset_derived(PDO $db): void
{
    if ($db->inTransaction()) throw new LogicException('Réinitialisation hors transaction.');
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    try {
        foreach (CONTACT_MIGRATION_DERIVED as $table) if (contact_migration_table_exists($db, $table)) $db->exec('TRUNCATE TABLE '.$table);
    } finally {
        $db->exec('SET FOREIGN_KEY_CHECKS=1');
    }
}

function contact_migration_prepare(PDO $db, array $actor): array
{
    $record = contact_migration_record($db);
    contact_migration_require($record, 2, ['legacy']);
    if (isset($record['steps']['2'])) return ['done' => true, 'message' => 'Tables déjà prêtes.'];
    $created = !contact_migration_table_exists($db, 'migration_contacts_work_v1');
    foreach (CONTACT_MIGRATION_DDL as $ddl) $db->exec($ddl);
    if (!contact_migration_count($db, "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE()
        AND table_name='migration_contacts_work_v1' AND column_name='revision'")) {
        $db->exec('ALTER TABLE migration_contacts_work_v1 MODIFY ordinal BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ADD COLUMN revision BIGINT UNSIGNED NOT NULL DEFAULT 1, ADD COLUMN retired TINYINT(1) NOT NULL DEFAULT 0');
    }
    contact_excel_schema($db);
    if ($created) return ['done' => false, 'message' => 'Tables créées.'];
    // A previous attempt (rolled back or interrupted after the catch-up) is rebuilt from the mirror.
    $used = contact_migration_count($db, 'SELECT (SELECT COUNT(*) FROM migration_contact_catchup_v1)+(SELECT COUNT(*) FROM migration_contact_search_v1)
        +(SELECT COUNT(*) FROM migration_admin_metadata_v1)+(SELECT COUNT(*) FROM migration_contact_lifecycle_v1)
        +(SELECT COUNT(*) FROM migration_contacts_journal_v1)+(SELECT COUNT(*) FROM migration_contact_identity_state_v2)
        +(SELECT COUNT(*) FROM migration_contacts_work_v1 WHERE revision<>1 OR retired<>0)');
    if ($used > 0) {
        contact_migration_reset_derived($db);
        return ['done' => false, 'message' => 'Tables dérivées d’une tentative précédente vidées.'];
    }
    $mirror = contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contacts_v1');
    $after = contact_migration_count($db, 'SELECT COALESCE(MAX(ordinal),0) FROM migration_contacts_work_v1');
    if (contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contacts_work_v1') !== $after) {
        contact_migration_reset_derived($db);
        return ['done' => false, 'message' => 'Copie de travail incohérente vidée.'];
    }
    $copy = $db->prepare('INSERT INTO migration_contacts_work_v1 (ordinal,contact_id,first_name,last_name,city,payload)
        SELECT ordinal,contact_id,first_name,last_name,city,payload FROM migration_contacts_v1 WHERE ordinal>? ORDER BY ordinal LIMIT '.CONTACT_MIGRATION_COPY);
    $copy->execute([$after]);
    $work = contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contacts_work_v1');
    if ($copy->rowCount() > 0 && $work < $mirror) return ['done' => false, 'message' => 'Copie de travail : '.$work.' / '.$mirror.'.', 'work' => $work, 'mirror' => $mirror];
    $maxMirror = contact_migration_count($db, 'SELECT COALESCE(MAX(ordinal),0) FROM migration_contacts_v1');
    $maxWork = contact_migration_count($db, 'SELECT COALESCE(MAX(ordinal),0) FROM migration_contacts_work_v1');
    if ($work !== $mirror || $maxWork !== $maxMirror) throw new RuntimeException('Copie de travail différente du miroir.');
    contact_migration_tx($db, $actor, static function (array $record) use ($work): array {
        contact_migration_require($record, 2, ['legacy']);
        return ['Tables préparées', 2, ['work' => $work], null, 3];
    });
    return ['done' => true, 'message' => 'Copie de travail prête : '.$work.' fiches.'];
}

// ---- 3. Write lock ---------------------------------------------------------------------------

function contact_migration_lock(PDO $db, array $actor): array
{
    return contact_migration_tx($db, $actor, static function (array $record) use ($db): array {
        contact_migration_require($record, 3, ['legacy']);
        // Wait for historical transactions in progress on the JSON, then refuse the next ones.
        $db->query('SELECT id FROM admin_state WHERE id=1 FOR UPDATE')->fetchColumn();
        return ['Écritures historiques verrouillées', 3, ['lockedAt' => gmdate('c')], 'locked', 4, ['locked' => true]];
    });
}

// ---- 4. Catch-up -----------------------------------------------------------------------------

function contact_migration_catchup(PDO $db, array $actor): array
{
    $record = contact_migration_record($db);
    contact_migration_require($record, 4, ['locked']);
    if (isset($record['steps']['4'])) return $record['steps']['4']['result'];
    $result = contact_snapshot_catchup($db);
    contact_migration_tx($db, $actor, static function (array $record) use ($result): array {
        contact_migration_require($record, 4, ['locked']);
        return ['Rattrapage vérifié', 4, $result, null, 5];
    });
    return $result;
}

// ---- 5. Index --------------------------------------------------------------------------------

function contact_migration_index_rows(PDO $db, array $input): array
{
    contact_migration_require(contact_migration_record($db), 5, ['locked']);
    $after = contact_sql_pos($input['after'] ?? '0', 'after', 0, PHP_INT_MAX);
    $q = $db->prepare('SELECT ordinal,payload FROM migration_contacts_work_v1 WHERE ordinal>? ORDER BY ordinal LIMIT '.CONTACT_MIGRATION_INDEX_ROWS);
    $q->execute([$after]);
    $rows = array_map(static fn($r) => ['ordinal' => (string)$r['ordinal'], 'payload' => $r['payload']], $q->fetchAll(PDO::FETCH_ASSOC));
    return ['rows' => $rows, 'total' => contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contacts_work_v1'),
        'indexed' => contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contact_search_v1')];
}

function contact_migration_index_reset(PDO $db): array
{
    $record = contact_migration_record($db);
    contact_migration_require($record, 5, ['locked']);
    if (isset($record['steps']['5']) || contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contact_index_ready_v1')) {
        throw new ContactSqlProtected('Index déjà validé.');
    }
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    try {
        foreach (['migration_contact_keyword_v1', 'migration_contact_alias_v1', 'migration_contact_search_v1'] as $table) $db->exec('TRUNCATE TABLE '.$table);
    } finally {
        $db->exec('SET FOREIGN_KEY_CHECKS=1');
    }
    return ['indexed' => 0];
}

/** One projected batch, contiguous with what is already indexed, checked against the stored bytes. */
function contact_migration_index_load(PDO $db, array $input): array
{
    $rows = $input['rows'] ?? null;
    if (!is_array($rows) || !array_is_list($rows) || !$rows || count($rows) > CONTACT_MIGRATION_INDEX_ROWS) throw new InvalidArgumentException('Lot de projection invalide.');
    $db->beginTransaction();
    try {
        contact_migration_require(contact_migration_record($db, true), 5, ['locked']);
        contact_excel_lock($db);
        if (contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contact_index_ready_v1')) throw new ContactSqlProtected('Index déjà validé.');
        $next = contact_migration_count($db, 'SELECT COALESCE(MAX(ordinal),0) FROM migration_contact_search_v1') + 1;
        $last = $next + count($rows) - 1;
        $hash = $db->prepare('SELECT ordinal,SHA2(payload,256) FROM migration_contacts_work_v1 WHERE ordinal BETWEEN ? AND ?');
        $hash->execute([$next, $last]);
        $hashes = $hash->fetchAll(PDO::FETCH_KEY_PAIR);
        $flags = $aliases = $keywords = [];
        foreach ($rows as $i => $row) {
            $ordinal = $next + $i;
            if (!is_array($row) || ($row['ordinal'] ?? null) !== (string)$ordinal) throw new ContactSqlProtected('Projection non contiguë : recommencez la construction.');
            if (!is_string($row['sha256'] ?? null) || !isset($hashes[$ordinal]) || !hash_equals($hashes[$ordinal], $row['sha256'])) {
                throw new ContactSqlProtected('Fiche '.$ordinal.' différente de la copie de travail.');
            }
            if (!is_bool($row['institution'] ?? null) || !is_bool($row['deceased'] ?? null)
                || !is_array($row['aliases'] ?? null) || !array_is_list($row['aliases']) || !$row['aliases'] || count($row['aliases']) > 2
                || !is_array($row['keywords'] ?? null) || !array_is_list($row['keywords']) || count($row['keywords']) > 500) {
                throw new InvalidArgumentException('Projection incompatible (fiche '.$ordinal.').');
            }
            $flags[] = ['o' => $ordinal, 'i' => (int)$row['institution'], 'd' => (int)$row['deceased']];
            foreach (array_unique($row['aliases']) as $alias) {
                if (!is_string($alias) || $alias === '' || strlen($alias) > 768) throw new InvalidArgumentException('Alias invalide (fiche '.$ordinal.').');
                $aliases[] = ['o' => $ordinal, 'a' => $alias];
            }
            foreach (array_unique($row['keywords']) as $keyword) {
                if (!is_string($keyword) || strlen($keyword) > 768 || $keyword === 'item' || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $keyword)) {
                    throw new InvalidArgumentException('Mot-clé invalide (fiche '.$ordinal.').');
                }
                $keywords[] = ['o' => $ordinal, 'k' => $keyword];
            }
        }
        $json = static fn(array $v) => json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        contact_lifecycle_statement($db, "INSERT INTO migration_contact_search_v1 (ordinal,institution,deceased)
            SELECT j.o,j.i,j.d FROM JSON_TABLE(?, '$[*]' COLUMNS (o BIGINT UNSIGNED PATH '$.o', i TINYINT PATH '$.i', d TINYINT PATH '$.d')) j", [$json($flags)]);
        foreach (array_chunk($aliases, 2000) as $part) {
            contact_lifecycle_statement($db, "INSERT INTO migration_contact_alias_v1 (ordinal,alias_id)
                SELECT j.o,CONVERT(j.a USING utf8mb4) FROM JSON_TABLE(?, '$[*]' COLUMNS (o BIGINT UNSIGNED PATH '$.o', a VARCHAR(768) PATH '$.a')) j", [$json($part)]);
        }
        foreach (array_chunk($keywords, 2000) as $part) {
            contact_lifecycle_statement($db, "INSERT INTO migration_contact_keyword_v1 (ordinal,keyword_id)
                SELECT j.o,j.k FROM JSON_TABLE(?, '$[*]' COLUMNS (o BIGINT UNSIGNED PATH '$.o', k VARCHAR(768) PATH '$.k')) j", [$json($part)]);
        }
        $checked = contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contact_search_v1 WHERE ordinal BETWEEN ? AND ?', [$next, $last])
            + contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contact_alias_v1 WHERE ordinal BETWEEN ? AND ?', [$next, $last])
            + contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contact_keyword_v1 WHERE ordinal BETWEEN ? AND ?', [$next, $last]);
        if ($checked !== count($flags) + count($aliases) + count($keywords)) throw new RuntimeException('Lot d’index non vérifié.');
        $db->commit();
        return ['indexed' => $last];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Close the keyword index, then build the identity index by bounded batches. */
function contact_migration_index_finish(PDO $db, array $actor): array
{
    $record = contact_migration_record($db);
    contact_migration_require($record, 5, ['locked']);
    if (isset($record['steps']['5'])) return ['done' => true];
    $db->beginTransaction();
    try {
        contact_excel_lock($db);
        if (!contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contact_index_ready_v1')) {
            $work = contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contacts_work_v1');
            $missing = contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contacts_work_v1 w
                WHERE NOT EXISTS (SELECT 1 FROM migration_contact_search_v1 s WHERE s.ordinal=w.ordinal)
                   OR NOT EXISTS (SELECT 1 FROM migration_contact_alias_v1 a WHERE a.ordinal=w.ordinal)');
            if ($missing !== 0 || contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contact_search_v1') !== $work) {
                throw new ContactSqlProtected('Index incomplet : '.$missing.' fiche(s) sans projection.');
            }
            $db->prepare('INSERT INTO migration_contact_index_ready_v1 (id,indexed_rows) VALUES (1,?)')->execute([$work]);
        }
        $done = contact_excel_refresh($db, CONTACT_EXCEL_REFRESH);
        $stale = contact_excel_stale($db);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    if ($stale > 0) return ['done' => false, 'identityStale' => $stale, 'refreshed' => $done];
    $terms = contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contact_keyword_v1');
    $aliases = contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contact_alias_v1');
    contact_migration_tx($db, $actor, static function (array $record) use ($terms, $aliases): array {
        contact_migration_require($record, 5, ['locked']);
        return ['Index construits', 5, ['keywords' => $terms, 'aliases' => $aliases], null, 6];
    });
    return ['done' => true, 'keywords' => $terms, 'aliases' => $aliases];
}

// ---- 6. Metadata -----------------------------------------------------------------------------

function contact_migration_metadata(PDO $db, array $actor): array
{
    $record = contact_migration_record($db);
    contact_migration_require($record, 6, ['locked']);
    if (isset($record['steps']['6'])) return $record['steps']['6']['result'];
    $result = sql_admin_load_compact($db, true);
    contact_migration_tx($db, $actor, static function (array $record) use ($result): array {
        contact_migration_require($record, 6, ['locked']);
        return ['Métadonnées séparées', 6, $result, null, 7];
    });
    return $result;
}

// ---- 7. Integrity ----------------------------------------------------------------------------

/** Business links of the metadata that do not resolve to exactly one live contact. Nothing is changed. */
function contact_migration_dangling(PDO $db, array $state): array
{
    $refs = [];
    foreach (['calendarEvents', 'campaignEvents', 'permanenceRequests', 'teamTasks', 'savedContactSearches', 'specialLetters', 'trombinoscopePeople'] as $key) {
        if (!is_array($state[$key] ?? null)) continue;
        $items = array_values(array_filter($state[$key], static fn($item) => is_array($item) && is_string($item['id'] ?? null) && $item['id'] !== ''));
        try {
            foreach (sql_screen_business_references($key, $items) as $id) $refs[$id] = true;
        } catch (InvalidArgumentException $e) {
            // Malformed historical links are counted below as unresolved, not rewritten.
        }
    }
    foreach ($state['deathCases'] ?? [] as $case) {
        if (!is_array($case)) continue;
        if (is_string($case['deceasedId'] ?? null) && $case['deceasedId'] !== '') $refs[$case['deceasedId']] = true;
        foreach ($case['relatives'] ?? [] as $relative) if (is_string($relative['contactId'] ?? null) && $relative['contactId'] !== '') $refs[$relative['contactId']] = true;
    }
    $missing = $ambiguous = 0;
    foreach (array_chunk(array_keys($refs), 1000) as $part) {
        $part = array_values(array_filter(array_map('strval', $part), static fn($id) => strlen($id) <= 768));
        $found = contact_lifecycle_statement($db, "SELECT j.ref_id, COUNT(DISTINCT c.ordinal) AS n
            FROM JSON_TABLE(?, '$[*]' COLUMNS (ref_id VARCHAR(768) PATH '$')) j
            LEFT JOIN migration_contact_alias_v1 a ON a.alias_id=BINARY j.ref_id
            LEFT JOIN migration_contacts_work_v1 c ON c.ordinal=a.ordinal AND c.retired=0
            GROUP BY j.ref_id", [json_encode($part, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)])->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($found as $n) {
            if ((int)$n === 0) ++$missing;
            elseif ((int)$n > 1) ++$ambiguous;
        }
    }
    return ['references' => count($refs), 'missing' => $missing, 'ambiguous' => $ambiguous];
}

function contact_migration_integrity(PDO $db, array $actor, bool $acknowledge): array
{
    $record = contact_migration_record($db);
    contact_migration_require($record, 7, ['locked']);
    $blocking = [];
    $db->beginTransaction();
    try {
        contact_excel_lock($db);
        try {
            $source = contact_snapshot_require_reconciled($db);
        } catch (RuntimeException $e) {
            $source = null;
            $blocking[] = 'Le JSON historique a changé depuis le rattrapage : recommencez depuis l’étape 2 après annulation.';
        }
        $work = contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contacts_work_v1');
        $mirror = contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contacts_v1');
        $expectedMirror = (int)($record['steps']['1']['result']['mirror'] ?? -1);
        if ($source && $work !== $source['count']) $blocking[] = 'Copie de travail : '.$work.' fiches pour '.$source['count'].' dans le JSON.';
        if ($mirror !== $expectedMirror) $blocking[] = 'La table miroir a changé ('.$mirror.' fiches).';
        $indexed = contact_migration_count($db, 'SELECT indexed_rows FROM migration_contact_index_ready_v1 WHERE id=1');
        $uncovered = contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contacts_work_v1 w
            WHERE NOT EXISTS (SELECT 1 FROM migration_contact_search_v1 s WHERE s.ordinal=w.ordinal)
               OR NOT EXISTS (SELECT 1 FROM migration_contact_alias_v1 a WHERE a.ordinal=w.ordinal)');
        if ($indexed !== $work || $uncovered !== 0) $blocking[] = 'Index incomplet ('.$uncovered.' fiche(s)).';
        $stale = contact_excel_stale($db);
        if ($stale !== 0) $blocking[] = 'Index d’identité incomplet ('.$stale.').';
        $meta = $db->query('SELECT source_sha256,source_contact_count,state_json FROM migration_admin_metadata_v1 WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        $catchup = $db->query('SELECT source_sha256 FROM migration_contact_catchup_v1 WHERE id=1')->fetchColumn();
        if (!$meta || !is_string($catchup) || !hash_equals($catchup, $meta['source_sha256']) || (int)$meta['source_contact_count'] !== $work) {
            $blocking[] = 'Métadonnées issues d’un autre état du JSON.';
        }
        $warnings = [
            'duplicateIdGroups' => contact_migration_count($db, 'SELECT COUNT(*) FROM (SELECT contact_id FROM migration_contacts_work_v1
                WHERE contact_id IS NOT NULL AND contact_id<>\'\' GROUP BY contact_id HAVING COUNT(*)>1) d'),
            'missingIds' => contact_migration_count($db, 'SELECT COUNT(*) FROM migration_contacts_work_v1 WHERE contact_id IS NULL OR contact_id=\'\''),
            'ambiguousAliases' => contact_migration_count($db, 'SELECT COUNT(*) FROM (SELECT alias_id FROM migration_contact_alias_v1 GROUP BY alias_id HAVING COUNT(*)>1) d'),
        ];
        $links = $meta ? contact_migration_dangling($db, json_decode($meta['state_json'], true, 512, JSON_THROW_ON_ERROR)) : ['references' => 0, 'missing' => 0, 'ambiguous' => 0];
        $warnings['danglingLinks'] = $links['missing'];
        $warnings['ambiguousLinks'] = $links['ambiguous'];
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    $result = ['contacts' => $work, 'mirror' => $mirror, 'references' => $links['references'], 'warnings' => $warnings, 'blocking' => $blocking];
    $hasWarnings = (bool)array_filter($warnings);
    if ($blocking || ($hasWarnings && !$acknowledge)) return $result + ['passed' => false, 'needsAcknowledge' => !$blocking && $hasWarnings];
    contact_migration_tx($db, $actor, static function (array $record) use ($result): array {
        contact_migration_require($record, 7, ['locked']);
        return ['Intégrité contrôlée', 7, $result, null, 8];
    });
    return $result + ['passed' => true];
}

// ---- 8. Activation, 9. functional checks, 10. reopening ----------------------------------------

function contact_migration_activate(PDO $db, array $actor): array
{
    return contact_migration_tx($db, $actor, static function (array $record) use ($db): array {
        contact_migration_require($record, 8, ['locked']);
        contact_excel_lock($db);
        $source = contact_snapshot_require_reconciled($db);
        $meta = $db->query('SELECT source_sha256 FROM migration_admin_metadata_v1 WHERE id=1')->fetchColumn();
        if (!is_string($meta) || !hash_equals($source['sha'], $meta)
            || contact_migration_count($db, 'SELECT indexed_rows FROM migration_contact_index_ready_v1 WHERE id=1') !== $source['count']
            || contact_excel_stale($db) !== 0) {
            throw new ContactSqlProtected('État préparé incohérent : activation refusée.');
        }
        return ['Stockage SQL activé (vérification administrateurs)', 8, ['contacts' => $source['count']], 'verifying', 9, ['phase' => 'verifying']];
    });
}

function contact_migration_functional(PDO $db, array $actor): array
{
    $record = contact_migration_record($db);
    contact_migration_require($record, 9, ['verifying']);
    $probes = [];
    $probe = static function (string $label, callable $fn) use (&$probes): void {
        try {
            $probes[] = ['label' => $label, 'ok' => true, 'detail' => (string)$fn()];
        } catch (Throwable $e) {
            $probes[] = ['label' => $label, 'ok' => false, 'detail' => $e->getMessage()];
        }
    };
    $meta = null;
    $first = null;
    $probe('Stockage SQL prêt', static function () use ($db) { contact_screen_ready($db); return 'oui'; });
    $probe('Métadonnées', static function () use ($db, &$meta) {
        $meta = contact_screen_state($db)['state'];
        return count($meta).' collections';
    });
    $probe('Première page de contacts', static function () use ($db, &$meta, &$first) {
        $page = contact_screen_page($db, ['perPage' => 50, 'page' => 1], $meta ?? []);
        $first = $page['rows'][0]['linkId'] ?? null;
        return $page['total'].' fiches visibles, '.$page['people'].' personnes';
    });
    $probe('Ouverture d’une fiche par identifiant', static function () use ($db, &$first) {
        if (!is_string($first)) return 'aucune fiche identifiable';
        if (count(contact_screen_lookup($db, [$first])) !== 1) throw new RuntimeException('Fiche introuvable.');
        return $first;
    });
    $probe('Recherche par nom', static function () use ($db, &$meta) {
        return contact_screen_page($db, ['perPage' => 10, 'page' => 1, 'q' => 'a'], $meta ?? [])['total'].' résultats';
    });
    $probe('Listes enregistrées', static function () use ($db, &$meta) {
        $n = 0;
        foreach ($meta['savedContactSearches'] ?? [] as $list) {
            if (!is_array($list) || !is_string($list['id'] ?? null)) continue;
            contact_screen_page($db, ['perPage' => 1, 'page' => 1, 'savedListId' => $list['id'], 'includeDeceased' => true], $meta);
            ++$n;
        }
        return $n.' liste(s) compilée(s)';
    });
    $probe('Mots-clés', static function () use ($db) {
        return contact_migration_count($db, 'SELECT COUNT(DISTINCT keyword_id) FROM migration_contact_keyword_v1').' mots-clés';
    });
    $probe('Index d’identité à jour', static function () use ($db) {
        $stale = contact_excel_stale($db);
        if ($stale !== 0) throw new RuntimeException($stale.' fiche(s) à indexer.');
        return 'oui';
    });
    $passed = !array_filter($probes, static fn($p) => !$p['ok']);
    if ($passed) {
        contact_migration_tx($db, $actor, static function (array $record) use ($probes): array {
            contact_migration_require($record, 9, ['verifying']);
            return ['Contrôles fonctionnels réussis', 9, ['probes' => $probes], null, 10];
        });
    }
    return ['probes' => $probes, 'passed' => $passed];
}

function contact_migration_reopen(PDO $db, array $actor): array
{
    return contact_migration_tx($db, $actor, static function (array $record): array {
        contact_migration_require($record, 10, ['verifying']);
        return ['Écritures rouvertes sur SQL', 10, ['reopenedAt' => gmdate('c')], 'active', null, ['phase' => 'active']];
    });
}

/** Back to the historical JSON before reopening. SQL writes made during verification are discarded. */
function contact_migration_rollback(PDO $db, array $actor): array
{
    return contact_migration_tx($db, $actor, static function (array $record): array {
        if (!in_array($record['phase'], ['locked', 'verifying'], true)) throw new ContactSqlProtected('Retour arrière impossible dans la phase « '.$record['phase'].' ».');
        return ['Retour au JSON historique', null, null, 'legacy', 2, ['phase' => 'legacy']];
    });
}

function contact_migration_dispatch(PDO $db, array $input, array $actor): array
{
    $action = $input['action'] ?? '';
    switch ($action) {
        case 'preconditions': return contact_migration_preconditions($db, $actor);
        case 'prepare': return contact_migration_prepare($db, $actor);
        case 'lock': return contact_migration_lock($db, $actor);
        case 'catchup': return contact_migration_catchup($db, $actor);
        case 'index-rows': return contact_migration_index_rows($db, $input);
        case 'index-reset': return contact_migration_index_reset($db);
        case 'index-load': return contact_migration_index_load($db, $input);
        case 'index-finish': return contact_migration_index_finish($db, $actor);
        case 'metadata': return contact_migration_metadata($db, $actor);
        case 'integrity': return contact_migration_integrity($db, $actor, ($input['acknowledge'] ?? false) === true);
        case 'activate': return contact_migration_activate($db, $actor);
        case 'functional': return contact_migration_functional($db, $actor);
        case 'reopen': return contact_migration_reopen($db, $actor);
        case 'rollback':
            if (($input['confirm'] ?? '') !== 'ANNULER') throw new InvalidArgumentException('Confirmation attendue : ANNULER.');
            return contact_migration_rollback($db, $actor);
    }
    throw new InvalidArgumentException('Action de migration inconnue.');
}

function contact_migration_http(): void
{
    header('Cache-Control: private, no-store');
    $actor = require_user();
    if (!can_administer($actor)) json_response(['ok' => false, 'error' => 'Migration réservée aux administrateurs.'], 403);
    if (empty($_SESSION['sql_migration_csrf'])) $_SESSION['sql_migration_csrf'] = bin2hex(random_bytes(32));
    $token = $_SESSION['sql_migration_csrf'];
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $db = db();
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') json_response(['ok' => true, 'csrf' => $token] + contact_migration_status($db));
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') json_response(['ok' => false, 'error' => 'Méthode non autorisée.'], 405);
        if (!is_string($_SERVER['HTTP_X_SQL_MIGRATION_TOKEN'] ?? null) || !hash_equals($token, $_SERVER['HTTP_X_SQL_MIGRATION_TOKEN'])) {
            json_response(['ok' => false, 'error' => 'Jeton de session invalide.'], 403);
        }
        $raw = file_get_contents('php://input', false, null, 0, 33554433);
        if ($raw === false || strlen($raw) > 33554432) json_response(['ok' => false, 'error' => 'Requête trop volumineuse.'], 413);
        $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($input)) throw new InvalidArgumentException('Requête invalide.');
        @set_time_limit(0);
        try { $db->exec('SET SESSION max_statement_time=0'); } catch (Throwable $e) { /* not granted: keep the server limit */ }
        $result = contact_migration_dispatch($db, $input, $actor);
        json_response(['ok' => true, 'result' => $result] + (($input['action'] ?? '') === 'index-load' ? [] : contact_migration_status($db)));
    } catch (ContactSqlProtected | ContactSqlRevisionConflict $e) {
        json_response(['ok' => false, 'error' => $e->getMessage()], 409);
    } catch (InvalidArgumentException | JsonException $e) {
        json_response(['ok' => false, 'error' => $e->getMessage()], 400);
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('sql-migration: '.$e->getMessage());
        json_response(['ok' => false, 'error' => 'Étape interrompue : '.$e->getMessage()], 500);
    }
}
