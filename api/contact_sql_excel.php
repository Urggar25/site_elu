<?php
declare(strict_types=1);

require_once __DIR__.'/contact_sql_bulk.php';

/*
 * Update and creation of SQL contacts from an Excel/CSV file ("Mise à jour de fiches").
 *
 * Matching reuses the identity key of bulk-contact-update.js (bulkKey / bulkContactKey):
 * [normalized name, normalized first given name, normalized city | birth date], computed for
 * lastName, usageName and birthName. The same derived index also carries the commune keys of
 * institutions.js / adjoint-import.js and the institution links, so the institution screens
 * never need the whole base either. It stores SHA-256("mode|key") per contact with
 * the revision it was computed from. Any missing or stale entry is recomputed under the index lock
 * before a lookup or a write, so the index can never hide an existing contact.
 *
 * Writes run in bounded batches, each one atomic, receipted, journaled and verified. A revision
 * changed since the preview, or a homonym created meanwhile, rejects the whole batch: nothing is
 * merged, overwritten or created on a guess.
 */

const CONTACT_EXCEL_REFRESH = 5000;
const CONTACT_EXCEL_MATCH_KEYS = 1000;
const CONTACT_EXCEL_APPLY = 250;
// JavaScript \s (String.prototype.trim and /\s/), spelled out so PCRE matches the same set.
const CONTACT_EXCEL_WS = '\t\n\x{0B}\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';
const CONTACT_EXCEL_SCHEMA = [
    'CREATE TABLE IF NOT EXISTS migration_contact_identity_state_v2 (
        ordinal BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        revision BIGINT UNSIGNED NOT NULL,
        FOREIGN KEY (ordinal) REFERENCES migration_contacts_work_v1(ordinal)
    ) ENGINE=InnoDB',
    'CREATE TABLE IF NOT EXISTS migration_contact_identity_v2 (
        key_hash BINARY(32) NOT NULL,
        ordinal BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY (key_hash, ordinal),
        KEY identity_ordinal (ordinal),
        FOREIGN KEY (ordinal) REFERENCES migration_contacts_work_v1(ordinal)
    ) ENGINE=InnoDB',
];

/** Derived, rebuildable tables. DDL commits implicitly: never call inside a transaction. */
function contact_excel_schema(PDO $db): void
{
    if ($db->inTransaction()) throw new LogicException('Schéma à créer hors transaction.');
    foreach (CONTACT_EXCEL_SCHEMA as $ddl) $db->exec($ddl);
}

function contact_excel_require_intl(): void
{
    if (!class_exists('Normalizer')) throw new ContactSqlProtected('Extension PHP intl requise pour le rapprochement des fiches.');
}

/** String(value ?? "") as JavaScript writes it for the values found in a contact. */
function contact_excel_string($value): string
{
    if ($value === null) return '';
    if (is_bool($value)) return $value ? 'true' : 'false';
    if (is_array($value)) return array_is_list($value) ? implode(',', array_map('contact_excel_string', $value)) : '[object Object]';
    if (is_object($value)) return '[object Object]';
    return (string)$value;
}

function contact_excel_trim(string $value): string
{
    return preg_replace('/^['.CONTACT_EXCEL_WS.']+|['.CONTACT_EXCEL_WS.']+$/u', '', $value) ?? '';
}

/** bulkNormalize: NFD, combining marks U+0300-U+036F removed, lower case, [a-z0-9] words. */
function contact_excel_norm($value): string
{
    $text = contact_excel_string($value);
    if ($text === '') return '';
    $text = Normalizer::normalize($text, Normalizer::FORM_D);
    if (!is_string($text)) return '';
    $text = preg_replace('/[\x{0300}-\x{036F}]/u', '', $text) ?? '';
    // Only ASCII letters and digits survive below, so an ASCII lower-casing is equivalent.
    $text = preg_replace('/[^a-z0-9]+/', ' ', strtolower($text)) ?? '';
    return trim($text, ' ');
}

