<?php
declare(strict_types=1);

require_once __DIR__.'/contact_sql_screen.php';

/*
 * Mass operations of the SQL contact screen: retire a selection, build a manual list from a
 * selection, add/remove keywords, and repair badly decoded text fields.
 * Every operation runs in one transaction under the same index lock as the individual writes,
 * revalidates its perimeter server-side, journals the previous payloads and never reads the
 * historical JSON document.
 */

const CONTACT_BULK_CHUNK = 2000;
const CONTACT_BULK_RETIRE_MAX = 300000;
const CONTACT_BULK_KEYWORD_MAX = 50000;
const CONTACT_BULK_LIST_MAX = 50000;
const CONTACT_BULK_ROWS_MAX = 300000;
const CONTACT_BULK_ROWS_PAGE = 5000;
const CONTACT_BULK_REPAIR_SCAN = 2000;
const CONTACT_BULK_REPAIR_APPLY = 500;
const CONTACT_BULK_SUSPECT = '/(?:Ã.|Â[\x{0080}-\x{00BF}]|â[€œ„]|\x{FFFD})/u';
const CONTACT_BULK_MOJIBAKE = '/(?:Ã.|Â[\x{0080}-\x{00BF}]|â[€œ„])/u';

function contact_bulk_fmt(int $n): string
{
    return number_format($n, 0, ',', ' ');
}

function contact_bulk_receipt(array $input): string
{
    $receipt = $input['receipt'] ?? '';
    if (!is_string($receipt) || !preg_match('/^[a-f0-9]{32,64}$/D', $receipt)) throw new InvalidArgumentException('Reçu invalide.');
    return $receipt;
}

/** Same lock order as contact_screen_mutate: index lock, then metadata. */
function contact_bulk_lock(PDO $db): array
{
    if (!$db->query('SELECT id FROM migration_contact_index_lock_v1 WHERE id=1 FOR UPDATE')->fetchColumn()) throw new ContactSqlProtected('Index absent.');
    contact_screen_ready($db);
    $meta = contact_screen_state($db, true);
    $raw = $db->query('SELECT state_json FROM migration_admin_metadata_v1 WHERE id=1')->fetchColumn();
    // Objects stay objects: an empty {} must not become [] when a collection is rewritten.
    $meta['object'] = json_decode((string)$raw, false, 512, JSON_THROW_ON_ERROR);
    if (!$meta['object'] instanceof stdClass) throw new ContactSqlProtected('Métadonnées invalides.');
    return $meta;
}

function contact_bulk_replayed(PDO $db, string $receipt, string $operation, string $hash): bool
{
    $prior = contact_lifecycle_statement($db, 'SELECT operation,request_sha256 FROM migration_contact_lifecycle_v1 WHERE receipt=?', [$receipt])->fetch(PDO::FETCH_ASSOC);
    if (!$prior) return false;
    if ($prior['operation'] !== $operation || !hash_equals($prior['request_sha256'], $hash)) throw new ContactSqlProtected('Reçu réutilisé.');
    return true;
}

function contact_bulk_record_receipt(PDO $db, string $receipt, string $operation, string $hash, int $ordinal): void
{
    $revision = contact_lifecycle_statement($db, 'SELECT revision FROM migration_contacts_work_v1 WHERE ordinal=?', [$ordinal])->fetchColumn();
    if ($revision === false) throw new RuntimeException('Reçu non vérifiable.');
    contact_lifecycle_statement($db, 'INSERT INTO migration_contact_lifecycle_v1 (receipt,operation,request_sha256,ordinal,revision) VALUES (?,?,?,?,?)',
        [$receipt, $operation, $hash, $ordinal, (int)$revision]);
}

function contact_bulk_ints(array $ordinals): string
{
    return json_encode(array_values($ordinals), JSON_THROW_ON_ERROR);
}

function contact_bulk_in(): string
{
    return "(SELECT t.ord FROM JSON_TABLE(?, '$[*]' COLUMNS (ord BIGINT UNSIGNED PATH '$')) t)";
}

/**
 * Resolve the perimeter with the very predicate used by the result list.
 * An explicit selection is a list of ordinals of the current working copy, never a business ID.
 */
function contact_bulk_scope_filters($scope): array
{
    if (!is_array($scope) || array_is_list($scope)) throw new InvalidArgumentException('Périmètre invalide.');
    if (array_key_exists('ordinals', $scope)) return ['selectedOrdinals' => $scope['ordinals'], 'includeDeceased' => true];
    $filters = $scope['filters'] ?? null;
    if (!is_array($filters) || ($filters && array_is_list($filters))) throw new InvalidArgumentException('Critères invalides.');
    unset($filters['selectedOrdinals'], $filters['page'], $filters['perPage']);
    return $filters;
}

function contact_bulk_targets(PDO $db, $scope, array $metadata, int $max): array
{
    $plan = contact_screen_plan(contact_bulk_scope_filters($scope), $metadata);
    $count = (int)contact_lifecycle_statement($db, 'SELECT COUNT(*)'.$plan['from'], $plan['args'])->fetchColumn();
    if (array_key_exists('expected', $scope) && $scope['expected'] !== null) {
        $expected = contact_sql_pos($scope['expected'], 'expected', 0, PHP_INT_MAX);
        if ($expected !== $count) {
            throw new ContactSqlRevisionConflict('La sélection a changé : '.contact_bulk_fmt($count).' fiche(s) au lieu de '.contact_bulk_fmt($expected).'. Actualisez la recherche puis recommencez.');
        }
    }
    if ($count > $max) throw new ContactSqlProtected('Opération limitée à '.contact_bulk_fmt($max).' fiches ('.contact_bulk_fmt($count).' demandées). Réduisez le périmètre.');
    $ordinals = array_map('intval', contact_lifecycle_statement($db, 'SELECT c.ordinal'.$plan['from'].' ORDER BY c.ordinal', $plan['args'])->fetchAll(PDO::FETCH_COLUMN));
    if (count($ordinals) !== $count) throw new RuntimeException('Périmètre instable.');
    return $ordinals;
}

