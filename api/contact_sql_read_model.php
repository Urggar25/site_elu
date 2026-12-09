<?php
declare(strict_types=1);

/*
 * Read-only model for the immutable rehearsal mirror. It deliberately does not
 * generate, de-duplicate or rewrite legacy IDs. An ordinal is unique within
 * this snapshot, not an identifier for live contacts.
 */
function contact_sql_read_plan(array $request, bool $workingCopy = false): array
{
    // The destination is a server-side choice, never selected by the request.
    $table = $workingCopy ? 'migration_contacts_work_v1' : 'migration_contacts_v1';
    $columns = $workingCopy ? 'ordinal, revision, payload' : 'ordinal, payload';
    $active = $workingCopy ? ' AND retired = 0' : '';
    $action = $request['action'] ?? 'page';
    if ($action === 'metadata') {
        contact_sql_only_keys($request, ['action']);
        return [
            'kind' => 'metadata',
            'sql' => "SELECT JSON_REMOVE(state_json, '$.localContacts') AS payload FROM admin_state WHERE id = 1",
            'args' => [],
        ];
    }
    if ($action === 'by-id') {
        contact_sql_only_keys($request, ['action', 'id']);
        $id = contact_sql_text($request['id'] ?? null, 'id', 768, false);
        return [
            'kind' => 'one',
            'sql' => "SELECT $columns FROM $table WHERE contact_id = ?$active ORDER BY ordinal LIMIT 2",
            'args' => [$id],
        ];
    }
    if ($action === 'by-ordinal') {
        contact_sql_only_keys($request, ['action', 'ordinal']);
        $ordinal = contact_sql_pos($request['ordinal'] ?? null, 'ordinal', 1, PHP_INT_MAX);
        return [
            'kind' => 'one',
            'sql' => "SELECT $columns FROM $table WHERE ordinal = ?$active",
            'args' => [$ordinal],
        ];
    }
    if ($action !== 'page') {
        throw new InvalidArgumentException('Action inconnue.');
    }
    contact_sql_only_keys($request, ['action', 'after', 'limit', 'city', 'lastNamePrefix', 'firstNamePrefix']);
    $after = contact_sql_pos($request['after'] ?? 0, 'after', 0, PHP_INT_MAX);
    $limit = contact_sql_pos($request['limit'] ?? 50, 'limit', 1, 200);
    $where = ['ordinal > ?'];
    if ($workingCopy) $where[] = 'retired = 0';
    $args = [$after];
    if (isset($request['city'])) {
        $where[] = 'city = ?';
        $args[] = contact_sql_text($request['city'], 'city', 255, true);
    }
    foreach (['lastNamePrefix' => 'last_name', 'firstNamePrefix' => 'first_name'] as $key => $field) {
        if (!isset($request[$key])) {
            continue;
        }
        $where[] = "$field LIKE ? ESCAPE '!'";
        $prefix = contact_sql_text($request[$key], $key, 255, true);
        $args[] = strtr($prefix, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }
    $args[] = $limit + 1; // One extra row gives hasMore without a full COUNT.
    return [
        'kind' => 'page',
        'limit' => $limit,
        'sql' => "SELECT $columns FROM $table WHERE " . implode(' AND ', $where)
               . ' ORDER BY ordinal LIMIT ?',
        'args' => $args,
    ];
}

function contact_sql_only_keys(array $request, array $allowed): void
{
    if (array_diff(array_keys($request), $allowed)) {
        throw new InvalidArgumentException('Paramètre inconnu.');
    }
}

function contact_sql_pos($value, string $key, int $min, int $max): int
{
    if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/D', $value)) {
        if (strlen($value) < strlen((string) PHP_INT_MAX)
            || (strlen($value) === strlen((string) PHP_INT_MAX) && strcmp($value, (string) PHP_INT_MAX) <= 0)) {
            $value = (int) $value;
        }
    }
    if (!is_int($value) || $value < $min || $value > $max) {
        throw new InvalidArgumentException(sprintf('Paramètre %s invalide.', $key));
    }
    return $value;
}

function contact_sql_text($value, string $key, int $max, bool $trim): string
{
    if (is_string($value) && $trim) {
        $value = trim($value);
    }
    if (!is_string($value) || $value === '' || strlen($value) > $max
        || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
        throw new InvalidArgumentException(sprintf('Paramètre %s invalide.', $key));
    }
    return $value;
}

/** Never concatenate a user-provided value into SQL. */
function contact_sql_read(PDO $database, array $plan): array
{
    $query = $database->prepare($plan['sql']);
    foreach ($plan['args'] as $i => $value) {
        $query->bindValue($i + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $query->execute();
    return $query->fetchAll(PDO::FETCH_ASSOC);
}

/** Raw JSON as stored, avoiding conversion of numbers or empty objects in PHP. */
function contact_sql_object(string $raw): string
{
    if (substr(ltrim($raw), 0, 1) !== '{' || substr(rtrim($raw), -1) !== '}') {
        throw new UnexpectedValueException('Objet JSON inattendu dans la source.');
    }
    // MariaDB checked every mirrored payload at copy. The metadata is emitted by JSON_REMOVE.
    return $raw;
}

function contact_sql_read_result(array $plan, array $rows): array
{
    if ($plan['kind'] === 'metadata') {
        return !$rows ? [404, '{"ok":false,"error":"Etat absent."}']
            : [200, '{"ok":true,"state":' . contact_sql_object($rows[0]['payload']) . '}'];
    }
    if ($plan['kind'] === 'one') {
        if (!$rows) {
            return [404, '{"ok":false,"error":"Contact introuvable."}'];
        }
        if (count($rows) > 1) {
            return [409, '{"ok":false,"error":"Identifiant historique ambigu."}'];
        }
        return [200, '{"ok":true,"record":' . contact_sql_record($rows[0]) . '}'];
    }
    $more = count($rows) > $plan['limit'];
    if ($more) {
        array_pop($rows);
    }
    $cursor = $more ? (string) $rows[count($rows) - 1]['ordinal'] : null;
    return [200, '{"ok":true,"records":[' . implode(',', array_map('contact_sql_record', $rows))
        . '],"nextCursor":' . json_encode($cursor, JSON_THROW_ON_ERROR) . '}'];
}

function contact_sql_record(array $row): string
{
    $ordinal = (string) $row['ordinal'];
    if (!preg_match('/^[1-9][0-9]*$/D', $ordinal)) {
        throw new UnexpectedValueException('Ordinal SQL invalide.');
    }
    $revision = '';
    if (isset($row['revision'])) {
        $revision = ',"revision":"' . contact_sql_pos($row['revision'], 'revision', 1, PHP_INT_MAX) . '"';
    }
    return '{"ordinal":"' . $ordinal . '"' . $revision
        . ',"contact":' . contact_sql_object($row['payload']) . '}';
}