/** bulkFirstGivenName: only the first given name of an electoral list is kept. */
function contact_excel_first_given($value): string
{
    $parts = preg_split('/[,;'.CONTACT_EXCEL_WS.']+/u', contact_excel_trim(contact_excel_string($value)));
    return is_array($parts) ? (string)($parts[0] ?? '') : '';
}

/** bulkDate: Excel serial, dd/mm/yyyy or ISO prefix; anything else is no date. */
function contact_excel_date($value): string
{
    $raw = contact_excel_trim(contact_excel_string($value));
    if (is_int($value) || is_float($value) || preg_match('/^\d{5}(\.\d+)?$/D', $raw)) {
        $n = is_int($value) || is_float($value) ? (float)$value : (float)$raw;
        if ($n > 10000 && $n < 100000) {
            return (new DateTimeImmutable('1899-12-30', new DateTimeZone('UTC')))->modify('+'.(int)floor($n).' days')->format('Y-m-d');
        }
    }
    if (preg_match('/^(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})$/D', $raw, $m)) return $m[3].'-'.str_pad($m[2], 2, '0', STR_PAD_LEFT).'-'.str_pad($m[1], 2, '0', STR_PAD_LEFT);
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $raw, $m)) return $m[1].'-'.str_pad($m[2], 2, '0', STR_PAD_LEFT).'-'.str_pad($m[3], 2, '0', STR_PAD_LEFT);
    return '';
}

function contact_excel_key($name, $first, $third, string $mode): string
{
    $a = contact_excel_norm($name);
    $b = contact_excel_norm(contact_excel_first_given($first));
    $c = $mode === 'birth' ? contact_excel_date($third) : contact_excel_norm($third);
    return $a !== '' && $b !== '' && $c !== '' ? json_encode([$a, $b, $c], JSON_THROW_ON_ERROR) : '';
}

function contact_excel_truthy($value): bool
{
    return !($value === null || $value === false || $value === '' || $value === 0 || $value === 0.0);
}

/** bulkContactKey: one key per distinct name among lastName, usageName and birthName. */
function contact_excel_contact_keys(array $contact, string $mode): array
{
    $third = $mode === 'birth' ? ($contact['birthDate'] ?? null) : ($contact['city'] ?? null);
    $keys = [];
    foreach (['lastName', 'usageName', 'birthName'] as $field) {
        if (!contact_excel_truthy($contact[$field] ?? null)) continue;
        $key = contact_excel_key($contact[$field], $contact['firstName'] ?? null, $third, $mode);
        if ($key !== '') $keys[$key] = true;
    }
    return array_keys($keys);
}

function contact_excel_hash(string $mode, string $key): string
{
    return hash('sha256', $mode.'|'.$key);
}

function contact_excel_mode($mode): string
{
    if ($mode !== 'city' && $mode !== 'birth') throw new InvalidArgumentException('Critère de rapprochement invalide.');
    return $mode;
}

function contact_excel_lock(PDO $db): void
{
    if (!$db->query('SELECT id FROM migration_contact_index_lock_v1 WHERE id=1 FOR UPDATE')->fetchColumn()) throw new ContactSqlProtected('Index absent.');
}