/** Collect every short string value and property name: a reference may sit anywhere. */
function contact_bulk_scalars($value, array &$out, int $depth = 0): void
{
    if ($depth > 64) throw new ContactSqlProtected('Métadonnées trop imbriquées.');
    if ($value instanceof stdClass) $value = get_object_vars($value);
    if (is_array($value)) {
        foreach ($value as $key => $nested) {
            if (is_string($key) && $key !== '' && strlen($key) <= 768) $out[$key] = true;
            contact_bulk_scalars($nested, $out, $depth + 1);
        }
    } elseif (is_string($value) && $value !== '' && strlen($value) <= 768) {
        $out[$value] = true;
    } elseif (is_int($value)) {
        $out[(string)$value] = true;
    }
}

/** Alias rows (any ordinal, retired or not) whose identifier appears in the metadata. */
function contact_bulk_alias_hits(PDO $db, array $refs): array
{
    $hits = [];
    foreach (array_chunk(array_map('strval', array_keys($refs)), 5000) as $chunk) {
        $rows = contact_lifecycle_statement($db, "SELECT CONVERT(a.alias_id USING utf8mb4) AS alias_id,a.ordinal,c.retired
            FROM JSON_TABLE(?, '$[*]' COLUMNS (ref VARCHAR(768) PATH '$')) j
            JOIN migration_contact_alias_v1 a ON a.alias_id=BINARY j.ref
            JOIN migration_contacts_work_v1 c ON c.ordinal=a.ordinal",
            [json_encode($chunk, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)])->fetchAll(PDO::FETCH_ASSOC);
        array_push($hits, ...$rows);
    }
    return $hits;
}

/** Server mirror of clearDeletedContactReferences (app.js) and delete_admin_contacts_by_ids. */
function contact_bulk_clear_references(stdClass $state, array $ids): int
{
    $hit = static fn($v): bool => (is_string($v) || is_int($v)) && $v !== '' && isset($ids[(string)$v]);
    $items = static fn(string $key): array => isset($state->$key) && is_array($state->$key) ? $state->$key : [];
    $changed = 0;
    $clear = static function (stdClass $item, string $field) use ($hit, &$changed): void {
        if (isset($item->$field) && $hit($item->$field)) {$item->$field = ''; $changed++;}
    };
    $keep = static function (stdClass $item, string $field, ?string $sub = null) use ($hit, &$changed): void {
        if (!isset($item->$field) || !is_array($item->$field)) return;
        $kept = [];
        foreach ($item->$field as $row) {
            $id = $sub === null ? $row : (($row instanceof stdClass) ? ($row->$sub ?? null) : null);
            if ($hit($id)) $changed++;
            else $kept[] = $row;
        }
        $item->$field = $kept;
    };
    foreach ($items('institutions') as $item) if ($item instanceof stdClass) {
        $clear($item, 'mayorContactId'); $clear($item, 'legacyContactId'); $keep($item, 'deputyContactIds');
    }
    foreach ($items('permanenceRequests') as $item) if ($item instanceof stdClass) $clear($item, 'contactId');
    foreach ($items('teamTasks') as $item) if ($item instanceof stdClass) $clear($item, 'linkedContactId');
    foreach ($items('calendarEvents') as $item) if ($item instanceof stdClass) {
        $keep($item, 'contactIds'); $clear($item, 'contactId');
        if (isset($item->attendanceByDate) && ($item->attendanceByDate instanceof stdClass || is_array($item->attendanceByDate))) {
            $days = $item->attendanceByDate instanceof stdClass ? $item->attendanceByDate : (object)$item->attendanceByDate;
            foreach (get_object_vars($days) as $day => $rows) {
                if (!is_array($rows)) continue;
                $kept = [];
                foreach ($rows as $row) {
                    if ($row instanceof stdClass && $hit($row->contactId ?? null)) $changed++;
                    else $kept[] = $row;
                }
                $days->$day = $kept;
            }
            $item->attendanceByDate = $days;
        }
    }
    foreach ($items('campaignEvents') as $item) if ($item instanceof stdClass) $keep($item, 'participants', 'contactId');
    foreach ($items('savedContactSearches') as $item) if ($item instanceof stdClass) {
        foreach (['includeIds', 'excludeIds', 'snapshotIds'] as $field) $keep($item, $field);
    }
    foreach ($items('deathCases') as $item) if ($item instanceof stdClass) {
        $clear($item, 'deceasedId'); $keep($item, 'relatives', 'contactId');
    }
    return $changed;
}

/** Rewrite only the top-level collections that changed, log the activity, and verify. */
function contact_bulk_save_metadata(PDO $db, stdClass $before, stdClass $after, array $actor, string $action, string $target, string $detail): string
{
    $encode = static fn($v): string => json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $clauses = [];
    $bind = [];
    $changed = [];
    foreach (get_object_vars($after) as $key => $value) {
        if ($key === 'activityLog' || $key === 'localContacts') continue;
        if (property_exists($before, $key) && $encode($before->$key) === $encode($value)) continue;
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,100}$/D', $key)) throw new RuntimeException('Collection invalide.');
        $clauses[] = "?,JSON_EXTRACT(?,'$')";
        array_push($bind, '$.'.$key, $encode($value));
        $changed[$key] = $encode($value);
    }
    $activity = ['id' => bin2hex(random_bytes(12)), 'userId' => $actor['id'],
        'userName' => trim(($actor['first_name'] ?? '').' '.($actor['last_name'] ?? '')) ?: $actor['login'],
        'action' => $action, 'target' => $target, 'detail' => mb_substr($detail, 0, 500), 'createdAt' => gmdate('c')];
    $bind[] = $encode($activity);
    $stmt = contact_lifecycle_statement($db, 'UPDATE migration_admin_metadata_v1 SET state_json=JSON_SET(state_json,'
        .($clauses ? implode(',', $clauses).',' : '')
        ."'$.activityLog',JSON_ARRAY_INSERT(COALESCE(JSON_EXTRACT(state_json,'$.activityLog'),JSON_ARRAY()),'$[0]',JSON_EXTRACT(?,'$'))),"
        .'updated_at=GREATEST(NOW(6),updated_at+INTERVAL 1 MICROSECOND) WHERE id=1', $bind);
    if ($stmt->rowCount() !== 1) throw new RuntimeException('Métadonnées non enregistrées.');
    foreach ($changed as $key => $json) {
        $saved = contact_lifecycle_statement($db, 'SELECT JSON_EXTRACT(state_json,?) FROM migration_admin_metadata_v1 WHERE id=1', ['$.'.$key])->fetchColumn();
        if (json_decode((string)$saved, true, 512, JSON_THROW_ON_ERROR) !== json_decode($json, true, 512, JSON_THROW_ON_ERROR)) throw new RuntimeException('Métadonnées non vérifiées.');
    }
    return (string)$db->query('SELECT CAST(UNIX_TIMESTAMP(updated_at) AS CHAR) FROM migration_admin_metadata_v1 WHERE id=1')->fetchColumn();
}

