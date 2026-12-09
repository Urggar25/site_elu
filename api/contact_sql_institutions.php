<?php
declare(strict_types=1);

require_once __DIR__.'/contact_sql_excel.php';

/*
 * Institutions (mairies) on SQL contacts: directory, mayor change, reorganisation of the
 * historical institutional records and import of mayors / deputies.
 *
 * Reads go through the derived index of contact_sql_excel.php (commune, identity, official name
 * and institution keys), so no screen loads the whole base. Writes are one transaction per user
 * action: contact patches at their previewed revision, creations, and the institutions collection,
 * whose items are replaced only if unchanged since they were read. A reference to a contact is
 * always a unique historical alias; an ambiguous or missing one is refused, never guessed.
 */

const CONTACT_INST_FIELDS = ['id', 'firstName', 'lastName', 'usageName', 'birthName', 'city', 'postalCode', 'organization', 'role', 'category',
    'email', 'phone', 'mobile', 'streetNumber', 'streetName', 'streetNameFull', 'keywords', 'tags', 'mandates', 'institutionId', 'entityType', 'birthDate'];
const CONTACT_INST_SCAN = 2000;
const CONTACT_INST_APPLY = 5000;

/** Persons (never retired, never institutions) with their unique link alias and the fields the screens use. */
function contact_inst_rows(PDO $db, string $join, string $where, array $args, string $tail = ''): array
{
    $rows = contact_lifecycle_statement($db, "SELECT c.ordinal,c.revision,c.payload,
        (SELECT CONVERT(a.alias_id USING utf8mb4) FROM migration_contact_alias_v1 a WHERE a.ordinal=c.ordinal
         AND NOT EXISTS (SELECT 1 FROM migration_contact_alias_v1 o WHERE o.alias_id=a.alias_id AND o.ordinal<>c.ordinal)
         ORDER BY (a.alias_id=c.contact_id) DESC,a.alias_id LIMIT 1) AS link_id
        FROM migration_contacts_work_v1 c JOIN migration_contact_search_v1 s ON s.ordinal=c.ordinal $join
        WHERE c.retired=0 AND s.institution=0 AND ($where) ORDER BY c.ordinal $tail", $args)->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $row) $out[(int)$row['ordinal']] = contact_inst_row($row);
    return $out;
}

function contact_inst_row(array $row): array
{
    $full = json_decode($row['payload'], false, 512, JSON_THROW_ON_ERROR);
    $subset = new stdClass();
    if ($full instanceof stdClass) foreach (CONTACT_INST_FIELDS as $field) if (property_exists($full, $field)) $subset->$field = $full->$field;
    // The id seen by the screens is the unique alias; a row without one can be displayed, not referenced.
    $subset->id = $row['link_id'] !== null ? (string)$row['link_id'] : 'sql-row:'.$row['ordinal'];
    return ['ordinal' => (string)$row['ordinal'], 'revision' => (string)$row['revision'], 'linkable' => $row['link_id'] !== null, 'contact' => $subset];
}

function contact_inst_hashes(array $pairs): string
{
    return json_encode(array_values(array_unique(array_map(static fn($p) => contact_excel_hash($p[0], $p[1]), $pairs))), JSON_THROW_ON_ERROR);
}

const CONTACT_INST_BY_KEY = "JOIN migration_contact_identity_v2 x ON x.ordinal=c.ordinal
    JOIN JSON_TABLE(?, '$[*]' COLUMNS (h CHAR(64) PATH '$')) hk ON x.key_hash=UNHEX(hk.h)";

/** Contacts through unique aliases (mayor, deputies). */
function contact_inst_by_alias(PDO $db, array $aliases): array
{
    $aliases = array_values(array_unique(array_filter($aliases, static fn($v) => is_string($v) && $v !== '' && strlen($v) <= 768)));
    if (!$aliases) return [];
    return contact_inst_rows($db, "JOIN migration_contact_alias_v1 al ON al.ordinal=c.ordinal
        JOIN JSON_TABLE(?, '$[*]' COLUMNS (ref VARCHAR(768) PATH '$')) j ON al.alias_id=BINARY j.ref",
        'NOT EXISTS (SELECT 1 FROM migration_contact_alias_v1 o WHERE o.alias_id=al.alias_id AND o.ordinal<>al.ordinal)', [json_encode($aliases, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
}

function contact_inst_find(array $state, string $id): ?array
{
    foreach ($state['institutions'] ?? [] as $item) if (is_array($item) && ($item['id'] ?? null) === $id) return $item;
    return null;
}

function contact_inst_begin(PDO $db, bool $lock): void
{
    contact_excel_require_intl();
    contact_screen_ready($db);
    contact_excel_schema($db);
    $db->beginTransaction();
    contact_excel_lock($db);
    contact_excel_fresh($db);
}

/** Everything the directory card of one institution needs. */
function contact_inst_directory(PDO $db, array $input, array $actor): array
{
    $id = $input['institutionId'] ?? null;
    if (!is_string($id) || $id === '' || strlen($id) > 300) throw new InvalidArgumentException('Institution invalide.');
    contact_inst_begin($db, false);
    try {
        $meta = contact_screen_state($db);
        $institution = contact_inst_find($meta['state'], $id);
        if (!$institution) throw new ContactSqlProtected('Institution introuvable.');
        $contacts = contact_inst_by_alias($db, array_merge([$institution['mayorContactId'] ?? null], is_array($institution['deputyContactIds'] ?? null) ? $institution['deputyContactIds'] : []));
        $contacts += contact_inst_rows($db, CONTACT_INST_BY_KEY, '1=1', [contact_inst_hashes([['inst', $id]])]);
        $town = contact_excel_town($institution['city'] ?? null, '/['.CONTACT_EXCEL_WS.']*\([0-9]+\)['.CONTACT_EXCEL_WS.']*$/Du');
        if ($town !== '') $contacts += contact_inst_rows($db, CONTACT_INST_BY_KEY, '1=1', [contact_inst_hashes([['town', $town]])], 'LIMIT 600');
        ksort($contacts);
        $db->commit();
        return ['institutionId' => $id, 'contacts' => array_values($contacts), 'version' => $meta['version']];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function contact_inst_norm($value): string
{
    return contact_excel_truthy($value) ? contact_excel_norm($value) : '';
}

/** values(v) of institutions.js: the keywords only. */
function contact_inst_values(array $v): array
{
    $raw = $v['keywords'] ?? null;
    if (is_array($raw) && array_is_list($raw)) return $raw;
    $text = contact_excel_truthy($raw) ? contact_excel_string($raw) : '';
    return array_values(array_filter(array_map('trim', preg_split('/[,;]/', $text) ?: []), static fn($x) => $x !== ''));
}

function contact_inst_display(array $v): string
{
    $parts = [];
    if (contact_excel_truthy($v['firstName'] ?? null)) $parts[] = contact_excel_string($v['firstName']);
    foreach (['lastName', 'usageName'] as $f) if (contact_excel_truthy($v[$f] ?? null)) {$parts[] = contact_excel_string($v[$f]); break;}
    if ($parts) return implode(' ', $parts);
    foreach (['organization', 'id'] as $f) if (contact_excel_truthy($v[$f] ?? null)) return contact_excel_string($v[$f]);
    return '';
}

/** candidateEvidence of institutions.js. */
function contact_inst_evidence(array $v): array
{
    $signals = [];
    $org = contact_inst_norm($v['organization'] ?? null);
    $role = contact_inst_norm($v['role'] ?? null);
    $label = contact_inst_norm(contact_inst_display($v));
    $mail = contact_inst_norm($v['email'] ?? null);
    $address = contact_inst_norm(implode(' ', array_map('contact_excel_string', array_filter([$v['streetNameFull'] ?? null, $v['streetName'] ?? null], 'contact_excel_truthy'))));
    if (preg_match('/\b(mairie|hotel de ville|commune de)\b/', $org)) $signals[] = 'organisation mairie';
    if (preg_match('/\b(mairie|hotel de ville)\b/', $label)) $signals[] = 'nom institutionnel';
    if (in_array(contact_inst_norm($v['category'] ?? null), ['institution', 'administration'], true)) $signals[] = 'catégorie institutionnelle';
    if (preg_match('/\b(secretariat de mairie|accueil mairie|service municipal|mairie de)\b/', $role)) $signals[] = 'fonction administrative';
    if (preg_match('/(^|[ ._-])mairie([ ._-]|$)/', $mail)) $signals[] = 'courriel mairie';
    if (preg_match('/\b(hotel de ville|place de la mairie|rue de la mairie)\b/', $address)) $signals[] = 'adresse mairie';
    return $signals;
}

function contact_inst_mayor_tagged(array $v): bool
{
    foreach (contact_inst_values($v) as $word) if (contact_inst_norm($word) === 'maire') return true;
    return contact_inst_norm($v['category'] ?? null) === 'maire';
}

/**
 * One page of the reorganisation analysis: institutional candidates, persons tagged mayor, and
 * the homonyms of each candidate in its commune. Together they are every record analyze() reads.
 */
function contact_inst_scan(PDO $db, array $input, array $actor): array
{
    if (!can_administer($actor)) throw new ContactSqlProtected('Réorganisation réservée aux administrateurs.');
    $after = contact_sql_pos($input['after'] ?? '0', 'after', 0, PHP_INT_MAX);
    contact_inst_begin($db, false);
    try {
        $rows = contact_lifecycle_statement($db, 'SELECT c.ordinal,c.payload FROM migration_contacts_work_v1 c JOIN migration_contact_search_v1 s ON s.ordinal=c.ordinal
            WHERE c.retired=0 AND s.institution=0 AND c.ordinal>? ORDER BY c.ordinal LIMIT '.CONTACT_INST_SCAN, [$after])->fetchAll(PDO::FETCH_ASSOC);
        $candidates = [];
        $idents = [];
        foreach ($rows as $row) {
            $contact = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($contact) || ($contact['entityType'] ?? null) === 'institution') continue;
            if (!contact_inst_evidence($contact) && !contact_inst_mayor_tagged($contact)) continue;
            $candidates[] = (int)$row['ordinal'];
            $town = contact_excel_town($contact['city'] ?? null, '/['.CONTACT_EXCEL_WS.']*\([0-9]+\)['.CONTACT_EXCEL_WS.']*$/Du');
            $identity = contact_excel_identity($contact);
            if ($town !== '' && $identity !== '') $idents[] = ['ident', $town.'|'.$identity];
        }
        $records = $candidates ? contact_inst_rows($db, '', 'c.ordinal IN '.contact_bulk_in(), [contact_bulk_ints($candidates)]) : [];
        if ($idents) $records += contact_inst_rows($db, CONTACT_INST_BY_KEY, '1=1', [contact_inst_hashes($idents)]);
        ksort($records);
        $result = ['records' => array_values($records), 'scanned' => count($rows), 'next' => count($rows) === CONTACT_INST_SCAN ? (string)end($rows)['ordinal'] : null];
        if ($after === 0) $result['people'] = (int)$db->query('SELECT COUNT(*) FROM migration_contacts_work_v1 c JOIN migration_contact_search_v1 s ON s.ordinal=c.ordinal WHERE c.retired=0 AND s.institution=0')->fetchColumn();
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Mayors / deputies import: current mayors of each commune and the persons named in the file. */
function contact_inst_officials(PDO $db, array $input, array $actor): array
{
    $items = $input['communes'] ?? null;
    if (!is_array($items) || !array_is_list($items) || count($items) > 300) throw new InvalidArgumentException('Communes invalides.');
    $communes = [];
    $names = [];
    foreach ($items as $item) {
        $commune = $item['commune'] ?? null;
        $list = $item['names'] ?? [];
        if (!is_string($commune) || $commune === '' || strlen($commune) > 300 || !is_array($list) || !array_is_list($list) || count($list) > 500) throw new InvalidArgumentException('Commune invalide.');
        $communes[] = ['commune', $commune];
        foreach ($list as $name) {
            if (!is_string($name) || strlen($name) > 600) throw new InvalidArgumentException('Nom invalide.');
            $names[] = ['official', $commune.'|'.$name];
        }
    }
    contact_inst_begin($db, false);
    try {
        $contacts = [];
        if ($communes) {
            // Superset by keyword index or category text, exact rule applied below.
            foreach (contact_inst_rows($db, CONTACT_INST_BY_KEY, "EXISTS (SELECT 1 FROM migration_contact_keyword_v1 k WHERE k.ordinal=c.ordinal AND k.keyword_id='maire')
                OR JSON_UNQUOTE(JSON_EXTRACT(c.payload,'$.category')) COLLATE utf8mb4_unicode_ci LIKE '%maire%'", [contact_inst_hashes($communes)]) as $ordinal => $row) {
                if (contact_inst_mayor_tagged(json_decode(json_encode($row['contact'], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR))) $contacts[$ordinal] = $row;
            }
        }
        foreach (array_chunk($names, 2000) as $chunk) $contacts += contact_inst_rows($db, CONTACT_INST_BY_KEY, '1=1', [contact_inst_hashes($chunk)]);
        ksort($contacts);
        $db->commit();
        return ['contacts' => array_values($contacts)];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** mandates: a short list of plain objects. */
function contact_inst_mandates($value): array
{
    if (!is_array($value) || !array_is_list($value) || count($value) > 100) throw new InvalidArgumentException('Mandats invalides.');
    foreach ($value as $mandate) {
        if (!is_array($mandate) || array_is_list($mandate) && $mandate !== [] || count($mandate) > 20) throw new InvalidArgumentException('Mandat invalide.');
        foreach ($mandate as $key => $v) {
            if (!is_string($key) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,40}$/D', $key) || !(is_scalar($v) || $v === null) || is_string($v) && strlen($v) > 300) throw new InvalidArgumentException('Mandat invalide.');
        }
    }
    return $value;
}

/** Patch of an institution screen: contact fields plus entityType, institutionId and mandates. */
function contact_inst_patch($changes, array $allowed, array $original, array &$labels, string $now, bool $migration): array
{
    if (!is_array($changes) || array_is_list($changes)) throw new InvalidArgumentException('Modifications invalides.');
    $special = [];
    foreach (['entityType', 'institutionId', 'mandates'] as $key) {
        if (!array_key_exists($key, $changes)) continue;
        $special[$key] = $changes[$key];
        unset($changes[$key]);
    }
    if (array_key_exists('entityType', $special)) {
        if (!in_array($special['entityType'], ['person', 'institution'], true)) throw new InvalidArgumentException('Type de fiche invalide.');
        if ($special['entityType'] === 'institution' && !$migration) throw new ContactSqlProtected('Seule la réorganisation des mairies transforme une fiche en institution.');
    }
    if (array_key_exists('institutionId', $special) && (!is_string($special['institutionId']) || strlen($special['institutionId']) > 300)) throw new InvalidArgumentException('Institution invalide.');
    if (array_key_exists('mandates', $special)) $special['mandates'] = contact_inst_mandates($special['mandates']);
    $patch = $changes ? contact_excel_patch($changes, $allowed, $original, $labels, $now) : ['updatedAt' => $now];
    return $special + $patch;
}

/** Unique, non-retired holder of an alias, or null. */
function contact_inst_alias_ordinal(PDO $db, string $alias): ?int
{
    $rows = contact_lifecycle_statement($db, 'SELECT a.ordinal FROM migration_contact_alias_v1 a JOIN migration_contacts_work_v1 c ON c.ordinal=a.ordinal AND c.retired=0 WHERE a.alias_id=? LIMIT 2', [$alias])->fetchAll(PDO::FETCH_COLUMN);
    return count($rows) === 1 ? (int)$rows[0] : null;
}

/** Contact references held by an institution item. */
function contact_inst_refs(array $item): array
{
    $refs = [];
    foreach (['mayorContactId', 'legacyContactId'] as $field) if (is_string($item[$field] ?? null) && $item[$field] !== '') $refs[] = $item[$field];
    foreach (is_array($item['deputyContactIds'] ?? null) ? $item['deputyContactIds'] : [] as $ref) if (is_string($ref) && $ref !== '') $refs[] = $ref;
    return $refs;
}

/** One user action of the institution screens, applied atomically. */
function contact_inst_apply(PDO $db, array $input, array $actor): array
{
    $kind = $input['kind'] ?? null;
    if (!in_array($kind, ['migration', 'directory', 'adjoint'], true)) throw new InvalidArgumentException('Opération invalide.');
    if ($kind !== 'adjoint' && !can_administer($actor)) throw new ContactSqlProtected('Action réservée aux administrateurs.');
    $receipt = contact_bulk_receipt($input);
    $updates = $input['updates'] ?? [];
    $creates = $input['creates'] ?? [];
    $changes = $input['institutions'] ?? [];
    foreach ([$updates, $creates, $changes] as $list) if (!is_array($list) || !array_is_list($list)) throw new InvalidArgumentException('Lot invalide.');
    if (count($updates) + count($creates) > CONTACT_INST_APPLY || count($changes) > 2000 || !($updates || $creates || $changes)) throw new InvalidArgumentException('Lot invalide.');
    $detail = is_string($input['detail'] ?? null) ? mb_substr($input['detail'], 0, 300) : '';
    $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    contact_excel_require_intl();
    contact_screen_ready($db);
    contact_excel_schema($db);
    $db->beginTransaction();
    try {
        $meta = contact_bulk_lock($db);
        if (contact_bulk_replayed($db, $receipt, 'inst-'.$kind, $hash)) {$db->commit(); return ['replayed' => true];}
        contact_excel_fresh($db);
        $allowed = contact_screen_fields($meta['state']);
        $now = gmdate('c');
        $labels = [];
        $touched = [];
        foreach ($updates as $item) {
            if (!is_array($item)) throw new InvalidArgumentException('Modification invalide.');
            $ordinal = contact_sql_pos($item['ordinal'] ?? null, 'ordinal', 1, PHP_INT_MAX);
            $expected = contact_sql_pos($item['revision'] ?? null, 'revision', 1, PHP_INT_MAX - 1);
            if (isset($touched[$ordinal])) throw new InvalidArgumentException('Fiche répétée.');
            $before = contact_lifecycle_record($db, $ordinal);
            $original = $before ? json_decode($before['payload'], true, 512, JSON_THROW_ON_ERROR) : null;
            if (!$before || (int)$before['retired'] !== 0 || (int)$before['revision'] !== $expected || !is_array($original)) {
                throw new ContactSqlRevisionConflict('La fiche '.($original ? '« '.contact_excel_label($original).' » ' : '').'a changé depuis l’affichage : rechargez puis recommencez.');
            }
            if ((int)contact_lifecycle_statement($db, 'SELECT institution FROM migration_contact_search_v1 WHERE ordinal=?', [$ordinal])->fetchColumn() !== 0) throw new ContactSqlProtected('Fiche déjà institutionnelle.');
            $patch = contact_inst_patch($item['patch'] ?? null, $allowed, $original, $labels, $now, $kind === 'migration');
            contact_lifecycle_statement($db, "INSERT INTO migration_contacts_journal_v1 (ordinal,before_revision,before_payload,after_payload_sha256) VALUES (?,?,?,REPEAT('0',64))", [$ordinal, $expected, $before['payload']]);
            contact_excel_write($db, $ordinal, $expected, $patch);
            if (array_key_exists('entityType', $patch)) contact_lifecycle_statement($db, 'UPDATE migration_contact_search_v1 SET institution=? WHERE ordinal=?', [(int)($patch['entityType'] === 'institution'), $ordinal]);
            $touched[$ordinal] = true;
        }
        if ($touched) contact_bulk_journal_after($db, array_keys($touched));
        $assigned = [];
        $created = [];
        foreach ($creates as $entry) {
            $ref = is_array($entry) ? ($entry['ref'] ?? null) : null;
            if (!is_string($ref) || !preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $ref) || isset($assigned[$ref])) throw new InvalidArgumentException('Référence de création invalide.');
            $patch = contact_inst_patch($entry['fields'] ?? null, $allowed, [], $labels, $now, false);
            if (!contact_excel_truthy($patch['lastName'] ?? null) || !contact_excel_truthy($patch['firstName'] ?? null)) throw new ContactSqlProtected('Nom et prénom requis pour créer une fiche.');
            // Same identifier rule as normalizeContactRecord: the proposed id, then _2, _3…
            $id = $ref;
            for ($n = 2; contact_lifecycle_statement($db, 'SELECT 1 FROM migration_contact_alias_v1 WHERE alias_id=? LIMIT 1', [$id])->fetchColumn() !== false || in_array($id, $assigned, true); $n++) {
                if ($n > 10000) throw new RuntimeException('Identifiant indisponible.');
                $id = $ref.'_'.$n;
            }
            $payload = array_merge(['id' => $id, 'createdAt' => $now, 'comments' => [], 'category' => 'autre', 'keywords' => [], 'tags' => []], $patch);
            $payload['id'] = $id;
            contact_lifecycle_statement($db, 'INSERT INTO migration_contacts_work_v1 (contact_id,payload) VALUES (?,?)', [$id, json_encode((object)$payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            $ordinal = (int)$db->lastInsertId();
            $slugs = [];
            foreach ($payload['keywords'] as $label) if (is_string($label) && contact_screen_slug($label) !== 'item') $slugs[contact_screen_slug($label)] = true;
            contact_lifecycle_statement($db, 'INSERT INTO migration_contact_search_v1 (ordinal,institution,deceased) VALUES (?,0,?)', [$ordinal, (int)isset($slugs['deces'])]);
            contact_lifecycle_statement($db, 'INSERT INTO migration_contact_alias_v1 (ordinal,alias_id) VALUES (?,?)', [$ordinal, $id]);
            foreach (array_keys($slugs) as $slug) contact_lifecycle_statement($db, 'INSERT INTO migration_contact_keyword_v1 (ordinal,keyword_id) VALUES (?,?)', [$ordinal, (string)$slug]);
            contact_lifecycle_statement($db, "UPDATE migration_contacts_work_v1 SET first_name=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.firstName')),255),
                last_name=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.lastName')),255),city=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.city')),255) WHERE ordinal=?", [$ordinal]);
            $saved = json_decode((string)contact_lifecycle_statement($db, 'SELECT payload FROM migration_contacts_work_v1 WHERE ordinal=?', [$ordinal])->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
            foreach ($payload as $key => $value) if (!is_array($saved) || !array_key_exists($key, $saved) || $saved[$key] !== $value) throw new RuntimeException('Création non vérifiée : '.$key.'.');
            $assigned[$ref] = $id;
            $created[] = $ordinal;
        }
        $before = $meta['object'];
        $after = json_decode(json_encode($before, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $list = isset($after->institutions) && is_array($after->institutions) ? $after->institutions : [];
        $positions = [];
        foreach ($list as $i => $existing) if ($existing instanceof stdClass && is_string($existing->id ?? null)) $positions[$existing->id] = $i;
        $newRefs = [];
        foreach ($changes as $change) {
            $item = is_array($change) ? ($change['item'] ?? null) : null;
            if (!is_array($item) || array_is_list($item) || !is_string($item['id'] ?? null) || $item['id'] === '' || strlen($item['id']) > 300) throw new InvalidArgumentException('Institution invalide.');
            foreach (['mayorContactId', 'legacyContactId'] as $field) if (is_string($item[$field] ?? null) && isset($assigned[$item[$field]])) $item[$field] = $assigned[$item[$field]];
            if (is_array($item['deputyContactIds'] ?? null)) $item['deputyContactIds'] = array_values(array_map(static fn($v) => is_string($v) && isset($assigned[$v]) ? $assigned[$v] : $v, $item['deputyContactIds']));
            $id = $item['id'];
            $base = $change['base'] ?? null;
            $old = [];
            if (isset($positions[$id])) {
                $current = (string)($list[$positions[$id]]->updatedAt ?? '');
                if (!is_string($base) || $base !== $current) throw new ContactSqlRevisionConflict('L’institution « '.($item['name'] ?? $id).' » a été modifiée entre-temps : rechargez puis recommencez.');
                $old = contact_inst_refs(json_decode(json_encode($list[$positions[$id]], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
                $list[$positions[$id]] = json_decode(json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), false, 512, JSON_THROW_ON_ERROR);
            } else {
                if ($base !== null) throw new ContactSqlRevisionConflict('Institution supprimée entre-temps.');
                $positions[$id] = count($list);
                $list[] = json_decode(json_encode($item, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), false, 512, JSON_THROW_ON_ERROR);
            }
            foreach (array_diff(contact_inst_refs($item), $old) as $ref) $newRefs[$ref] = true;
        }
        foreach (array_keys($newRefs) as $ref) {
            if (contact_inst_alias_ordinal($db, (string)$ref) === null) throw new ContactSqlProtected('Référence de contact absente ou ambiguë : '.$ref.'.');
        }
        if ($changes) $after->institutions = $list;
        $registry = isset($after->contactKeywords) && is_array($after->contactKeywords) ? $after->contactKeywords : [];
        $known = [];
        foreach ($registry as $word) {
            if ($word instanceof stdClass) $known[contact_screen_slug((string)($word->id ?? $word->label ?? ''))] = true;
            elseif (is_string($word)) $known[contact_screen_slug($word)] = true;
        }
        foreach ($labels as $slug => $label) if ($slug !== 'item' && !isset($known[$slug])) {$registry[] = (object)['id' => (string)$slug, 'label' => $label, 'color' => '#708199']; $known[$slug] = true;}
        $after->contactKeywords = $registry;
        $changed = array_merge(array_keys($touched), $created);
        contact_excel_refresh($db, count($changed) + 1, $changed);
        if (contact_excel_stale($db) !== 0) throw new RuntimeException('Index d’identité non vérifié.');
        $version = contact_bulk_save_metadata($db, $before, $after, $actor, $kind === 'adjoint' ? 'import' : ($kind === 'migration' ? 'migration' : 'modification'),
            $kind === 'adjoint' ? 'institution contacts adjoint' : ($kind === 'migration' ? 'migration institution' : 'institution'), $detail);
        if ($changed) contact_bulk_record_receipt($db, $receipt, 'inst-'.$kind, $hash, $changed[0]);
        $db->commit();
        return ['updated' => count($touched), 'created' => count($created), 'ids' => $assigned, 'version' => $version, 'replayed' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function contact_inst_dispatch(PDO $db, array $input, array $actor): array
{
    if (function_exists('set_time_limit')) @set_time_limit(300);
    switch ($input['action'] ?? '') {
        case 'inst-directory': return contact_inst_directory($db, $input, $actor);
        case 'inst-scan': return contact_inst_scan($db, $input, $actor);
        case 'inst-officials': return contact_inst_officials($db, $input, $actor);
        case 'inst-apply': return contact_inst_apply($db, $input, $actor);
    }
    throw new InvalidArgumentException('Opération institution inconnue.');
}