function contact_excel_stale(PDO $db): int
{
    return (int)$db->query('SELECT COUNT(*) FROM migration_contacts_work_v1 c LEFT JOIN migration_contact_identity_state_v2 st ON st.ordinal=c.ordinal
        WHERE st.ordinal IS NULL OR st.revision<>c.revision')->fetchColumn();
}

/** cleanTown (institutions.js) and communeKey (adjoint-import.js): commune names without the trailing department. */
function contact_excel_town($city, string $pattern): string
{
    return contact_excel_truthy($city) ? contact_excel_norm(preg_replace($pattern, '', contact_excel_string($city)) ?? '') : '';
}

/** identity(v) of institutions.js: first name and last (or usage) name. */
function contact_excel_identity(array $contact): string
{
    $pick = static function(array $fields) use ($contact): string {
        foreach ($fields as $field) if (contact_excel_truthy($contact[$field] ?? null)) return contact_excel_string($contact[$field]);
        return '';
    };
    return contact_excel_norm($pick(['firstName']).' '.$pick(['lastName', 'usageName']));
}

/** Every derived key of a contact, as [mode, key] pairs. */
function contact_excel_all_keys(array $contact): array
{
    $out = [];
    foreach (['city', 'birth'] as $mode) foreach (contact_excel_contact_keys($contact, $mode) as $key) $out[$mode.'|'.$key] = [$mode, $key];
    $town = contact_excel_town($contact['city'] ?? null, '/['.CONTACT_EXCEL_WS.']*\([0-9]+\)['.CONTACT_EXCEL_WS.']*$/Du');
    if ($town !== '') {
        $out['town|'.$town] = ['town', $town];
        // identity() of institutions.js inside the same commune: homonym checks of the mayor migration.
        $identity = contact_excel_identity($contact);
        if ($identity !== '') $out['ident|'.$town.'|'.$identity] = ['ident', $town.'|'.$identity];
    }
    $commune = contact_excel_town($contact['city'] ?? null, '/['.CONTACT_EXCEL_WS.']*\(['.CONTACT_EXCEL_WS.']*[0-9]{2,5}['.CONTACT_EXCEL_WS.']*\)['.CONTACT_EXCEL_WS.']*$/Du');
    if ($commune !== '') {
        $out['commune|'.$commune] = ['commune', $commune];
        // fullNameKey(firstName, last) of adjoint-import.js, for each of the three names.
        $first = contact_excel_truthy($contact['firstName'] ?? null) ? contact_excel_string($contact['firstName']) : '';
        foreach (['lastName', 'usageName', 'birthName'] as $field) {
            $last = contact_excel_truthy($contact[$field] ?? null) ? contact_excel_string($contact[$field]) : '';
            $name = contact_excel_norm($first.' '.$last);
            $out['official|'.$commune.'|'.$name] = ['official', $commune.'|'.$name];
        }
    }
    $links = [$contact['institutionId'] ?? null];
    if (is_array($contact['mandates'] ?? null)) foreach ($contact['mandates'] as $mandate) if (is_array($mandate)) $links[] = $mandate['institutionId'] ?? null;
    foreach ($links as $link) if (is_string($link) && $link !== '' && strlen($link) <= 768) $out['inst|'.$link] = ['inst', $link];
    return array_values($out);
}

/** Recompute the identity keys of missing or stale rows (all of them, or the given ordinals). Caller holds the index lock. */
function contact_excel_refresh(PDO $db, int $limit, ?array $ordinals = null): int
{
    $sql = 'SELECT c.ordinal,c.revision,c.payload FROM migration_contacts_work_v1 c LEFT JOIN migration_contact_identity_state_v2 st ON st.ordinal=c.ordinal
        WHERE (st.ordinal IS NULL OR st.revision<>c.revision)';
    $args = [];
    if ($ordinals !== null) {
        if (!$ordinals) return 0;
        $sql .= ' AND c.ordinal IN '.contact_bulk_in();
        $args[] = contact_bulk_ints($ordinals);
    }
    $rows = contact_lifecycle_statement($db, $sql.' ORDER BY c.ordinal LIMIT '.max(1, $limit), $args)->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return 0;
    $entries = [];
    $states = [];
    $ids = [];
    foreach ($rows as $row) {
        $ordinal = (int)$row['ordinal'];
        $ids[] = $ordinal;
        $states[] = ['o' => $ordinal, 'r' => (int)$row['revision']];
        $contact = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($contact)) $contact = [];
        foreach (contact_excel_all_keys($contact) as [$mode, $key]) {
            $hash = contact_excel_hash($mode, $key);
            $entries[$ordinal.':'.$hash] = ['o' => $ordinal, 'h' => $hash];
        }
    }
    contact_lifecycle_statement($db, 'DELETE FROM migration_contact_identity_v2 WHERE ordinal IN '.contact_bulk_in(), [contact_bulk_ints($ids)]);
    foreach (array_chunk(array_values($entries), 5000) as $part) {
        contact_lifecycle_statement($db, "INSERT INTO migration_contact_identity_v2 (key_hash,ordinal)
            SELECT UNHEX(j.h),j.o FROM JSON_TABLE(?, '$[*]' COLUMNS (o BIGINT UNSIGNED PATH '$.o', h CHAR(64) PATH '$.h')) j", [json_encode($part, JSON_THROW_ON_ERROR)]);
    }
    contact_lifecycle_statement($db, "INSERT INTO migration_contact_identity_state_v2 (ordinal,revision)
        SELECT j.o,j.r FROM JSON_TABLE(?, '$[*]' COLUMNS (o BIGINT UNSIGNED PATH '$.o', r BIGINT UNSIGNED PATH '$.r')) j
        ON DUPLICATE KEY UPDATE revision=VALUES(revision)", [json_encode($states, JSON_THROW_ON_ERROR)]);
    return count($rows);
}

/** Refresh what remains to refresh, or refuse if the index was never prepared. */
function contact_excel_fresh(PDO $db): void
{
    if (contact_excel_stale($db) > CONTACT_EXCEL_REFRESH) throw new ContactSqlProtected('Index d’identité à préparer : relancez la prévisualisation.');
    contact_excel_refresh($db, CONTACT_EXCEL_REFRESH);
    if (contact_excel_stale($db) !== 0) throw new RuntimeException('Index d’identité non vérifié.');
}

/** One step of the restartable identity index build. */
function contact_excel_prepare(PDO $db, array $input, array $actor): array
{
    if (!can_collaborate($actor)) throw new ContactSqlProtected('Action non autorisée.');
    contact_excel_require_intl();
    contact_screen_ready($db);
    contact_excel_schema($db);
    $db->beginTransaction();
    try {
        contact_excel_lock($db);
        $indexed = contact_excel_refresh($db, CONTACT_EXCEL_REFRESH);
        $remaining = contact_excel_stale($db);
        $total = (int)$db->query('SELECT COUNT(*) FROM migration_contacts_work_v1')->fetchColumn();
        $db->commit();
        return ['indexed' => $indexed, 'remaining' => $remaining, 'total' => $total];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Fields returned with a match: what the preview compares, displays and keys on. */
function contact_excel_fields($requested, array $metadata): array
{
    $base = ['firstName', 'lastName', 'usageName', 'birthName', 'city', 'birthDate', 'postalCode', 'streetNumber', 'streetName', 'streetNameFull', 'keywords', 'tags', 'deathDateApprox'];
    if (!is_array($requested) || !array_is_list($requested) || count($requested) > 200) throw new InvalidArgumentException('Colonnes invalides.');
    $allowed = contact_screen_fields($metadata);
    foreach ($requested as $field) {
        if (!is_string($field)) throw new InvalidArgumentException('Colonne invalide.');
        if (isset($allowed[$field])) $base[] = $field;
    }
    return array_values(array_unique($base));
}

/** Existing persons carrying each identity key, with their membership in the chosen perimeter. */
function contact_excel_match(PDO $db, array $input, array $actor): array
{
    if (!can_collaborate($actor)) throw new ContactSqlProtected('Action non autorisée.');
    $mode = contact_excel_mode($input['mode'] ?? null);
    $keys = $input['keys'] ?? null;
    if (!is_array($keys) || !array_is_list($keys) || count($keys) > CONTACT_EXCEL_MATCH_KEYS) throw new InvalidArgumentException('Lot de clés invalide.');
    $byHash = [];
    foreach ($keys as $key) {
        if (!is_string($key) || $key === '' || strlen($key) > 3000) throw new InvalidArgumentException('Clé invalide.');
        $byHash[contact_excel_hash($mode, $key)] = $key;
    }
    contact_excel_require_intl();
    contact_screen_ready($db);
    contact_excel_schema($db);
    $db->beginTransaction();
    try {
        contact_excel_lock($db);
        contact_excel_fresh($db);
        $meta = contact_screen_state($db);
        $fields = array_flip(contact_excel_fields($input['fields'] ?? [], $meta['state']));
        $plan = contact_screen_plan(contact_bulk_scope_filters($input['scope'] ?? null), $meta['state']);
        $scopeCount = (int)contact_lifecycle_statement($db, 'SELECT COUNT(*)'.$plan['from'], $plan['args'])->fetchColumn();
        $rows = $byHash ? contact_lifecycle_statement($db, "SELECT LOWER(HEX(x.key_hash)) AS h,c.ordinal,c.revision,c.contact_id,c.payload
            FROM JSON_TABLE(?, '$[*]' COLUMNS (h CHAR(64) PATH '$')) j
            JOIN migration_contact_identity_v2 x ON x.key_hash=UNHEX(j.h)
            JOIN migration_contacts_work_v1 c ON c.ordinal=x.ordinal AND c.retired=0
            JOIN migration_contact_search_v1 s ON s.ordinal=c.ordinal AND s.institution=0
            ORDER BY c.ordinal", [json_encode(array_keys($byHash), JSON_THROW_ON_ERROR)])->fetchAll(PDO::FETCH_ASSOC) : [];
        $ordinals = array_values(array_unique(array_map(static fn($r) => (int)$r['ordinal'], $rows)));
        $inScope = [];
        foreach (array_chunk($ordinals, 5000) as $chunk) {
            foreach (contact_lifecycle_statement($db, 'SELECT c.ordinal'.$plan['from'].' AND c.ordinal IN '.contact_bulk_in(),
                array_merge($plan['args'], [contact_bulk_ints($chunk)]))->fetchAll(PDO::FETCH_COLUMN) as $ordinal) $inScope[(int)$ordinal] = true;
        }
        $matches = [];
        $contacts = [];
        foreach ($rows as $row) {
            $ordinal = (int)$row['ordinal'];
            $key = $byHash[$row['h']] ?? null;
            $full = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            // Never trust the derived index alone: the key must still be one of the contact's keys.
            if ($key === null || !is_array($full) || !in_array($key, contact_excel_contact_keys($full, $mode), true)) throw new RuntimeException('Index d’identité incohérent.');
            if (!isset($contacts[$ordinal])) {
                $object = json_decode($row['payload'], false, 512, JSON_THROW_ON_ERROR);
                $subset = new stdClass();
                foreach (get_object_vars($object) as $field => $value) if (isset($fields[$field])) $subset->$field = $value;
                $contacts[$ordinal] = ['ordinal' => (string)$ordinal, 'revision' => (string)$row['revision'], 'historicalId' => $row['contact_id'],
                    'inScope' => isset($inScope[$ordinal]), 'contact' => $subset];
            }
            $matches[] = ['key' => $key, 'ordinal' => (string)$ordinal];
        }
        $db->commit();
        return ['scopeCount' => $scopeCount, 'matches' => $matches, 'contacts' => array_values($contacts)];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * Normalize a patch as contact_screen_mutate does (keywords, death keyword, identity aliases)
 * and as bulkCommit does (usage name following the last name).
 */
function contact_excel_patch($changes, array $allowed, array $original, array &$labels, string $now): array
{
    if (!is_array($changes) || !$changes || array_is_list($changes) || count($changes) > 150) throw new InvalidArgumentException('Modifications invalides.');
    $patch = [];
    foreach ($changes as $field => $value) {
        $field = (string)$field;
        if ($field === 'tags') continue;
        if (!isset($allowed[$field])) throw new ContactSqlProtected('Champ non modifiable : '.$field.'.');
        contact_screen_value($value);
        $patch[$field] = $value;
    }
    if (array_key_exists('keywords', $patch)) {
        if (!is_array($patch['keywords']) || !array_is_list($patch['keywords'])) throw new InvalidArgumentException('Mots-clés invalides.');
        $out = [];
        $slugs = [];
        foreach ($patch['keywords'] as $label) {
            if (!is_string($label)) throw new InvalidArgumentException('Mot-clé invalide.');
            $label = trim($label);
            $slug = contact_screen_slug($label);
            if ($label === '' || $slug === 'item' || isset($slugs[$slug])) continue;
            if (strlen($slug) > 768) throw new InvalidArgumentException('Mot-clé trop long.');
            $slugs[$slug] = true;
            $out[] = $label;
        }
        if (isset($slugs['deces'])) $out = ['décès'];
        else $patch['deathDateApprox'] = '';
        $patch['keywords'] = $out;
        $patch['tags'] = $out;
        foreach ($out as $label) $labels[contact_screen_slug($label)] = $label;
    }
    if (array_key_exists('lastName', $patch) && !array_key_exists('usageName', $patch)
        && contact_excel_norm($original['usageName'] ?? '') === contact_excel_norm($original['lastName'] ?? '')) {
        $patch['usageName'] = $patch['lastName'];
    }
    foreach (['firstName' => ['prenom'], 'lastName' => ['nom'], 'usageName' => ['nomDusage'], 'birthName' => ['nomDeNaissance'], 'birthDate' => ['dateNaissance', 'dateDeNaissance']] as $key => $aliases) {
        if (array_key_exists($key, $patch)) foreach ($aliases as $alias) if (array_key_exists($alias, $original)) $patch[$alias] = $patch[$key];
    }
    $patch['updatedAt'] = $now;
    return $patch;
}

/** JSON_SET the patch on one row at its expected revision, then derived columns and keyword index. */
function contact_excel_write(PDO $db, int $ordinal, int $expected, array $patch): void
{
    $clauses = [];
    $bind = [];
    foreach ($patch as $key => $value) {
        $clauses[] = "?,JSON_EXTRACT(?,'$')";
        $bind[] = '$."'.$key.'"';
        $bind[] = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
    array_push($bind, $ordinal, $expected);
    $stmt = contact_lifecycle_statement($db, 'UPDATE migration_contacts_work_v1 SET payload=JSON_SET(payload,'.implode(',', $clauses).'),revision=revision+1 WHERE ordinal=? AND revision=? AND retired=0', $bind);
    if ($stmt->rowCount() !== 1) throw new ContactSqlRevisionConflict('Écriture non vérifiée.');
    contact_lifecycle_statement($db, "UPDATE migration_contacts_work_v1 SET first_name=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.firstName')),255),
        last_name=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.lastName')),255),city=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.city')),255) WHERE ordinal=?", [$ordinal]);
    if (array_key_exists('keywords', $patch)) {
        $slugs = [];
        foreach ($patch['keywords'] as $label) $slugs[contact_screen_slug($label)] = true;
        contact_lifecycle_statement($db, 'DELETE FROM migration_contact_keyword_v1 WHERE ordinal=?', [$ordinal]);
        foreach (array_keys($slugs) as $slug) contact_lifecycle_statement($db, 'INSERT INTO migration_contact_keyword_v1 (ordinal,keyword_id) VALUES (?,?)', [$ordinal, (string)$slug]);
        contact_lifecycle_statement($db, 'UPDATE migration_contact_search_v1 SET deceased=? WHERE ordinal=?', [(int)isset($slugs['deces']), $ordinal]);
    }
    $saved = json_decode((string)contact_lifecycle_statement($db, 'SELECT payload FROM migration_contacts_work_v1 WHERE ordinal=? AND revision=?', [$ordinal, $expected + 1])->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($saved)) throw new RuntimeException('Fiche non vérifiée.');
    foreach ($patch as $key => $value) if (!array_key_exists($key, $saved) || $saved[$key] !== $value) throw new RuntimeException('Champ non vérifié : '.$key.'.');
}

function contact_excel_label(array $contact): string
{
    $name = trim(contact_excel_string($contact['firstName'] ?? '').' '.contact_excel_string($contact['lastName'] ?? ''));
    return $name !== '' ? $name : 'sans nom';
}

/** Apply one batch of the confirmed preview: updates at their previewed revision, creations of absent identities. */
function contact_excel_apply(PDO $db, array $input, array $actor): array
{
    if (!can_collaborate($actor)) throw new ContactSqlProtected('Action non autorisée.');
    $mode = contact_excel_mode($input['mode'] ?? null);
    $receipt = contact_bulk_receipt($input);
    $items = $input['items'] ?? [];
    $creates = $input['creates'] ?? [];
    if (!is_array($items) || !array_is_list($items) || !is_array($creates) || !array_is_list($creates)) throw new InvalidArgumentException('Lot invalide.');
    $size = count($items) + count($creates);
    if ($size < 1 || $size > CONTACT_EXCEL_APPLY) throw new InvalidArgumentException('Lot invalide.');
    $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    contact_excel_require_intl();
    contact_screen_ready($db);
    contact_excel_schema($db);
    $db->beginTransaction();
    try {
        $meta = contact_bulk_lock($db);
        if (contact_bulk_replayed($db, $receipt, 'bulk-update', $hash)) {$db->commit(); return ['replayed' => true];}
        contact_excel_fresh($db);
        $allowed = contact_screen_fields($meta['state']);
        $now = gmdate('c');
        $labels = [];
        $touched = [];
        foreach ($items as $item) {
            if (!is_array($item)) throw new InvalidArgumentException('Modification invalide.');
            $ordinal = contact_sql_pos($item['ordinal'] ?? null, 'ordinal', 1, PHP_INT_MAX);
            $expected = contact_sql_pos($item['revision'] ?? null, 'revision', 1, PHP_INT_MAX - 1);
            if (isset($touched[$ordinal])) throw new InvalidArgumentException('Fiche répétée dans le lot.');
            $before = contact_lifecycle_record($db, $ordinal);
            $original = $before ? json_decode($before['payload'], true, 512, JSON_THROW_ON_ERROR) : null;
            if (!$before || (int)$before['retired'] !== 0 || (int)$before['revision'] !== $expected || !is_array($original)) {
                throw new ContactSqlRevisionConflict('La fiche '.($original ? '« '.contact_excel_label($original).' » ' : '').'a été modifiée ou supprimée depuis la prévisualisation.');
            }
            if ((int)contact_lifecycle_statement($db, 'SELECT institution FROM migration_contact_search_v1 WHERE ordinal=?', [$ordinal])->fetchColumn() !== 0) throw new ContactSqlProtected('Fiche institutionnelle non modifiable ici.');
            $patch = contact_excel_patch($item['changes'] ?? null, $allowed, $original, $labels, $now);
            contact_lifecycle_statement($db, "INSERT INTO migration_contacts_journal_v1 (ordinal,before_revision,before_payload,after_payload_sha256) VALUES (?,?,?,REPEAT('0',64))", [$ordinal, $expected, $before['payload']]);
            contact_excel_write($db, $ordinal, $expected, $patch);
            $touched[$ordinal] = true;
        }
        if ($touched) contact_bulk_journal_after($db, array_keys($touched));
        $created = [];
        foreach ($creates as $entry) {
            if (!is_array($entry)) throw new InvalidArgumentException('Création invalide.');
            $patch = contact_excel_patch($entry['fields'] ?? null, $allowed, [], $labels, $now);
            $keys = contact_excel_contact_keys($patch, $mode);
            if (!$keys) throw new ContactSqlProtected('Identité incomplète pour « '.contact_excel_label($patch).' ».');
            $homonym = contact_lifecycle_statement($db, "SELECT c.ordinal FROM JSON_TABLE(?, '$[*]' COLUMNS (h CHAR(64) PATH '$')) j
                JOIN migration_contact_identity_v2 x ON x.key_hash=UNHEX(j.h)
                JOIN migration_contacts_work_v1 c ON c.ordinal=x.ordinal AND c.retired=0
                JOIN migration_contact_search_v1 s ON s.ordinal=c.ordinal AND s.institution=0 LIMIT 1",
                [json_encode(array_map(static fn($k) => contact_excel_hash($mode, $k), $keys), JSON_THROW_ON_ERROR)])->fetchColumn();
            if ($homonym !== false) throw new ContactSqlRevisionConflict('Une fiche « '.contact_excel_label($patch).' » existe déjà : relancez la prévisualisation.');
            $id = 'SQL_'.strtoupper(bin2hex(random_bytes(16)));
            $payload = array_merge(['id' => $id, 'createdAt' => $now, 'comments' => [], 'category' => 'autre', 'keywords' => [], 'tags' => []], $patch);
            $payload['id'] = $id;
            contact_lifecycle_statement($db, 'INSERT INTO migration_contacts_work_v1 (contact_id,payload) VALUES (?,?)',
                [$id, json_encode((object)$payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            $ordinal = (int)$db->lastInsertId();
            $slugs = [];
            foreach ($payload['keywords'] as $label) if (is_string($label) && contact_screen_slug($label) !== 'item') $slugs[contact_screen_slug($label)] = true;
            contact_lifecycle_statement($db, 'INSERT INTO migration_contact_search_v1 (ordinal,institution,deceased) VALUES (?,0,?)', [$ordinal, (int)isset($slugs['deces'])]);
            contact_lifecycle_statement($db, 'INSERT INTO migration_contact_alias_v1 (ordinal,alias_id) VALUES (?,?)', [$ordinal, $id]);
            foreach (array_keys($slugs) as $slug) contact_lifecycle_statement($db, 'INSERT INTO migration_contact_keyword_v1 (ordinal,keyword_id) VALUES (?,?)', [$ordinal, (string)$slug]);
            contact_lifecycle_statement($db, "UPDATE migration_contacts_work_v1 SET first_name=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.firstName')),255),
                last_name=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.lastName')),255),city=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.city')),255) WHERE ordinal=?", [$ordinal]);
            $saved = json_decode((string)contact_lifecycle_statement($db, 'SELECT payload FROM migration_contacts_work_v1 WHERE ordinal=? AND revision=1 AND retired=0', [$ordinal])->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($saved)) throw new RuntimeException('Création non vérifiée.');
            foreach ($payload as $key => $value) if (!array_key_exists($key, $saved) || $saved[$key] !== $value) throw new RuntimeException('Création non vérifiée : '.$key.'.');
            // Index the new identity at once: a homonym later in the batch is then refused.
            contact_excel_refresh($db, 10, [$ordinal]);
            $created[] = $ordinal;
        }
        $changed = array_merge(array_keys($touched), $created);
        contact_excel_refresh($db, count($changed) + 1, $changed);
        if (contact_excel_stale($db) !== 0) throw new RuntimeException('Index d’identité non vérifié.');
        $before = $meta['object'];
        $after = json_decode(json_encode($before, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $registry = isset($after->contactKeywords) && is_array($after->contactKeywords) ? $after->contactKeywords : [];
        $known = [];
        foreach ($registry as $word) {
            if ($word instanceof stdClass) $known[contact_screen_slug((string)($word->id ?? $word->label ?? ''))] = true;
            elseif (is_string($word)) $known[contact_screen_slug($word)] = true;
        }
        foreach ($labels as $slug => $label) {
            if ($slug === 'item' || isset($known[$slug])) continue;
            $registry[] = (object)['id' => (string)$slug, 'label' => $label, 'color' => '#708199'];
            $known[$slug] = true;
        }
        $after->contactKeywords = $registry;
        $version = contact_bulk_save_metadata($db, $before, $after, $actor, 'mise a jour massive', 'mise a jour de fiches',
            contact_bulk_fmt(count($touched)).' fiche(s) modifiée(s), '.contact_bulk_fmt(count($created)).' créée(s) depuis un fichier');
        contact_bulk_record_receipt($db, $receipt, 'bulk-update', $hash, $changed[0]);
        $db->commit();
        return ['updated' => count($touched), 'created' => count($created), 'version' => $version, 'replayed' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