/** Copy the current payloads to the journal; the after-hash is filled once the change is written. */
function contact_bulk_journal_before(PDO $db, array $ordinals): void
{
    $stmt = contact_lifecycle_statement($db, 'INSERT INTO migration_contacts_journal_v1 (ordinal,before_revision,before_payload,after_payload_sha256)
        SELECT c.ordinal,c.revision,c.payload,REPEAT(\'0\',64) FROM migration_contacts_work_v1 c
        WHERE c.retired=0 AND c.ordinal IN '.contact_bulk_in(), [contact_bulk_ints($ordinals)]);
    if ($stmt->rowCount() !== count($ordinals)) throw new ContactSqlRevisionConflict('Fiches modifiées pendant l’opération.');
}

function contact_bulk_journal_after(PDO $db, array $ordinals): void
{
    $stmt = contact_lifecycle_statement($db, 'UPDATE migration_contacts_journal_v1 j JOIN migration_contacts_work_v1 c ON c.ordinal=j.ordinal AND j.before_revision=c.revision-1
        SET j.after_payload_sha256=SHA2(c.payload,256) WHERE j.ordinal IN '.contact_bulk_in(), [contact_bulk_ints($ordinals)]);
    if ($stmt->rowCount() !== count($ordinals)) throw new RuntimeException('Journal non vérifié.');
}

function contact_bulk_retire(PDO $db, array $input, array $actor): array
{
    if (!can_administer($actor)) throw new ContactSqlProtected('Suppression réservée aux administrateurs.');
    $receipt = contact_bulk_receipt($input);
    $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    $db->beginTransaction();
    try {
        $meta = contact_bulk_lock($db);
        if (contact_bulk_replayed($db, $receipt, 'bulk-retire', $hash)) {$db->commit(); return ['replayed' => true];}
        $ordinals = contact_bulk_targets($db, $input['scope'] ?? null, $meta['state'], CONTACT_BULK_RETIRE_MAX);
        if (!$ordinals) throw new ContactSqlProtected('Aucune fiche à supprimer.');
        $targets = array_fill_keys($ordinals, true);
        $before = $meta['object'];
        $after = json_decode(json_encode($before, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $scan = clone $after;
        unset($scan->activityLog);
        $refs = [];
        contact_bulk_scalars($scan, $refs);
        $hits = contact_bulk_alias_hits($db, $refs);
        $deleted = [];
        foreach ($hits as $row) if (isset($targets[(int)$row['ordinal']])) $deleted[$row['alias_id']] = true;
        $shared = [];
        foreach ($hits as $row) {
            if (isset($deleted[$row['alias_id']]) && !isset($targets[(int)$row['ordinal']]) && (int)$row['retired'] === 0) $shared[$row['alias_id']] = true;
        }
        // A link shared by a contact outside the selection cannot be cleared without detaching that contact.
        if ($shared) throw new ContactSqlProtected(contact_bulk_fmt(count($shared)).' lien(s) partagé(s) avec des fiches hors sélection (identifiants en double) : suppression refusée. Retirez ces doublons de la sélection.');
        $cleared = 0;
        if ($deleted) {
            $cleared = contact_bulk_clear_references($after, $deleted);
            $check = clone $after;
            unset($check->activityLog);
            $left = [];
            contact_bulk_scalars($check, $left);
            foreach ($deleted as $alias => $_) {
                if (isset($left[$alias])) throw new ContactSqlProtected('Une fiche sélectionnée reste référencée dans un module non couvert par la suppression groupée. Supprimez ce lien avant de recommencer.');
            }
        }
        foreach (array_chunk($ordinals, CONTACT_BULK_CHUNK) as $chunk) {
            contact_bulk_journal_before($db, $chunk);
            $stmt = contact_lifecycle_statement($db, 'UPDATE migration_contacts_work_v1 SET retired=1,revision=revision+1 WHERE retired=0 AND ordinal IN '.contact_bulk_in(), [contact_bulk_ints($chunk)]);
            if ($stmt->rowCount() !== count($chunk)) throw new ContactSqlRevisionConflict('Fiches modifiées pendant la suppression.');
            contact_bulk_journal_after($db, $chunk);
            $alive = (int)contact_lifecycle_statement($db, 'SELECT COUNT(*) FROM migration_contacts_work_v1 WHERE retired=0 AND ordinal IN '.contact_bulk_in(), [contact_bulk_ints($chunk)])->fetchColumn();
            if ($alive !== 0) throw new RuntimeException('Suppression non vérifiée.');
        }
        $version = contact_bulk_save_metadata($db, $before, $after, $actor, 'suppression', 'contacts',
            contact_bulk_fmt(count($ordinals)).' contact(s) supprimé(s) en SQL ; '.contact_bulk_fmt($cleared).' lien(s) retiré(s)');
        contact_bulk_record_receipt($db, $receipt, 'bulk-retire', $hash, $ordinals[0]);
        $db->commit();
        return ['retired' => count($ordinals), 'referencesCleared' => $cleared, 'version' => $version, 'replayed' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Unique, unambiguous business link of each target, as used by the page and the lookups. */
function contact_bulk_links(PDO $db, array $ordinals): array
{
    $links = [];
    foreach (array_chunk($ordinals, CONTACT_BULK_CHUNK) as $chunk) {
        $rows = contact_lifecycle_statement($db, "SELECT c.ordinal,
            (SELECT CONVERT(a.alias_id USING utf8mb4) FROM migration_contact_alias_v1 a WHERE a.ordinal=c.ordinal
             AND NOT EXISTS (SELECT 1 FROM migration_contact_alias_v1 o WHERE o.alias_id=a.alias_id AND o.ordinal<>c.ordinal)
             ORDER BY (a.alias_id=c.contact_id) DESC,a.alias_id LIMIT 1) AS link_id
            FROM migration_contacts_work_v1 c WHERE c.retired=0 AND c.ordinal IN ".contact_bulk_in(), [contact_bulk_ints($chunk)])->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== count($chunk)) throw new ContactSqlRevisionConflict('Fiches modifiées pendant l’opération.');
        foreach ($rows as $row) $links[(int)$row['ordinal']] = $row['link_id'];
    }
    return $links;
}

function contact_bulk_list(PDO $db, array $input, array $actor): array
{
    $receipt = contact_bulk_receipt($input);
    $name = $input['name'] ?? null;
    if (!is_string($name)) throw new InvalidArgumentException('Nom invalide.');
    $name = mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $name) ?? ''), 0, 120);
    if ($name === '') throw new ContactSqlProtected('Saisissez un nom de liste valide.');
    $partial = ($input['allowPartial'] ?? false) === true;
    $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    $db->beginTransaction();
    try {
        $meta = contact_bulk_lock($db);
        if (contact_bulk_replayed($db, $receipt, 'bulk-list', $hash)) {$db->commit(); return ['replayed' => true, 'created' => true];}
        $ordinals = contact_bulk_targets($db, $input['scope'] ?? null, $meta['state'], CONTACT_BULK_LIST_MAX);
        if (!$ordinals) throw new ContactSqlProtected('Sélectionnez des contacts.');
        $ids = [];
        $skipped = 0;
        foreach (contact_bulk_links($db, $ordinals) as $link) {
            if (is_string($link) && $link !== '') $ids[$link] = true;
            else $skipped++;
        }
        if (!$ids) throw new ContactSqlProtected('Aucune fiche sélectionnée ne possède d’identifiant unique : liste non créée.');
        if ($skipped && !$partial) {
            $db->commit();
            return ['created' => false, 'needsConfirmation' => true, 'skipped' => $skipped, 'total' => count($ordinals)];
        }
        $before = $meta['object'];
        $after = json_decode(json_encode($before, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $lists = isset($after->savedContactSearches) && is_array($after->savedContactSearches) ? $after->savedContactSearches : [];
        $hex = bin2hex(random_bytes(16));
        $hex[12] = '4';
        $hex[16] = dechex(8 | (hexdec($hex[16]) & 3));
        $id = substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
        $now = gmdate('Y-m-d\TH:i:s.v\Z');
        $members = array_map('strval', array_keys($ids));
        // A frozen list keeps the members of its source at this instant, as freezeSavedContactSearch does.
        array_unshift($lists, ($input['snapshot'] ?? false) === true
            ? (object)['id' => $id, 'name' => $name, 'isSnapshot' => true, 'snapshotIds' => $members, 'filters' => new stdClass(), 'createdAt' => $now, 'updatedAt' => $now, 'createdBy' => (string)$actor['id']]
            : (object)['id' => $id, 'name' => $name, 'listType' => 'manual', 'includeIds' => $members,
            'excludeIds' => [], 'filters' => new stdClass(), 'createdAt' => $now, 'updatedAt' => $now, 'createdBy' => (string)$actor['id']]);
        $after->savedContactSearches = $lists;
        $version = contact_bulk_save_metadata($db, $before, $after, $actor, 'creation', 'recherche contact enregistree', $name);
        contact_bulk_record_receipt($db, $receipt, 'bulk-list', $hash, $ordinals[0]);
        $db->commit();
        return ['created' => true, 'id' => $id, 'members' => count($ids), 'skipped' => $skipped, 'version' => $version, 'replayed' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function contact_bulk_trim(string $v): string
{
    return preg_replace('/^[\s\x{FEFF}\x{00A0}]+|[\s\x{FEFF}\x{00A0}]+$/u', '', $v) ?? '';
}

/** PHP mirror of contactKeywordValues (app.js): keywords then legacy tags. */
function contact_bulk_keyword_values(array $contact): array
{
    $values = [];
    foreach (['keywords', 'tags'] as $key) {
        $raw = $contact[$key] ?? null;
        if (is_array($raw) && array_is_list($raw)) $items = $raw;
        elseif (is_array($raw)) $items = ['[object Object]'];
        else $items = preg_split('/[,;]/', $raw === null || $raw === false ? '' : (is_bool($raw) ? 'true' : (string)$raw)) ?: [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $label = '';
                foreach (['label', 'name', 'id'] as $p) {
                    $v = $item[$p] ?? null;
                    if ($v !== null && $v !== '' && $v !== 0 && $v !== false && $v !== 0.0) {$label = is_bool($v) ? 'true' : (is_array($v) ? '' : (string)$v); break;}
                }
            } else {
                $label = $item === null ? '' : (is_bool($item) ? ($item ? 'true' : 'false') : (string)$item);
            }
            $label = contact_bulk_trim($label);
            if ($label !== '') $values[] = $label;
        }
    }
    return $values;
}

/** Same rules as bulkApplyTags (bulk-contact-update.js). Returns null when nothing changes. */
function contact_bulk_next_keywords(array $contact, array $add, array $remove): ?array
{
    $current = [];
    foreach (contact_bulk_keyword_values($contact) as $label) {
        $slug = contact_screen_slug($label);
        if (!isset($current[$slug])) $current[$slug] = $label;
    }
    $next = array_diff_key($current, $remove);
    foreach ($add as $slug => $label) if (!isset($next[$slug])) $next[$slug] = $label;
    if (isset($next['deces'])) $next = ['deces' => 'décès'];
    $labels = array_values($next);
    return $labels === array_values($current) ? null : $labels;
}

function contact_bulk_labels($values, int $max): array
{
    if (!is_array($values) || !array_is_list($values) || count($values) > $max) throw new InvalidArgumentException('Mots-clés invalides.');
    $result = [];
    foreach ($values as $label) {
        if (!is_string($label)) throw new InvalidArgumentException('Mot-clé invalide.');
        $label = contact_bulk_trim($label);
        if ($label === '') continue;
        if (mb_strlen($label) > 80 || preg_match('/[\x00-\x1f\x7f]/', $label)) throw new ContactSqlProtected('Un mot-clé dépasse 80 caractères ou contient un caractère invalide.');
        $slug = contact_screen_slug($label);
        if (!isset($result[$slug])) $result[$slug] = $label;
    }
    return $result;
}

function contact_bulk_keywords(PDO $db, array $input, array $actor): array
{
    $dry = ($input['dryRun'] ?? false) === true;
    $receipt = $dry ? '' : contact_bulk_receipt($input);
    $add = contact_bulk_labels($input['add'] ?? [], 120);
    $remove = contact_bulk_labels($input['remove'] ?? [], 120);
    if (!$add && !$remove) throw new ContactSqlProtected('Choisissez des mots-clés à ajouter ou à retirer.');
    if (array_intersect_key($add, $remove)) throw new ContactSqlProtected('Un mot-clé ne peut pas être ajouté et retiré simultanément.');
    $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    $db->beginTransaction();
    try {
        $meta = contact_bulk_lock($db);
        if (!$dry && contact_bulk_replayed($db, $receipt, 'bulk-keywords', $hash)) {$db->commit(); return ['replayed' => true];}
        $ordinals = contact_bulk_targets($db, $input['scope'] ?? null, $meta['state'], CONTACT_BULK_KEYWORD_MAX);
        $changed = 0;
        $samples = [];
        $now = gmdate('c');
        $resetDeath = isset($remove['deces']);
        foreach (array_chunk($ordinals, CONTACT_BULK_CHUNK) as $chunk) {
            $rows = contact_lifecycle_statement($db, 'SELECT ordinal,payload FROM migration_contacts_work_v1 WHERE retired=0 AND ordinal IN '.contact_bulk_in()
                .($dry ? '' : ' FOR UPDATE'), [contact_bulk_ints($chunk)])->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) !== count($chunk)) throw new ContactSqlRevisionConflict('Fiches modifiées pendant l’opération.');
            $groups = [];
            $index = [];
            $dead = [[], []];
            foreach ($rows as $row) {
                $contact = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($contact)) $contact = [];
                $next = contact_bulk_next_keywords($contact, $add, $remove);
                if ($next === null) continue;
                $changed++;
                if (count($samples) < 25) $samples[] = ['ordinal' => (string)$row['ordinal'], 'contact' => array_intersect_key($contact, array_flip(['firstName', 'lastName', 'usageName', 'birthName', 'city'])), 'keywords' => $next];
                if ($dry) continue;
                $ordinal = (int)$row['ordinal'];
                $groups[json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)][] = $ordinal;
                $slugs = [];
                foreach ($next as $label) {$slug = contact_screen_slug($label); if ($slug !== 'item' && strlen($slug) <= 768) $slugs[$slug] = true;}
                foreach (array_keys($slugs) as $slug) $index[] = ['o' => $ordinal, 'k' => (string)$slug];
                $dead[isset($slugs['deces']) ? 1 : 0][] = $ordinal;
            }
            if ($dry || !$groups) continue;
            $touched = array_merge(...array_values($groups));
            $expectedByOrdinal = [];
            foreach ($groups as $json => $members) foreach ($members as $ordinal) $expectedByOrdinal[$ordinal] = $json;
            contact_bulk_journal_before($db, $touched);
            foreach ($groups as $json => $members) {
                $stmt = contact_lifecycle_statement($db, "UPDATE migration_contacts_work_v1 SET payload=JSON_SET(payload,'$.keywords',JSON_EXTRACT(?,'$'),'$.tags',JSON_EXTRACT(?,'$'),'$.updatedAt',?"
                    .($resetDeath ? ",'$.deathDateApprox',''" : '').') WHERE retired=0 AND ordinal IN '.contact_bulk_in(), [$json, $json, $now, contact_bulk_ints($members)]);
                if ($stmt->rowCount() !== count($members)) throw new RuntimeException('Mots-clés non enregistrés.');
            }
            $in = contact_bulk_ints($touched);
            if (contact_lifecycle_statement($db, 'UPDATE migration_contacts_work_v1 SET revision=revision+1 WHERE ordinal IN '.contact_bulk_in(), [$in])->rowCount() !== count($touched)) throw new RuntimeException('Révisions non vérifiées.');
            contact_lifecycle_statement($db, 'DELETE FROM migration_contact_keyword_v1 WHERE ordinal IN '.contact_bulk_in(), [$in]);
            foreach (array_chunk($index, 5000) as $part) {
                contact_lifecycle_statement($db, "INSERT INTO migration_contact_keyword_v1 (ordinal,keyword_id) SELECT j.o,j.k FROM JSON_TABLE(?, '$[*]' COLUMNS (o BIGINT UNSIGNED PATH '$.o', k VARCHAR(768) PATH '$.k')) j",
                    [json_encode($part, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
            }
            foreach ($dead as $flag => $members) if ($members) {
                contact_lifecycle_statement($db, 'UPDATE migration_contact_search_v1 SET deceased=? WHERE ordinal IN '.contact_bulk_in(), [$flag, contact_bulk_ints($members)]);
            }
            $indexed = (int)contact_lifecycle_statement($db, 'SELECT COUNT(*) FROM migration_contact_keyword_v1 WHERE ordinal IN '.contact_bulk_in(), [$in])->fetchColumn();
            if ($indexed !== count($index)) throw new RuntimeException('Index des mots-clés non vérifié.');
            // Read back what was written, not what was intended.
            foreach (contact_lifecycle_statement($db, 'SELECT ordinal,JSON_EXTRACT(payload,\'$.keywords\') AS k FROM migration_contacts_work_v1 WHERE ordinal IN '.contact_bulk_in(), [$in])->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $expected = $expectedByOrdinal[(int)$row['ordinal']] ?? null;
                if ($expected === null || json_decode((string)$row['k'], true, 512, JSON_THROW_ON_ERROR) !== json_decode($expected, true, 512, JSON_THROW_ON_ERROR)) throw new RuntimeException('Mots-clés non vérifiés.');
            }
            contact_bulk_journal_after($db, $touched);
        }
        if ($dry) {
            $db->commit();
            return ['dryRun' => true, 'targets' => count($ordinals), 'changed' => $changed, 'samples' => $samples];
        }
        if (!$changed) throw new ContactSqlProtected('Aucune fiche à modifier : les mots-clés sont déjà à jour.');
        $before = $meta['object'];
        $after = json_decode(json_encode($before, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        // Register new labels as in registerContactKeywords, without duplicating an existing slug.
        $registry = isset($after->contactKeywords) && is_array($after->contactKeywords) ? $after->contactKeywords : [];
        $known = [];
        foreach ($registry as $word) {
            if ($word instanceof stdClass) $known[contact_screen_slug((string)($word->id ?? $word->label ?? ''))] = true;
            elseif (is_string($word)) $known[contact_screen_slug($word)] = true;
        }
        foreach ($add as $slug => $label) if (!isset($known[$slug]) && $slug !== 'item') $registry[] = (object)['id' => $slug, 'label' => $label, 'color' => '#708199'];
        $after->contactKeywords = $registry;
        $version = contact_bulk_save_metadata($db, $before, $after, $actor, 'mise a jour', 'mots-cles en masse',
            contact_bulk_fmt($changed).' fiche(s) : +'.implode(', ', $add).' / -'.implode(', ', $remove));
        contact_bulk_record_receipt($db, $receipt, 'bulk-keywords', $hash, $ordinals[0]);
        $db->commit();
        return ['targets' => count($ordinals), 'changed' => $changed, 'version' => $version, 'replayed' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Text fields that the encoding repair may touch: identities, links and structured values are excluded. */
function contact_bulk_repair_fields($requested, array $metadata): array
{
    $denied = array_flip(['id', 'keywords', 'tags', 'email', 'mobile', 'phone', 'telephone', 'birthDate', 'createdAt', 'updatedAt', 'gender', 'deathDateApprox', 'institutionId', 'contactId', 'externalId']);
    $allowed = contact_screen_fields($metadata);
    if (!is_array($requested) || !array_is_list($requested) || !$requested || count($requested) > 100) throw new InvalidArgumentException('Champs invalides.');
    $fields = [];
    foreach ($requested as $field) {
        if (!is_string($field) || isset($denied[$field]) || !isset($allowed[$field])
            || in_array($allowed[$field], ['number', 'date', 'boolean', 'multilist', 'list'], true)) throw new InvalidArgumentException('Champ non réparable.');
        $fields[$field] = true;
    }
    return array_keys($fields);
}

function contact_bulk_repair_scan(PDO $db, array $input, array $actor): array
{
    if (!can_administer($actor)) throw new ContactSqlProtected('Réparation réservée aux administrateurs.');
    $after = contact_sql_pos($input['after'] ?? 0, 'after', 0, PHP_INT_MAX);
    $db->beginTransaction();
    try {
        $meta = contact_screen_state($db);
        $fields = contact_bulk_repair_fields($input['fields'] ?? null, $meta['state']);
        $rows = contact_lifecycle_statement($db, 'SELECT c.ordinal,c.revision,c.contact_id,c.payload FROM migration_contacts_work_v1 c
            JOIN migration_contact_search_v1 s ON s.ordinal=c.ordinal WHERE c.retired=0 AND s.institution=0 AND c.ordinal>? ORDER BY c.ordinal LIMIT ?',
            [$after, CONTACT_BULK_REPAIR_SCAN])->fetchAll(PDO::FETCH_ASSOC);
        $issues = [];
        foreach ($rows as $row) {
            $contact = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($contact)) continue;
            foreach ($fields as $field) {
                $value = $contact[$field] ?? null;
                if (!is_string($value) || !preg_match(CONTACT_BULK_SUSPECT, $value)) continue;
                $issues[] = ['ordinal' => (string)$row['ordinal'], 'revision' => (string)$row['revision'], 'historicalId' => $row['contact_id'], 'field' => $field, 'value' => $value,
                    'contact' => array_intersect_key($contact, array_flip(['firstName', 'lastName', 'usageName', 'birthName', 'city']))];
            }
        }
        $result = ['issues' => $issues, 'scanned' => count($rows), 'next' => count($rows) === CONTACT_BULK_REPAIR_SCAN ? (string)end($rows)['ordinal'] : null];
        if ($after === 0) {
            $result['total'] = (int)$db->query('SELECT COUNT(*) FROM migration_contacts_work_v1 c JOIN migration_contact_search_v1 s ON s.ordinal=c.ordinal WHERE c.retired=0 AND s.institution=0')->fetchColumn();
        }
        $db->commit();
        return $result;
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Candidate clean values of the same length for values containing U+FFFD; the browser keeps its matching rules. */
function contact_bulk_repair_candidates(PDO $db, array $input, array $actor): array
{
    if (!can_administer($actor)) throw new ContactSqlProtected('Réparation réservée aux administrateurs.');
    $items = $input['items'] ?? null;
    if (!is_array($items) || !array_is_list($items) || !$items || count($items) > 100) throw new InvalidArgumentException('Valeurs invalides.');
    $db->beginTransaction();
    try {
        $meta = contact_screen_state($db);
        $byField = [];
        foreach ($items as $item) {
            $field = $item['field'] ?? null;
            $value = $item['value'] ?? null;
            if (!is_string($value) || !str_contains($value, "\u{FFFD}") || mb_strlen($value) > 150 || !preg_match('//u', $value)) throw new InvalidArgumentException('Valeur invalide.');
            contact_bulk_repair_fields([$field], $meta['state']);
            $byField[$field][$value] = true;
        }
        $candidates = [];
        foreach ($byField as $field => $values) {
            $tests = [];
            $args = ['$.'.$field, '$.'.$field];
            foreach (array_keys($values) as $value) {
                $pattern = str_replace("\u{FFFD}", '_', contact_screen_like($value));
                $tests[] = '(CHAR_LENGTH(x.v)=? AND x.v COLLATE utf8mb4_unicode_ci LIKE ? ESCAPE \'!\')';
                array_push($args, mb_strlen($value), $pattern);
            }
            $rows = contact_lifecycle_statement($db, "SELECT DISTINCT x.v FROM (SELECT CONVERT(JSON_UNQUOTE(JSON_EXTRACT(c.payload,?)) USING utf8mb4) AS v
                FROM migration_contacts_work_v1 c JOIN migration_contact_search_v1 s ON s.ordinal=c.ordinal
                WHERE c.retired=0 AND s.institution=0 AND JSON_TYPE(JSON_EXTRACT(c.payload,?))='STRING') x
                WHERE (".implode(' OR ', $tests).") LIMIT 2000", $args)->fetchAll(PDO::FETCH_COLUMN);
            $candidates[$field] = array_values(array_filter($rows, static fn($v) => is_string($v) && !preg_match(CONTACT_BULK_SUSPECT, $v)));
        }
        $db->commit();
        return ['candidates' => $candidates];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function contact_bulk_repair_apply(PDO $db, array $input, array $actor): array
{
    if (!can_administer($actor)) throw new ContactSqlProtected('Réparation réservée aux administrateurs.');
    $receipt = contact_bulk_receipt($input);
    $changes = $input['changes'] ?? null;
    if (!is_array($changes) || !array_is_list($changes) || !$changes || count($changes) > CONTACT_BULK_REPAIR_APPLY) throw new InvalidArgumentException('Corrections invalides.');
    $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    $db->beginTransaction();
    try {
        $meta = contact_bulk_lock($db);
        if (contact_bulk_replayed($db, $receipt, 'repair', $hash)) {$db->commit(); return ['replayed' => true, 'repaired' => count($changes)];}
        $fields = [];
        $byOrdinal = [];
        $groups = [];
        foreach ($changes as $change) {
            if (!is_array($change)) throw new InvalidArgumentException('Correction invalide.');
            $ordinal = contact_sql_pos($change['ordinal'] ?? null, 'ordinal', 1, PHP_INT_MAX);
            $field = $change['field'] ?? null;
            $from = $change['from'] ?? null;
            $to = $change['to'] ?? null;
            if (!is_string($field) || !is_string($from) || !is_string($to)) throw new InvalidArgumentException('Correction invalide.');
            $fields[$field] = true;
            $to = contact_bulk_trim($to);
            if ($to === '' || $to === $from || mb_strlen($to) > 300 || !preg_match('//u', $to) || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $to)
                || str_contains($to, "\u{FFFD}") || preg_match(CONTACT_BULK_MOJIBAKE, $to)) throw new ContactSqlProtected('Correction refusée : valeur vide, identique ou encore corrompue.');
            if (isset($byOrdinal[$ordinal][$field])) throw new InvalidArgumentException('Correction en double.');
            $byOrdinal[$ordinal][$field] = [$from, $to];
            $groups[json_encode([$field, $from, $to], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)][] = $ordinal;
        }
        contact_bulk_repair_fields(array_keys($fields), $meta['state']);
        $ordinals = array_keys($byOrdinal);
        sort($ordinals);
        $rows = contact_lifecycle_statement($db, 'SELECT c.ordinal,c.payload FROM migration_contacts_work_v1 c JOIN migration_contact_search_v1 s ON s.ordinal=c.ordinal
            WHERE c.retired=0 AND s.institution=0 AND c.ordinal IN '.contact_bulk_in().' FOR UPDATE', [contact_bulk_ints($ordinals)])->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== count($ordinals)) throw new ContactSqlRevisionConflict('Des fiches ont été supprimées depuis l’analyse. Relancez le diagnostic.');
        foreach ($rows as $row) {
            $contact = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            foreach ($byOrdinal[(int)$row['ordinal']] as $field => [$from]) {
                if (!is_array($contact) || ($contact[$field] ?? null) !== $from) throw new ContactSqlRevisionConflict('Une valeur a changé depuis l’analyse. Relancez le diagnostic.');
            }
        }
        contact_bulk_journal_before($db, $ordinals);
        $now = gmdate('c');
        foreach ($groups as $key => $members) {
            [$field, $from, $to] = json_decode($key, true, 8, JSON_THROW_ON_ERROR);
            $stmt = contact_lifecycle_statement($db, "UPDATE migration_contacts_work_v1 SET payload=JSON_SET(payload,?,?,'$.updatedAt',?)
                WHERE retired=0 AND JSON_TYPE(JSON_EXTRACT(payload,?))='STRING' AND JSON_UNQUOTE(JSON_EXTRACT(payload,?))=BINARY ? AND ordinal IN ".contact_bulk_in(),
                ['$.'.$field, $to, $now, '$.'.$field, '$.'.$field, $from, contact_bulk_ints($members)]);
            if ($stmt->rowCount() !== count($members)) throw new ContactSqlRevisionConflict('Une valeur a changé depuis l’analyse. Relancez le diagnostic.');
        }
        $in = contact_bulk_ints($ordinals);
        if (contact_lifecycle_statement($db, 'UPDATE migration_contacts_work_v1 SET revision=revision+1 WHERE ordinal IN '.contact_bulk_in(), [$in])->rowCount() !== count($ordinals)) throw new RuntimeException('Révisions non vérifiées.');
        contact_lifecycle_statement($db, "UPDATE migration_contacts_work_v1 SET first_name=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.firstName')),255),
            last_name=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.lastName')),255),city=LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,'$.city')),255) WHERE ordinal IN ".contact_bulk_in(), [$in]);
        foreach (contact_lifecycle_statement($db, 'SELECT ordinal,payload FROM migration_contacts_work_v1 WHERE ordinal IN '.contact_bulk_in(), [$in])->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $contact = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            foreach ($byOrdinal[(int)$row['ordinal']] as $field => [, $to]) {
                if (($contact[$field] ?? null) !== $to) throw new RuntimeException('Correction non vérifiée.');
            }
        }
        contact_bulk_journal_after($db, $ordinals);
        $version = contact_bulk_save_metadata($db, $meta['object'], $meta['object'], $actor, 'reparation-encodage', 'contacts',
            contact_bulk_fmt(count($changes)).' champ(s) corrigé(s) sur '.contact_bulk_fmt(count($ordinals)).' fiche(s)');
        contact_bulk_record_receipt($db, $receipt, 'repair', $hash, $ordinals[0]);
        $db->commit();
        return ['repaired' => count($changes), 'contacts' => count($ordinals), 'version' => $version, 'replayed' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * Members of a saved list for the Excel exports, by pages in ordinal order, restricted to the
 * requested fields. Every page states the metadata version it was read at, so the browser stops
 * if a list definition changed during the export.
 */
function contact_bulk_rows(PDO $db, array $input, array $actor): array
{
    $id = $input['id'] ?? null;
    $fields = $input['fields'] ?? null;
    if (!is_string($id) || $id === '' || strlen($id) > 300) throw new InvalidArgumentException('Liste invalide.');
    if (!is_array($fields) || !array_is_list($fields) || !$fields || count($fields) > 200) throw new InvalidArgumentException('Champs invalides.');
    foreach ($fields as $field) if (!is_string($field) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,100}$/D', $field)) throw new InvalidArgumentException('Champ invalide.');
    $after = contact_sql_pos($input['after'] ?? '0', 'after', 0, PHP_INT_MAX);
    $db->beginTransaction();
    try {
        $meta = contact_screen_state($db);
        $plan = contact_screen_plan(['savedListId' => $id, 'includeDeceased' => true], $meta['state']);
        $result = ['version' => $meta['version']];
        if ($after === 0) {
            $total = (int)contact_lifecycle_statement($db, 'SELECT COUNT(*)'.$plan['from'], $plan['args'])->fetchColumn();
            $result['total'] = $total;
            if (($input['countOnly'] ?? false) === true) {$db->commit(); return $result;}
            if ($total > CONTACT_BULK_ROWS_MAX) throw new ContactSqlProtected('Export limité à '.contact_bulk_fmt(CONTACT_BULK_ROWS_MAX).' fiches ('.contact_bulk_fmt($total).' dans la liste). Réduisez la liste.');
        }
        $rows = contact_lifecycle_statement($db, 'SELECT c.ordinal,c.payload'.$plan['from'].' AND c.ordinal>? ORDER BY c.ordinal LIMIT '.CONTACT_BULK_ROWS_PAGE,
            array_merge($plan['args'], [$after]))->fetchAll(PDO::FETCH_ASSOC);
        $wanted = array_flip(array_unique(array_merge($fields, ['id'])));
        $out = [];
        foreach ($rows as $row) {
            $contact = json_decode($row['payload'], false, 512, JSON_THROW_ON_ERROR);
            $subset = new stdClass();
            if ($contact instanceof stdClass) foreach ($contact as $key => $value) if (isset($wanted[$key])) $subset->$key = $value;
            $out[] = ['ordinal' => (string)$row['ordinal'], 'contact' => $subset];
        }
        $db->commit();
        return $result + ['rows' => $out, 'next' => count($rows) === CONTACT_BULK_ROWS_PAGE ? (string)end($rows)['ordinal'] : null];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function contact_bulk_dispatch(PDO $db, array $input, array $actor): array
{
    if (function_exists('set_time_limit')) @set_time_limit(300);
    switch ($input['action'] ?? '') {
        case 'bulk-retire': return contact_bulk_retire($db, $input, $actor);
        case 'bulk-list': return contact_bulk_list($db, $input, $actor);
        case 'bulk-rows': return contact_bulk_rows($db, $input, $actor);
        case 'bulk-keywords': return contact_bulk_keywords($db, $input, $actor);
        case 'repair-scan': return contact_bulk_repair_scan($db, $input, $actor);
        case 'repair-candidates': return contact_bulk_repair_candidates($db, $input, $actor);
        case 'repair-apply': return contact_bulk_repair_apply($db, $input, $actor);
        case 'bulk-identity':
        case 'bulk-match':
        case 'bulk-update':
            require_once __DIR__.'/contact_sql_excel.php';
            if ($input['action'] === 'bulk-identity') return contact_excel_prepare($db, $input, $actor);
            if ($input['action'] === 'bulk-match') return contact_excel_match($db, $input, $actor);
            return contact_excel_apply($db, $input, $actor);
    }
    throw new InvalidArgumentException('Opération groupée inconnue.');
}
