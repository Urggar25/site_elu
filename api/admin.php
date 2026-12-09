<?php
declare(strict_types=1);

// Explicit rehearsal bridge only. The handler gates itself on a private
// configuration flag, an isolated database, an administrator and a session token.
if (($_GET['action'] ?? '') === 'sql-contact-rehearsal') {
    require __DIR__ . '/contact_sql_workbench_api.php';
    exit;
}

function admin_error_response($error, int $status = 500): void
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
    }
    $message = $error instanceof Throwable ? $error->getMessage() : $error;
    echo json_encode([
        'ok' => false,
        'error' => $message !== '' ? $message : 'Erreur serveur administration.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0));
    exit;
}

set_exception_handler(static function (Throwable $error): void {
    admin_error_response($error);
});

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        admin_error_response($error['message'] ?? 'Erreur fatale PHP.');
    }
});

try {
    require __DIR__ . '/config.php';
} catch (Throwable $error) {
    admin_error_response($error);
}

require_once __DIR__ . '/contact_sql_activation.php';

// Production migration procedure (administrators only). Routed before any storage choice.
if (($_GET['action'] ?? '') === 'sql-migration') {
    require __DIR__ . '/contact_sql_migration.php';
    contact_migration_http();
    exit;
}

/** Historical JSON writes stop at the migration write lock. Fails closed if the phase is unreadable. */
function admin_legacy_write_guard(): void
{
    if (!contact_sql_legacy_writes_open()) {
        json_response(['ok' => false, 'error' => 'Écritures suspendues : migration SQL des contacts en cours.'], 423);
    }
}

if (defined('SITE_SQL_CONTACT_SCREEN') && SITE_SQL_CONTACT_SCREEN === true && in_array($_GET['action'] ?? '', ['sql-metadata-rehearsal','sql-death-entity-rehearsal'],true)) {
    json_response(['ok'=>false,'error'=>'Anciennes routes de recette désactivées.'],409);
}

function ensure_admin_state_table(): void
{
    ensure_database_schema();
}

function default_admin_state(): array
{
    return default_admin_state_seed();
}

function strip_legacy_admin_seed_records(array $state): array
{
    $seedIds = [
        'localContacts' => ['DURAND_JEAN_12_03_1971'],
        'permanenceRequests' => ['seed-permanence-dossier-communal'],
        'teamTasks' => ['seed-task-qualifier-demandes'],
        'templates' => ['seed-template-accuse-reception', 'seed-template-relance-administration'],
        'notifications' => ['seed-notification-urgent'],
        'activityLog' => ['seed-activity-initialisation'],
    ];
    foreach ($seedIds as $collection => $ids) {
        if (!is_array($state[$collection] ?? null)) {
            continue;
        }
        $state[$collection] = array_values(array_filter(
            $state[$collection],
            static fn($item): bool => !is_array($item) || !in_array($item['id'] ?? '', $ids, true)
        ));
    }
    return $state;
}

function read_admin_state(): array
{
    ensure_admin_state_table();
    $stmt = db()->query('SELECT state_json FROM admin_state WHERE id = 1');
    $row = $stmt->fetch();
    if (!$row) {
        return default_admin_state();
    }
    $json = $row['state_json'] ?: '{}';
    unset($row, $stmt);
    $state = json_decode($json, true);
    unset($json);
    if (!is_array($state)) {
        return default_admin_state();
    }
    $merged = strip_file_placeholders(array_merge(default_admin_state(), $state));
    $cleaned = strip_legacy_admin_seed_records($merged);
    if ($cleaned !== $merged) {
        write_admin_state($cleaned);
    }
    return compact_photo_library_payload($cleaned);
}

function strip_file_placeholders(array $state): array
{
    if (!is_array($state['deathEmailTemplates'] ?? null)) {
        return $state;
    }
    foreach ($state['deathEmailTemplates'] as &$template) {
        if (is_array($template) && ($template['fileData'] ?? '') === '__KEEP_EXISTING_FILE_DATA__') {
            $template['fileData'] = '';
        }
    }
    unset($template);
    return $state;
}

function write_admin_state(array $state): void
{
    admin_legacy_write_guard();
    ensure_admin_state_table();
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0));
    if ($json === false) {
        json_response(['ok' => false, 'error' => 'Etat administration non serialisable : ' . json_last_error_msg()], 400);
    }
    $stmt = db()->prepare(
        'INSERT INTO admin_state (id, state_json, updated_at)
         VALUES (1, ?, NOW())
         ON DUPLICATE KEY UPDATE state_json = VALUES(state_json), updated_at = NOW()'
    );
    $stmt->execute([$json]);
}

function admin_json_encode($value): string
{
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | (defined('JSON_INVALID_UTF8_SUBSTITUTE') ? JSON_INVALID_UTF8_SUBSTITUTE : 0));
    if ($json === false) {
        json_response(['ok' => false, 'error' => 'Etat administration non serialisable : ' . json_last_error_msg()], 400);
    }
    return $json;
}

function read_admin_json_path(string $path)
{
    ensure_admin_state_table();
    $stmt = db()->prepare('SELECT JSON_EXTRACT(state_json, ?) AS value_json FROM admin_state WHERE id = 1');
    $stmt->execute([$path]);
    $raw = $stmt->fetchColumn();
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
}

function admin_partial_update_paths(): array
{
    return [
        'citizenRequests',
        'news',
        'documents',
        'documentFolders',
        'localFolders',
        'teamFolders',
        'templates',
        'parliamentWork',
        'permanenceRequests',
        'permanenceKeywords',
        'teamTasks',
        'calendarEvents',
        'campaignEvents',
        'calendarEventCategories',
        'contactFields',
        'savedContactSearches',
        'institutions',
        'mailTemplates',
        'deletedContactFields',
        'contactKeywords',
        'trombinoscopeCategories',
        'trombinoscopePeople',
        'deathCases',
        'specialLetters',
        'deathRelationOptions',
        'deathLetterTemplate',
        'deathEmailTemplates',
        'addons',
        'notifications',
        'activityLog',
        'campaign',
        'photoLibrary',
        'mobileAdminMenu',
        'filters',
    ];
}

function admin_change_paths(): array
{
    return array_values(array_unique(array_merge(admin_partial_update_paths(), ['localContacts'])));
}

function merge_preserved_death_template_files_from_database(array $templates): array
{
    $previousTemplates = [];
    $previous = read_admin_json_path('$.deathEmailTemplates');
    foreach ((is_array($previous) ? $previous : []) as $template) {
        if (!empty($template['id'])) {
            $previousTemplates[$template['id']] = $template;
        }
    }
    foreach ($templates as &$template) {
        if (!is_array($template)) {
            continue;
        }
        $id = $template['id'] ?? '';
        if (($template['fileData'] ?? '') === '__KEEP_EXISTING_FILE_DATA__') {
            $template['fileData'] = $previousTemplates[$id]['fileData'] ?? '';
        }
        unset($template['fileDataDirty']);
    }
    unset($template);
    return $templates;
}

function write_admin_state_partial(array $state, array $user, string $operation, string $target, string $detail): void
{
    admin_legacy_write_guard();
    ensure_admin_state_table();
    $activity = [
        'id' => bin2hex(random_bytes(12)),
        'userId' => $user['id'],
        'userName' => trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: $user['login'],
        'action' => clean_string($operation ?: 'mise a jour', 120),
        'target' => clean_string($target, 160),
        'detail' => clean_string($detail, 500),
        'createdAt' => gmdate('c'),
    ];
    $state['activityLog'] = array_slice(array_merge([$activity], is_array($state['activityLog'] ?? null) ? $state['activityLog'] : []), 0, 1000);
    if (is_array($state['deathEmailTemplates'] ?? null)) {
        $state['deathEmailTemplates'] = merge_preserved_death_template_files_from_database($state['deathEmailTemplates']);
    }

    $assignments = [];
    $params = [];
    foreach (admin_partial_update_paths() as $key) {
        if (!array_key_exists($key, $state)) {
            continue;
        }
        $assignments[] = "'" . '$.' . $key . "'";
        $assignments[] = 'JSON_EXTRACT(?, "$")';
        $params[] = admin_json_encode($state[$key]);
    }
    if (!$assignments) {
        return;
    }
    $sql = 'UPDATE admin_state SET state_json = JSON_SET(state_json, ' . implode(', ', $assignments) . '), updated_at = NOW() WHERE id = 1';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
}

function write_admin_changes(array $changes, array $user, string $operation, string $target, string $detail): void
{
    admin_legacy_write_guard();
    ensure_admin_state_table();
    $allowed = array_fill_keys(admin_change_paths(), true);
    $cleanChanges = [];
    foreach ($changes as $key => $value) {
        if (isset($allowed[$key])) {
            $cleanChanges[$key] = $value;
        }
    }
    if (is_array($cleanChanges['deathEmailTemplates'] ?? null)) {
        $cleanChanges['deathEmailTemplates'] = merge_preserved_death_template_files_from_database($cleanChanges['deathEmailTemplates']);
    }

    $activity = [
        'id' => bin2hex(random_bytes(12)),
        'userId' => $user['id'],
        'userName' => trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: $user['login'],
        'action' => clean_string($operation ?: 'mise a jour', 120),
        'target' => clean_string($target, 160),
        'detail' => clean_string($detail, 500),
        'createdAt' => gmdate('c'),
    ];

    $assignments = [];
    $params = [];
    foreach ($cleanChanges as $key => $value) {
        $assignments[] = "'$." . $key . "'";
        $assignments[] = 'JSON_EXTRACT(?, "$")';
        $params[] = admin_json_encode($value);
    }
    $assignments[] = "'$.activityLog'";
    $assignments[] = 'JSON_ARRAY_INSERT(COALESCE(JSON_EXTRACT(state_json, "$.activityLog"), JSON_ARRAY()), "$[0]", JSON_EXTRACT(?, "$"))';
    $params[] = admin_json_encode($activity);

    $sql = 'UPDATE admin_state SET state_json = JSON_SET(state_json, ' . implode(', ', $assignments) . '), updated_at = NOW() WHERE id = 1';
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
}

function contact_import_clean_text(string $value): string
{
    $value = preg_replace('/^\xEF\xBB\xBF/', '', $value) ?? $value;
    if ($value === '') {
        return '';
    }
    if (@preg_match('//u', $value) !== 1) {
        $converted = @iconv('Windows-1252', 'UTF-8//IGNORE', $value);
        if ($converted === false) {
            $converted = @iconv('ISO-8859-1', 'UTF-8//IGNORE', $value);
        }
        if ($converted !== false) {
            $value = $converted;
        } else {
            $value = @iconv('UTF-8', 'UTF-8//IGNORE', $value) ?: $value;
        }
    }
    $value = str_replace("\0", '', $value);
    return trim($value);
}

function contact_import_slug(string $value): string
{
    $value = contact_import_clean_text($value);
    $value = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value) ?: $value;
    $value = strtolower($value);
    $value = preg_replace('/[^a-z0-9]+/', '', $value) ?: '';
    return $value;
}

function contact_identity_value(array $contact, array $keys): string
{
    foreach ($keys as $key) {
        $value = trim((string) ($contact[$key] ?? ''));
        if ($value !== '') {
            return $value;
        }
    }
    return '';
}

function contact_date_part(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match)) {
        return $match[3] . '_' . $match[2] . '_' . $match[1];
    }
    if (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{2,4})$/', $value, $match)) {
        $year = strlen($match[3]) === 2 ? '19' . $match[3] : $match[3];
        return str_pad($match[1], 2, '0', STR_PAD_LEFT) . '_' . str_pad($match[2], 2, '0', STR_PAD_LEFT) . '_' . $year;
    }
    return preg_replace('/[^0-9]+/', '_', $value) ?: '';
}

function contact_date_iso(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $value, $match)) {
        return str_pad($match[1], 4, '0', STR_PAD_LEFT) . '-' . str_pad($match[2], 2, '0', STR_PAD_LEFT) . '-' . str_pad($match[3], 2, '0', STR_PAD_LEFT);
    }
    if (preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{2,4})$/', $value, $match)) {
        $year = strlen($match[3]) === 2 ? '19' . $match[3] : str_pad($match[3], 4, '0', STR_PAD_LEFT);
        return $year . '-' . str_pad($match[2], 2, '0', STR_PAD_LEFT) . '-' . str_pad($match[1], 2, '0', STR_PAD_LEFT);
    }
    return $value;
}

function contact_base_id(array $contact): string
{
    $lastName = contact_identity_value($contact, ['usageName', 'lastName', 'nomDusage', 'nom', 'birthName', 'nomDeNaissance']);
    $firstName = contact_identity_value($contact, ['firstName', 'prenom']);
    $date = contact_identity_value($contact, ['birthDate', 'dateNaissance', 'dateDeNaissance']);
    $base = implode('_', [$lastName !== '' ? $lastName : 'nom', $firstName !== '' ? $firstName : 'prenom', contact_date_part($date)]);
    $base = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $base) ?: $base;
    $base = strtoupper((string) preg_replace('/[^A-Za-z0-9_]+/', '_', $base));
    $base = trim((string) preg_replace('/_+/', '_', $base), '_');
    return $base !== '' ? $base : 'CONTACT';
}

function normalize_import_contact(array $contact, array &$usedIds): ?array
{
    $now = gmdate('c');
    $contact = array_merge([
        'id' => '',
        'keywords' => [],
        'comments' => [],
        'createdAt' => $now,
        'updatedAt' => $now,
    ], $contact);

    $firstName = contact_identity_value($contact, ['firstName', 'prenom']);
    $lastName = contact_identity_value($contact, ['lastName', 'nom', 'usageName', 'nomDusage', 'birthName', 'nomDeNaissance']);
    $usageName = contact_identity_value($contact, ['usageName', 'nomDusage', 'lastName', 'nom']);
    $birthName = contact_identity_value($contact, ['birthName', 'nomDeNaissance']);
    $birthDate = contact_identity_value($contact, ['birthDate', 'dateNaissance', 'dateDeNaissance']);

    if ($firstName !== '') {
        $contact['firstName'] = $firstName;
    }
    if ($lastName !== '') {
        $contact['lastName'] = $lastName;
    }
    if ($usageName !== '' || $lastName !== '') {
        $contact['usageName'] = $usageName !== '' ? $usageName : $lastName;
    }
    if ($birthName !== '') {
        $contact['birthName'] = $birthName;
    }
    if ($birthDate !== '') {
        $contact['birthDate'] = contact_date_iso($birthDate);
    }
    if (empty($contact['category'])) {
        $contact['category'] = 'autre';
    }
    if (!is_array($contact['keywords'])) {
        $contact['keywords'] = preg_split('/[,;]/', (string) $contact['keywords']) ?: [];
    }
    $contact['keywords'] = array_values(array_filter(array_map(static fn($item): string => trim((string) $item), $contact['keywords'])));

    if (trim((string) ($contact['firstName'] ?? '')) === '' && trim((string) ($contact['lastName'] ?? '')) === '' && trim((string) ($contact['email'] ?? '')) === '' && trim((string) ($contact['organization'] ?? '')) === '') {
        return null;
    }

    $baseId = contact_base_id($contact);
    $id = $baseId;
    $suffix = 2;
    while (isset($usedIds[$id])) {
        $id = $baseId . '_' . $suffix;
        $suffix++;
    }
    $contact['id'] = $id;
    $usedIds[$id] = true;
    return $contact;
}

function contact_import_aliases(array $state): array
{
    $fields = [];
    foreach (($state['contactFields'] ?? []) as $field) {
        if (!empty($field['id'])) {
            $fields[(string) $field['id']] = (string) ($field['label'] ?? $field['id']);
        }
    }
    $aliases = [
        'id' => 'id',
        'prenom' => 'firstName',
        'firstname' => 'firstName',
        'nom' => 'lastName',
        'lastname' => 'lastName',
        'nomusage' => 'usageName',
        'nomdusage' => 'usageName',
        'usagename' => 'usageName',
        'nomnaissance' => 'birthName',
        'nomdenaissance' => 'birthName',
        'birthname' => 'birthName',
        'email' => 'email',
        'mail' => 'email',
        'mobile' => 'mobile',
        'telephone' => 'phone',
        'phone' => 'phone',
        'ville' => 'city',
        'city' => 'city',
        'codepostal' => 'postalCode',
        'postalcode' => 'postalCode',
        'numero' => 'streetNumber',
        'rue' => 'streetName',
        'categorie' => 'category',
        'category' => 'category',
        'organisation' => 'organization',
        'organization' => 'organization',
        'role' => 'role',
        'fonction' => 'role',
        'profession' => 'profession',
        'genre' => 'gender',
        'sexe' => 'gender',
        'datenaissance' => 'birthDate',
        'datedenaissance' => 'birthDate',
        'birthdate' => 'birthDate',
        'datedeces' => 'deathDateApprox',
        'deathdateapprox' => 'deathDateApprox',
        'tags' => 'keywords',
        'tag' => 'keywords',
        'motscles' => 'keywords',
        'motsclefs' => 'keywords',
        'keywords' => 'keywords',
        'notes' => 'notes',
    ];
    foreach ($fields as $id => $label) {
        $aliases[contact_import_slug($id)] = $id;
        $aliases[contact_import_slug($label)] = $id;
    }
    return $aliases;
}

function contact_import_allowed_fields(array $state): array
{
    $fields = [
        'id' => true,
        'title' => true,
        'firstName' => true,
        'lastName' => true,
        'usageName' => true,
        'birthName' => true,
        'email' => true,
        'mobile' => true,
        'phone' => true,
        'city' => true,
        'postalCode' => true,
        'streetNumber' => true,
        'streetName' => true,
        'streetNameFull' => true,
        'category' => true,
        'organization' => true,
        'role' => true,
        'profession' => true,
        'gender' => true,
        'birthDate' => true,
        'deathDateApprox' => true,
        'emailCampaignStatus' => true,
        'keywords' => true,
        'notes' => true,
    ];
    foreach (($state['contactFields'] ?? []) as $field) {
        if (!empty($field['id'])) {
            $fields[(string) $field['id']] = true;
        }
    }
    return $fields;
}

function clean_contact_import_mapping(array $mapping, array $state): array
{
    $allowed = contact_import_allowed_fields($state);
    return array_map(static function ($fieldId) use ($allowed): string {
        $fieldId = trim((string) $fieldId);
        return isset($allowed[$fieldId]) ? $fieldId : '';
    }, $mapping);
}

function import_contacts_from_csv(string $path, array &$state, array $submittedMapping = []): int
{
    $handle = fopen($path, 'rb');
    if (!$handle) {
        json_response(['ok' => false, 'error' => 'Fichier CSV illisible.'], 400);
    }
    $headers = fgetcsv($handle, 0, ';');
    if ($headers === false || !is_array($headers)) {
        fclose($handle);
        json_response(['ok' => false, 'error' => 'CSV vide.'], 400);
    }
    if (count($headers) === 1 && strpos((string) $headers[0], ',') !== false) {
        rewind($handle);
        $headers = fgetcsv($handle, 0, ',');
        $delimiter = ',';
    } else {
        $delimiter = ';';
    }
    $aliases = contact_import_aliases($state);
    $headers = array_map(static fn($header): string => contact_import_clean_text((string) $header), $headers ?: []);
    $mapping = $submittedMapping
        ? array_slice(clean_contact_import_mapping($submittedMapping, $state), 0, count($headers))
        : array_map(static fn($header): string => $aliases[contact_import_slug((string) $header)] ?? '', $headers);
    if (count($mapping) < count($headers)) {
        $mapping = array_pad($mapping, count($headers), '');
    }
    $existing = [];
    foreach (($state['localContacts'] ?? []) as $contact) {
        if (!empty($contact['id'])) {
            $existing[(string) $contact['id']] = $contact;
        }
    }
    $usedIds = array_fill_keys(array_keys($existing), true);
    $count = 0;
    while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
        $contact = [];
        foreach ($mapping as $index => $fieldId) {
            if ($fieldId === '') {
                continue;
            }
            $value = contact_import_clean_text((string) ($row[$index] ?? ''));
            if ($value === '') {
                continue;
            }
            $contact[$fieldId] = $fieldId === 'keywords' ? preg_split('/[,;]/', $value) : $value;
        }
        $previousId = trim((string) ($contact['id'] ?? ''));
        if ($previousId !== '' && isset($existing[$previousId])) {
            unset($usedIds[$previousId]);
        }
        $normalized = normalize_import_contact($contact, $usedIds);
        if ($normalized === null) {
            continue;
        }
        $existing[$normalized['id']] = array_merge($existing[$normalized['id']] ?? [], $normalized, ['updatedAt' => gmdate('c')]);
        $count++;
    }
    fclose($handle);
    $state['localContacts'] = array_values($existing);
    return $count;
}

function merge_preserved_admin_files(array $state, array $previous): array
{
    $previousTemplates = [];
    foreach (($previous['deathEmailTemplates'] ?? []) as $template) {
        if (!empty($template['id'])) {
            $previousTemplates[$template['id']] = $template;
        }
    }

    foreach (($state['deathEmailTemplates'] ?? []) as &$template) {
        $id = $template['id'] ?? '';
        if (($template['fileData'] ?? '') === '__KEEP_EXISTING_FILE_DATA__') {
            $template['fileData'] = $previousTemplates[$id]['fileData'] ?? '';
        }
        unset($template['fileDataDirty']);
    }
    unset($template);

    return $state;
}

function append_activity(array &$state, array $user, string $action, string $target, string $detail = ''): void
{
    if (!is_array($state['activityLog'] ?? null)) {
        $state['activityLog'] = [];
    }
    array_unshift($state['activityLog'], [
        'id' => bin2hex(random_bytes(12)),
        'userId' => $user['id'],
        'userName' => trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: $user['login'],
        'action' => clean_string($action, 120),
        'target' => clean_string($target, 160),
        'detail' => clean_string($detail, 500),
        'createdAt' => gmdate('c'),
    ]);
    $state['activityLog'] = array_slice($state['activityLog'], 0, 1000);
}

// Never fetch or decode an entire collection for a targeted mutation.
function admin_entity_path(PDO $database, string $collection, string $field, string $id, bool $sqlDeath=false): ?string
{
    $stateTable = $sqlDeath ? sql_admin_metadata_table(true) : 'admin_state';
    // JSON_SEARCH uses LIKE patterns. Escape all pattern characters explicitly.
    $pattern = strtr($id, ['!' => '!!', '%' => '!%', '_' => '!_']);
    $query = $database->prepare("SELECT JSON_UNQUOTE(JSON_SEARCH(state_json, 'one', ?, '!', ?)) FROM {$stateTable} WHERE id = 1");
    $query->execute([$pattern, '$.' . $collection . '[*].' . $field]);
    $path = $query->fetchColumn();
    $suffix = '.' . $field;
    if (!is_string($path) || substr($path, -strlen($suffix)) !== $suffix) return null;
    $path = substr($path, 0, -strlen($suffix));
    if (!preg_match('/^\$\.' . preg_quote($collection, '/') . '\[\d+\]$/D', $path)) {
        throw new RuntimeException('Chemin JSON cible invalide.');
    }
    $check = $database->prepare('SELECT JSON_UNQUOTE(JSON_EXTRACT(state_json, ?)) FROM ' . $stateTable . ' WHERE id = 1');
    $check->execute([$path . $suffix]);
    if ($check->fetchColumn() !== $id) throw new RuntimeException('Identifiant cible ambigu.');
    return $path;
}

function admin_entity_read(PDO $database, string $path, bool $sqlDeath=false): ?array
{
    $stateTable = $sqlDeath ? sql_admin_metadata_table(true) : 'admin_state';
    $query = $database->prepare('SELECT JSON_EXTRACT(state_json, ?) FROM ' . $stateTable . ' WHERE id = 1');
    $query->execute([$path]);
    $row = json_decode((string) $query->fetchColumn(), true);
    return is_array($row) ? $row : null;
}

function write_admin_entity_updates(array $updates, array $user, string $operation, string $target, string $detail, bool $sqlDeath = false, ?string $expectedMetadataVersion = null): void
{
    if (!$sqlDeath) admin_legacy_write_guard();
    $allowedCollections = ['localContacts', 'specialLetters', 'deathCases', 'permanenceRequests'];
    if (!$updates || count($updates) > 6) {
        json_response(['ok' => false, 'error' => 'Mise a jour ciblee invalide.'], 400);
    }
    if (!$sqlDeath) ensure_admin_state_table();
    $database = db();
    $stateTable = $sqlDeath ? sql_admin_metadata_table(true) : 'admin_state';
    $setUpdatedAt = $stateTable === 'migration_admin_metadata_v1'
        ? 'GREATEST(NOW(6), updated_at + INTERVAL 1 MICROSECOND)' : 'NOW()';
    $database->beginTransaction();
    try {
        // Same lock order as lifecycle operations: index singleton, metadata, then contact.
        if ($sqlDeath) contact_sql_admin_lock($database);
        $deathCaseForContact = null;
        $lock = $database->query('SELECT id FROM ' . $stateTable . ' WHERE id = 1 FOR UPDATE');
        if (!$lock->fetchColumn()) throw new RuntimeException('Etat administration introuvable.');
        $lock->closeCursor();
        if ($expectedMetadataVersion!==null) {
            $current=(string)$database->query('SELECT CAST(UNIX_TIMESTAMP(updated_at) AS CHAR) FROM '.$stateTable.' WHERE id=1')->fetchColumn();
            if (!hash_equals($current,$expectedMetadataVersion)) throw new ContactSqlRevisionConflict('Métadonnées modifiées, rechargez la page.');
        }
        foreach ($updates as $update) {
            $collection = (string) ($update['collection'] ?? '');
            $id = clean_string($update['id'] ?? '', 160);
            $lookupId = clean_string($update['lookupId'] ?? $id, 160);
            $value = $update['value'] ?? null;
            $remove = !empty($update['remove']);
            if (!in_array($collection, $allowedCollections, true) || $id === '' ||
                (!$remove && (!is_array($value) || (string) ($value['id'] ?? '') !== $id))) {
                throw new InvalidArgumentException('Enregistrement cible invalide.');
            }
            if ($remove && ($collection !== 'deathCases' || !can_administer($user))) {
                throw new InvalidArgumentException('Suppression non autorisee.');
            }
            if ($sqlDeath && $collection === 'localContacts') {
                if ($deathCaseForContact === null) throw new InvalidArgumentException('Dossier associé requis.');
                contact_sql_admin_apply_death($database, $id, $deathCaseForContact, $value);
                continue;
            }
            $path = admin_entity_path($database, $collection, 'id', $lookupId, $sqlDeath);
            if ($path === null && $lookupId !== $id) $path = admin_entity_path($database, $collection, 'id', $id, $sqlDeath);
            if ($sqlDeath && $collection === 'deathCases') {
                $old = $path !== null ? admin_entity_read($database, $path, $sqlDeath) : null;
                if ($path !== null && !is_string($update['expectedUpdatedAt'] ?? null)) {
                    throw new ContactSqlRevisionConflict('Version du dossier requise.');
                }
                if ($path === null && ($remove || empty($update['insertIfMissing']) || isset($update['expectedUpdatedAt']))) {
                    throw new ContactSqlRevisionConflict('Dossier modifié ou absent.');
                }
                if ($old !== null && (string) ($old['updatedAt'] ?? '') !== $update['expectedUpdatedAt']) {
                    throw new ContactSqlRevisionConflict('Dossier modifié par une autre session.');
                }
                if (!$remove) {
                    if (count($updates)===1 && ($old===null || ($old['deathDate'] ?? '')!==($value['deathDate'] ?? ''))) {
                        throw new InvalidArgumentException('La fiche du défunt doit accompagner cette modification.');
                    }
                    contact_sql_admin_death_refs($database, $value, $old === null ? null : ($old['deceasedId'] ?? ''), $old === null);
                    $deathCaseForContact = $value;
                }
            }
            if ($path !== null && $collection === 'deathCases' && isset($update['expectedUpdatedAt'])) {
                $old = admin_entity_read($database, $path, $sqlDeath);
                if ((string) ($old['updatedAt'] ?? '') !== (string) $update['expectedUpdatedAt'] && ($remove || $old != $value)) {
                    throw new RuntimeException('Dossier modifie par une autre session. Rechargez avant de recommencer.');
                }
            }
            if ($remove) {
                if ($path !== null) {
                    $stmt = $database->prepare('UPDATE ' . $stateTable . ' SET state_json = JSON_REMOVE(state_json, ?), updated_at = ' . $setUpdatedAt . ' WHERE id = 1');
                    $stmt->execute([$path]);
                }
                if (admin_entity_path($database, $collection, 'id', $id, $sqlDeath) !== null) throw new RuntimeException('Suppression non verifiee.');
                continue;
            }
            if ($path !== null) {
                $stmt = $database->prepare('UPDATE ' . $stateTable . ' SET state_json = JSON_SET(state_json, ?, JSON_EXTRACT(?, "$")), updated_at = ' . $setUpdatedAt . ' WHERE id = 1');
                $stmt->execute([$path, admin_json_encode($value)]);
            } elseif (!empty($update['insertIfMissing'])) {
                if ($collection === 'deathCases' && !empty($value['deceasedId']) &&
                    admin_entity_path($database, $collection, 'deceasedId', (string) $value['deceasedId'], $sqlDeath) !== null) {
                    throw new RuntimeException('Un dossier existe deja pour ce defunt. Rechargez la liste.');
                }
                $root = '$.' . $collection;
                // Initialise missing arrays; append at their root, not at a possibly absent index.
                $stmt = $database->prepare('UPDATE ' . $stateTable . ' SET state_json = JSON_SET(state_json, ?, JSON_ARRAY_APPEND(CASE WHEN JSON_TYPE(JSON_EXTRACT(state_json, ?)) = "ARRAY" THEN JSON_EXTRACT(state_json, ?) ELSE JSON_ARRAY() END, "$", JSON_EXTRACT(?, "$"))), updated_at = ' . $setUpdatedAt . ' WHERE id = 1');
                $stmt->execute([$root, $root, $root, admin_json_encode($value)]);
            } else {
                throw new RuntimeException('Enregistrement cible introuvable : ' . $collection);
            }
            $savedPath = admin_entity_path($database, $collection, 'id', $id, $sqlDeath);
            if ($savedPath === null || admin_entity_read($database, $savedPath, $sqlDeath) != $value) {
                throw new RuntimeException('Verification de sauvegarde echouee : ' . $collection);
            }
        }
        $activity = [
            'id' => bin2hex(random_bytes(12)),
            'userId' => $user['id'],
            'userName' => trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: $user['login'],
            'action' => clean_string($operation ?: 'mise a jour', 120),
            'target' => clean_string($target, 160),
            'detail' => clean_string($detail, 500),
            'createdAt' => gmdate('c'),
        ];
        $stmt = $database->prepare('UPDATE ' . $stateTable . ' SET state_json = JSON_SET(state_json, "$.activityLog", JSON_ARRAY_INSERT(COALESCE(JSON_EXTRACT(state_json, "$.activityLog"), JSON_ARRAY()), "$[0]", JSON_EXTRACT(?, "$"))), updated_at = ' . $setUpdatedAt . ' WHERE id = 1');
        $stmt->execute([admin_json_encode($activity)]);
        $database->commit();
    } catch (Throwable $error) {
        if ($database->inTransaction()) $database->rollBack();
        throw $error;
    }
}

/**
 * Suppression par identifiants exécutée sur l'état courant, dans une transaction.
 * Contrairement à une sauvegarde complète de localContacts depuis le navigateur,
 * cette action ne peut pas réintroduire des contacts par un instantané périmé.
 */
/**
 * Réparation ciblée de champs texte : chaque remplacement exige la valeur source
 * exacte encore présente en base. Les identifiants et références ne sont jamais mutés.
 */
/**
 * Correction collective de valeurs textuelles identiques : chaque lot est atomique.
 * Le nombre d'occurrences attendu doit correspondre exactement à l'état actuel.
 * On ne corrige jamais les identifiants, e-mails, mots-clés ni les liens.
 */
function repair_admin_contact_groups(array $groups,array $user): array
{
    admin_legacy_write_guard();
    if(!can_administer($user))json_response(['ok'=>false,'error'=>'Action réservée aux administrateurs.'],403);
    if(!$groups||count($groups)>15)json_response(['ok'=>false,'error'=>'Un lot de groupes doit contenir de 1 à 15 valeurs.'],400);
    $denied=array_fill_keys(['id','keywords','tags','email','mobile','phone','telephone','birthDate','createdAt','updatedAt','gender','deathDateApprox','institutionId','contactId','externalId'],true);
    $normalized=[];
    foreach($groups as $group){
        if(!is_array($group))json_response(['ok'=>false,'error'=>'Groupe invalide.'],400);
        $field=$group['field']??null;$from=$group['from']??null;$to=$group['to']??null;$expected=$group['expected']??null;
        if(!is_string($field)||!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D',$field)||isset($denied[$field])||
           !is_string($from)||!is_string($to)||$to===''||$to===$from||
           strlen($from)>1500||strlen($to)>1500||strpos($to,"\xEF\xBF\xBD")!==false||
           !is_int($expected)||$expected<1||$expected>300000){
           json_response(['ok'=>false,'error'=>'Champ ou valeur de groupe invalide.'],400);
        }
        $key=$field."\0".$from;
        if(isset($normalized[$key]))json_response(['ok'=>false,'error'=>'Groupe dupliqué dans le lot.'],400);
        $normalized[$key]=['field'=>$field,'from'=>$from,'to'=>$to,'expected'=>$expected,'actual'=>0];
    }
    ensure_admin_state_table();
    $db=db();$db->beginTransaction();
    try{
        $query=$db->query('SELECT state_json FROM admin_state WHERE id = 1 FOR UPDATE');
        $json=$query->fetchColumn();
        if(!is_string($json))throw new RuntimeException('Base administrative introuvable.');
        $state=json_decode($json,true,512,JSON_THROW_ON_ERROR);unset($json,$query);
        if(!is_array($state['localContacts']??null))throw new RuntimeException('Contacts invalides.');
        $fields=[];
        foreach($normalized as $group)$fields[$group['field']]=true;
        foreach($state['localContacts'] as &$contact){
            if(!is_array($contact)||($contact['entityType']??'')==='institution')continue;
            foreach($fields as $field=>$_){
                $value=$contact[$field]??null;
                if(!is_string($value))continue;
                $key=$field."\0".$value;
                if(!isset($normalized[$key]))continue;
                $contact[$field]=$normalized[$key]['to'];
                $normalized[$key]['actual']++;
            }
        }
        unset($contact);
        $count=0;
        foreach($normalized as $group){
            if($group['expected']!==$group['actual']){
                throw new RuntimeException('Des fiches ont changé depuis le diagnostic ('.$group['field'].'). Actualisez le diagnostic avant de réessayer.');
            }
            $count+=$group['actual'];
        }
        append_activity($state,$user,'réparation','contacts',$count.' champ(s) corrigé(s) par groupes');
        $save=$db->prepare('UPDATE admin_state SET state_json = ?, updated_at = NOW() WHERE id = 1');
        $save->execute([admin_json_encode($state)]);
        $db->commit();
        return ['repaired'=>$count];
    }catch(Throwable $error){
        if($db->inTransaction())$db->rollBack();
        throw $error;
    }
}

function repair_admin_contact_fields(array $changes, array $user): array
{
    admin_legacy_write_guard();
    if (!can_administer($user)) json_response(['ok' => false, 'error' => 'Action réservée aux administrateurs.'], 403);
    if (!$changes || count($changes) > 100) {
        json_response(['ok' => false, 'error' => 'Un lot doit contenir entre 1 et 100 corrections.'], 400);
    }
    $denied = array_fill_keys(['id','keywords','tags','email','mobile','phone','telephone','birthDate','createdAt','updatedAt','gender','deathDateApprox','institutionId','contactId','externalId'], true);
    $clean = [];
    foreach ($changes as $change) {
        if (!is_array($change)) json_response(['ok' => false, 'error' => 'Correction invalide.'], 400);
        $id = $change['id'] ?? null;
        $field = $change['field'] ?? null;
        $from = $change['from'] ?? null;
        $to = $change['to'] ?? null;
        if (!is_string($id) || strlen($id) < 1 || strlen($id) > 160 ||
            !is_string($field) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $field) || isset($denied[$field]) ||
            !is_string($from) || !is_string($to) || $to === '' || $from === $to ||
            strlen($from) > 1500 || strlen($to) > 1500 ||
            strpos($to, "\xEF\xBF\xBD") !== false) {
            json_response(['ok' => false, 'error' => 'Champ, identifiant ou valeur de correction non autorisé.'], 400);
        }
        $key = $id . "\0" . $field;
        if (isset($clean[$key])) json_response(['ok' => false, 'error' => 'Correction dupliquée dans le lot.'], 400);
        $clean[$key] = ['id'=>$id,'field'=>$field,'from'=>$from,'to'=>$to];
    }
    ensure_admin_state_table();
    $database = db();
    $database->beginTransaction();
    try {
        $query = $database->query('SELECT state_json FROM admin_state WHERE id = 1 FOR UPDATE');
        $json = $query->fetchColumn();
        if (!is_string($json)) throw new RuntimeException('Base administrative introuvable.');
        $state = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        unset($json,$query);
        if (!is_array($state['localContacts'] ?? null)) throw new RuntimeException('Contacts invalides.');
        $indexes = [];
        foreach ($state['localContacts'] as $index => $contact) {
            if (is_array($contact) && is_string($contact['id'] ?? null)) $indexes[$contact['id']] = $index;
        }
        foreach ($clean as $change) {
            if (!array_key_exists($change['id'], $indexes)) throw new RuntimeException('Contact introuvable : correction annulée.');
            $contactIndex = $indexes[$change['id']];
            $contact = &$state['localContacts'][$contactIndex];
            if (($contact['entityType'] ?? '') === 'institution' ||
                !is_string($contact[$change['field']] ?? null) ||
                $contact[$change['field']] !== $change['from']) {
                throw new RuntimeException('La valeur du contact a changé : correction annulée.');
            }
            $contact[$change['field']] = $change['to'];
            unset($contact);
        }
        append_activity($state,$user,'réparation','contacts',count($clean).' champ(s) encodage corrigé(s)');
        $stateJson = admin_json_encode($state);
        unset($state);
        $save = $database->prepare('UPDATE admin_state SET state_json = ?, updated_at = NOW() WHERE id = 1');
        $save->execute([$stateJson]);
        unset($stateJson);
        $database->commit();
        return ['repaired'=>count($clean)];
    } catch (Throwable $error) {
        if ($database->inTransaction()) $database->rollBack();
        throw $error;
    }
}

function delete_admin_contacts_by_ids(array $submittedIds, array $user): array
{
    admin_legacy_write_guard();
    if (!can_administer($user)) {
        json_response(['ok' => false, 'error' => 'Suppression réservée aux administrateurs.'], 403);
    }
    if (!$submittedIds || count($submittedIds) > 300000) {
        json_response(['ok' => false, 'error' => 'Sélection vide ou trop importante.'], 400);
    }
    $ids = [];
    foreach ($submittedIds as $id) {
        if (!is_string($id) || $id === '' || strlen($id) > 160) {
            json_response(['ok' => false, 'error' => 'Identifiant de contact invalide.'], 400);
        }
        $ids[$id] = true;
    }
    if (count($ids) !== count($submittedIds)) {
        json_response(['ok' => false, 'error' => 'Sélection contenant des identifiants en double.'], 400);
    }
    ensure_admin_state_table();
    $database = db();
    $database->beginTransaction();
    try {
        $statement = $database->query('SELECT state_json FROM admin_state WHERE id = 1 FOR UPDATE');
        $raw = $statement->fetchColumn();
        if (!is_string($raw)) {
            throw new RuntimeException('Base de contacts introuvable.');
        }
        $state = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        unset($raw, $statement);
        if (!is_array($state) || !is_array($state['localContacts'] ?? null)) {
            throw new RuntimeException('Format de la base de contacts invalide.');
        }
        $found = [];
        $remaining = [];
        foreach ($state['localContacts'] as $contact) {
            $id = is_array($contact) ? ($contact['id'] ?? '') : '';
            if (is_string($id) && isset($ids[$id])) {
                if (($contact['entityType'] ?? '') === 'institution') {
                    throw new RuntimeException('La sélection contient une fiche institutionnelle.');
                }
                $found[$id] = true;
            } else {
                $remaining[] = $contact;
            }
        }
        if (count($found) !== count($ids)) {
            throw new RuntimeException('La sélection n’est plus à jour : ' . (count($ids) - count($found)) . ' contact(s) absent(s). Actualisez la recherche puis recommencez.');
        }
        $state['localContacts'] = $remaining;
        unset($remaining);
        foreach (['institutions', 'permanenceRequests', 'teamTasks', 'calendarEvents', 'campaignEvents', 'savedContactSearches', 'deathCases'] as $collection) {
            if (!is_array($state[$collection] ?? null)) $state[$collection] = [];
        }
        foreach ($state['institutions'] as &$item) {
            if (isset($ids[$item['mayorContactId'] ?? ''])) $item['mayorContactId'] = '';
            if (isset($ids[$item['legacyContactId'] ?? ''])) $item['legacyContactId'] = '';
            $item['deputyContactIds'] = array_values(array_filter($item['deputyContactIds'] ?? [], static fn($id) => !isset($ids[$id])));
        }
        unset($item);
        foreach ($state['permanenceRequests'] as &$item) {
            if (isset($ids[$item['contactId'] ?? ''])) $item['contactId'] = '';
        }
        unset($item);
        foreach ($state['teamTasks'] as &$item) {
            if (isset($ids[$item['linkedContactId'] ?? ''])) $item['linkedContactId'] = '';
        }
        unset($item);
        foreach ($state['calendarEvents'] as &$item) {
            $item['contactIds'] = array_values(array_filter($item['contactIds'] ?? [], static fn($id) => !isset($ids[$id])));
            foreach (($item['attendanceByDate'] ?? []) as $day => $rows) {
                $item['attendanceByDate'][$day] = array_values(array_filter(is_array($rows) ? $rows : [], static fn($row) => !isset($ids[$row['contactId'] ?? ''])));
            }
        }
        unset($item);
        foreach ($state['campaignEvents'] as &$item) {
            $item['participants'] = array_values(array_filter($item['participants'] ?? [], static fn($row) => !isset($ids[$row['contactId'] ?? ''])));
        }
        unset($item);
        foreach ($state['savedContactSearches'] as &$item) {
            foreach (['includeIds', 'excludeIds', 'snapshotIds'] as $field) {
                if (is_array($item[$field] ?? null)) {
                    $item[$field] = array_values(array_filter($item[$field], static fn($id) => !isset($ids[$id])));
                }
            }
        }
        unset($item);
        foreach ($state['deathCases'] as &$item) {
            if (isset($ids[$item['deceasedId'] ?? ''])) $item['deceasedId'] = '';
            $item['relatives'] = array_values(array_filter($item['relatives'] ?? [], static fn($row) => !isset($ids[$row['contactId'] ?? ''])));
        }
        unset($item);
        append_activity($state, $user, 'suppression', 'contacts', count($ids) . ' contact(s) supprimé(s) en base');
        $expectedRemaining = count($state['localContacts']);
        $json = admin_json_encode($state);
        unset($state);
        $save = $database->prepare('UPDATE admin_state SET state_json = ?, updated_at = NOW() WHERE id = 1');
        $save->execute([$json]);
        unset($json);
        $check = $database->query('SELECT JSON_LENGTH(JSON_EXTRACT(state_json, "$.localContacts")) FROM admin_state WHERE id = 1');
        if ((int)$check->fetchColumn() !== $expectedRemaining) {
            throw new RuntimeException('Vérification de suppression échouée : transaction annulée.');
        }
        $database->commit();
        return ['deleted' => count($ids), 'remaining' => $expectedRemaining];
    } catch (Throwable $error) {
        if ($database->inTransaction()) $database->rollBack();
        throw $error;
    }
}

// Separate entry point for a staged admin client. It cannot emit all contacts.
if (($_GET['action'] ?? '') === 'sql-metadata-rehearsal') {
    require_once __DIR__ . '/contact_sql_metadata.php';
    if (!sql_admin_compact_enabled()) {
        http_response_code(404);
        exit;
    }
    require_once __DIR__ . '/contact_sql_workbench_guard.php';
    require_once __DIR__ . '/contact_sql_read_model.php';
    contact_workbench_require_admin();
    $method=$_SERVER['REQUEST_METHOD'] ?? '';
    if (!in_array($method,['GET','POST'],true)) {
        header('Allow: GET, POST');
        json_response(['ok'=>false,'error'=>'Méthode non autorisée.'],405);
    }
    if ($method==='POST' && !contact_workbench_token_matches(
        $_SESSION['contact_workbench_csrf'] ?? null, $_SERVER['HTTP_X_CONTACT_WORKBENCH_TOKEN'] ?? null
    )) {
        json_response(['ok'=>false,'error'=>'Jeton de session invalide.'],403);
    }
    $actor=clean_string($_SESSION['user_id'],64);
    session_write_close();
    try {
        if ($method==='POST') {
            if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') {
                json_response(['ok'=>false,'error'=>'Type de requête invalide.'],415);
            }
            $raw=file_get_contents('php://input',false,null,0,524289);
            if ($raw===false || strlen($raw)>524288) json_response(['ok'=>false,'error'=>'Requête trop volumineuse.'],413);
            $input=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
            if (!is_array($input) || !is_array($input['changes'] ?? null) || !is_string($input['version'] ?? null)) {
                throw new InvalidArgumentException('Données compactes ou version invalides.');
            }
            $v=sql_admin_save_compact(db(),$input['changes'],$input['version'],[
                'id'=>bin2hex(random_bytes(12)), 'userId'=>$actor, 'userName'=>'Compte de test',
                'action'=>clean_string($input['operation'] ?? 'mise a jour',120),
                'target'=>clean_string($input['target'] ?? 'administration',160),
                'detail'=>clean_string($input['detail'] ?? '',500), 'createdAt'=>gmdate('c'),
            ]);
            json_response(['ok'=>true,'verified'=>true,'partial'=>true,'version'=>$v]);
        }
        $row=db()->query('SELECT state_json, CAST(UNIX_TIMESTAMP(updated_at) AS CHAR) AS version
            FROM migration_admin_metadata_v1 WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        if (!$row) json_response(['ok'=>false,'error'=>'Métadonnées SQL non initialisées.'],503);
        $state=contact_sql_object($row['state_json']);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo '{"ok":true,"storage":"sql-rehearsal","version":'
          . json_encode($row['version'], JSON_THROW_ON_ERROR) . ',"state":' . $state . '}';
    } catch (SqlAdminMetadataConflict $e) {
        json_response(['ok'=>false,'error'=>$e->getMessage()],409);
    } catch (InvalidArgumentException | JsonException $e) {
        json_response(['ok'=>false,'error'=>'Modifications non compatibles avec cette copie SQL.'],400);
    } catch (Throwable $e) {
        json_response(['ok'=>false,'error'=>'Métadonnées SQL indisponibles.'],503);
    }
    exit;
}

// Opt-in replay of the current death-case POST contract against a restored copy.
if (($_GET['action'] ?? '') === 'sql-death-entity-rehearsal') {
    if (!defined('SITE_SQL_DEATH_ENTITY_REHEARSAL') || SITE_SQL_DEATH_ENTITY_REHEARSAL !== true
        || !defined('DB_NAME') || !preg_match('/^[a-zA-Z0-9_]+_migration$/D', DB_NAME)) {
        http_response_code(404);
        exit;
    }
    require_once __DIR__ . '/contact_sql_workbench_guard.php';
    require_once __DIR__ . '/contact_sql_admin_bridge.php';
    contact_workbench_require_admin();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        json_response(['ok'=>false,'error'=>'Méthode non autorisée.'],405);
    }
    if (!contact_workbench_token_matches($_SESSION['contact_workbench_csrf'] ?? null, $_SERVER['HTTP_X_CONTACT_WORKBENCH_TOKEN'] ?? null)) {
        json_response(['ok'=>false,'error'=>'Jeton de session invalide.'],403);
    }
    $actor=clean_string($_SESSION['user_id'],64);
    session_write_close();
    try {
        $raw=file_get_contents('php://input',false,null,0,524289);
        if ($raw===false || strlen($raw)>524288) json_response(['ok'=>false,'error'=>'Requête trop volumineuse.'],413);
        $data=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($data['entityUpdates'] ?? null)) throw new InvalidArgumentException('Lot dossier décès invalide.');
        contact_sql_death_batch($data['entityUpdates']);
        write_admin_entity_updates($data['entityUpdates'], ['id'=>$actor,'login'=>'Compte de test','role'=>'admin'],
            clean_string($data['operation'] ?? 'mise a jour',80), 'dossier deces', clean_string($data['detail'] ?? '',500), true);
        $version=(string)db()->query('SELECT UNIX_TIMESTAMP(updated_at) FROM ' . sql_admin_metadata_table(true) . ' WHERE id=1')->fetchColumn();
        json_response(['ok'=>true,'verified'=>true,'partial'=>true,'version'=>$version]);
    } catch (ContactSqlRevisionConflict | ContactSqlProtected $error) {
        json_response(['ok'=>false,'error'=>$error->getMessage()],409);
    } catch (InvalidArgumentException | JsonException $error) {
        json_response(['ok'=>false,'error'=>'Lot dossier décès invalide.'],400);
    } catch (Throwable $error) {
        json_response(['ok'=>false,'error'=>'Sauvegarde SQL de test indisponible.'],503);
    }
}

// One storage authority: the rehearsal flag on an isolated copy, or the production phase.
// Old clients cannot submit full-state or entity updates once SQL serves the contacts.
$sqlServing = contact_sql_production_serving();
if ((defined('SITE_SQL_CONTACT_SCREEN') && SITE_SQL_CONTACT_SCREEN === true) || $sqlServing) {
    require_once __DIR__.'/contact_sql_screen.php';
    header('Cache-Control: private, no-store');
    if (!contact_screen_enabled()) json_response(['ok'=>false,'error'=>'Configuration SQL invalide.'],503);
    $actor=require_moderator();
    if ($sqlServing && contact_sql_production_phase()==='verifying' && !can_administer($actor)) {
        json_response(['ok'=>false,'error'=>'Migration SQL des contacts en cours de vérification. Réessayez plus tard.'],503);
    }
    $method=$_SERVER['REQUEST_METHOD'] ?? '';
    $route=$_GET['action'] ?? '';
    if (empty($_SESSION['contact_screen_csrf'])) $_SESSION['contact_screen_csrf']=bin2hex(random_bytes(32));
    $token=$_SESSION['contact_screen_csrf'];
    session_write_close();
    try {
        $database=db();
        contact_screen_ready($database);
        if ($method==='GET' && $route==='version') {
            $version=(string)$database->query('SELECT CAST(UNIX_TIMESTAMP(updated_at) AS CHAR) FROM migration_admin_metadata_v1 WHERE id=1')->fetchColumn();
            json_response(['ok'=>true,'version'=>$version,'storage'=>'sql-screen']);
        }
        if ($method==='GET' && $route==='') {
            $meta=contact_screen_state($database);
            $keywords=$database->query('SELECT CONVERT(k.keyword_id USING utf8mb4) AS id,COUNT(*) AS total FROM migration_contact_keyword_v1 k JOIN migration_contacts_work_v1 c ON c.ordinal=k.ordinal JOIN migration_contact_search_v1 s ON s.ordinal=k.ordinal WHERE c.retired=0 AND s.institution=0 GROUP BY k.keyword_id')->fetchAll(PDO::FETCH_ASSOC);
            json_response(['ok'=>true,'storage'=>'sql-screen','state'=>$meta['state'],'version'=>$meta['version'],'csrf'=>$token,'keywords'=>$keywords,
                'permissions'=>['moderate'=>true,'publish'=>can_collaborate($actor),'admin'=>can_administer($actor)]]);
        }
        if ($method==='POST' && in_array($route,['import-contacts','import-contacts-json'],true)) {
            if (!is_string($_SERVER['HTTP_X_CONTACT_SCREEN_TOKEN'] ?? null)||!hash_equals($token,$_SERVER['HTTP_X_CONTACT_SCREEN_TOKEN'])) json_response(['ok'=>false,'error'=>'Jeton de session invalide.'],403);
            $file=$_FILES['file'] ?? [];
            if (empty($file['tmp_name'])||!is_uploaded_file($file['tmp_name'])||($file['size'] ?? 0)>8388608) json_response(['ok'=>false,'error'=>'Fichier absent ou supérieur à 8 Mio.'],400);
            $meta=contact_screen_state($database);
            $rows=[];
            if ($route==='import-contacts-json') {
                $parsed=json_decode(file_get_contents($file['tmp_name']),true,64,JSON_THROW_ON_ERROR);
                $rows=$parsed['localContacts'] ?? $parsed;
                if (!is_array($rows)||!array_is_list($rows)) throw new InvalidArgumentException('Liste JSON invalide.');
            } else {
                $mapping=json_decode((string)($_POST['mapping'] ?? '[]'),true,8,JSON_THROW_ON_ERROR);
                if (!is_array($mapping)||!array_is_list($mapping)||count($mapping)>150) throw new InvalidArgumentException('Mapping invalide.');
                $fields=contact_screen_fields($meta['state'])+['id'=>'text'];
                $handle=fopen($file['tmp_name'],'rb');
                if (!$handle) throw new InvalidArgumentException('CSV illisible.');
                try {
                    $header=fgetcsv($handle,0,';','"','');
                    $delimiter=';';
                    if (is_array($header)&&count($header)===1&&str_contains((string)$header[0],',')) {
                        rewind($handle);$header=fgetcsv($handle,0,',','"','');$delimiter=',';
                    }
                    if (!$header||count($mapping)!==count($header)) throw new InvalidArgumentException('Mapping incompatible.');
                    foreach ($mapping as $field) if (!is_string($field)||($field!==''&&!isset($fields[$field]))) throw new InvalidArgumentException('Colonne invalide.');
                    while (($row=fgetcsv($handle,0,$delimiter,'"',''))!==false) {
                        $record=[];
                        foreach ($mapping as $index=>$field) {
                            if ($field==='') continue;
                            $v=contact_import_clean_text((string)($row[$index] ?? ''));
                            if ($v==='') continue;
                            $type=$fields[$field];
                            if ($field==='keywords'||$type==='multilist') $v=array_values(array_filter(array_map('trim',preg_split('/[,;]/',$v)?:[]),'strlen'));
                            elseif ($type==='boolean') $v=in_array(strtolower($v),['1','oui','yes','true','vrai','x'],true);
                            elseif ($type==='number') {
                                $n=str_replace(',','.',$v);
                                if (!is_numeric($n)) throw new InvalidArgumentException('Nombre invalide.');
                                $v=$n+0;
                            }
                            $record[$field]=$v;
                        }
                        if ($record) $rows[]=$record;
                        if (count($rows)>5000) throw new InvalidArgumentException('Lot trop volumineux.');
                    }
                } finally {fclose($handle);}
            }
            $result=contact_screen_import($database,$rows,$actor);
            json_response(['ok'=>true]+$result);
        }
        if ($method!=='POST' || $route!=='sql-screen') json_response(['ok'=>false,'error'=>'Cette action historique est désactivée pendant la recette SQL.'],409);
        if (!is_string($_SERVER['HTTP_X_CONTACT_SCREEN_TOKEN'] ?? null)||!hash_equals($token,$_SERVER['HTTP_X_CONTACT_SCREEN_TOKEN'])) json_response(['ok'=>false,'error'=>'Jeton de session invalide.'],403);
        if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0]))!=='application/json') json_response(['ok'=>false,'error'=>'Type invalide.'],415);
        $raw=file_get_contents('php://input',false,null,0,33554433);
        if ($raw===false||strlen($raw)>33554432) json_response(['ok'=>false,'error'=>'Requête trop volumineuse.'],413);
        $input=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        if (!is_array($input)) throw new InvalidArgumentException('Requête invalide.');
        if (($input['action'] ?? '')!=='metadata-changes' && strlen($raw)>1048576) json_response(['ok'=>false,'error'=>'Requête trop volumineuse.'],413);
        if (($input['action'] ?? '')==='metadata-changes') {
            if (!is_array($input['changes'] ?? null)||!is_string($input['version'] ?? null)) throw new InvalidArgumentException('Données compactes invalides.');
            $operation=clean_string($input['operation'] ?? 'mise a jour',80);
            if (in_array($operation,['delete','user-role','user-disable','user-reset-password'],true)&&!can_administer($actor)) json_response(['ok'=>false,'error'=>'Action réservée aux administrateurs.'],403);
            if (in_array($operation,['publish','unpublish','validate'],true)&&!can_collaborate($actor)) json_response(['ok'=>false,'error'=>'Action réservée aux collaborateurs.'],403);
            $activity=['id'=>bin2hex(random_bytes(12)),'userId'=>$actor['id'],
                'userName'=>trim(($actor['first_name'] ?? '').' '.($actor['last_name'] ?? '')) ?: $actor['login'],
                'action'=>$operation,'target'=>clean_string($input['target'] ?? '',120),
                'detail'=>clean_string($input['detail'] ?? '',500),'createdAt'=>gmdate('c')];
            $version=sql_screen_save_independent($database,$input['changes'],$input['version'],$activity);
            json_response(['ok'=>true,'verified'=>true,'version'=>$version]);
        }
        if (($input['action'] ?? '')==='lookup') {
            json_response(['ok'=>true,'rows'=>contact_screen_lookup($database,$input['ids'] ?? [])]);
        }
        if (($input['action'] ?? '')==='death-entity') {
            require_once __DIR__.'/contact_sql_admin_bridge.php';
            if (!is_array($input['entityUpdates'] ?? null)||!is_string($input['version'] ?? null)) throw new InvalidArgumentException('Dossier ou version invalide.');
            contact_sql_death_batch($input['entityUpdates']);
            write_admin_entity_updates($input['entityUpdates'],$actor,clean_string($input['operation'] ?? 'mise a jour',80),'dossier deces','SQL',true,$input['version']);
            $version=(string)$database->query('SELECT CAST(UNIX_TIMESTAMP(updated_at) AS CHAR) FROM migration_admin_metadata_v1 WHERE id=1')->fetchColumn();
            json_response(['ok'=>true,'verified'=>true,'version'=>$version]);
        }
        if (($input['action'] ?? '')==='list-preview') {
            $database->beginTransaction();
            $meta=contact_screen_state($database);
            $item=$input['item']??null;
            if (!is_array($item)||!is_string($item['id']??null)||$item['id']==='') throw new InvalidArgumentException('Liste invalide.');
            $meta['state']['savedContactSearches']=array_values(array_filter($meta['state']['savedContactSearches']??[],static fn($row)=>($row['id']??null)!==$item['id']));
            $meta['state']['savedContactSearches'][]=$item;
            $result=contact_screen_page($database,['savedListId'=>$item['id'],'includeDeceased'=>true,'perPage'=>5],$meta['state']);
            $database->commit();
            json_response(['ok'=>true]+$result);
        }
        if (($input['action'] ?? '')==='page') {
            $pageStart=hrtime(true);
            $database->beginTransaction();
            $filters=$input['filters'] ?? [];
            // Simple searches need only field definitions, not the entire administrative document.
            if (is_array($filters) && !isset($filters['savedListId']) && ($filters['activityKind']??'')==='') {
                $m=$database->query("SELECT JSON_EXTRACT(state_json,'$.contactFields') AS fields,JSON_EXTRACT(state_json,'$.deletedContactFields') AS deleted,CAST(UNIX_TIMESTAMP(updated_at) AS CHAR) AS version FROM migration_admin_metadata_v1 WHERE id=1")->fetch(PDO::FETCH_ASSOC);
                if (!$m) throw new ContactSqlProtected('Métadonnées indisponibles.');
                $meta=['state'=>['contactFields'=>json_decode($m['fields']??'[]',true,512,JSON_THROW_ON_ERROR)??[],'deletedContactFields'=>json_decode($m['deleted']??'[]',true,512,JSON_THROW_ON_ERROR)??[]],'version'=>$m['version']];
            } else $meta=contact_screen_state($database);
            $metaDone=hrtime(true);
            $result=contact_screen_page($database,$filters,$meta['state']);
            $database->commit();
            $result['performance']['metadataMs']=round(($metaDone-$pageStart)/1000000,2);
            $result['performance']['endpointMs']=round((hrtime(true)-$pageStart)/1000000,2);
            json_response(['ok'=>true,'storage'=>'sql-screen','version'=>$meta['version']]+$result);
        }
        if (($input['action'] ?? '')==='export') {
            $database->beginTransaction();
            $meta=contact_screen_state($database);
            [$file,$format,$count]=contact_screen_export($database,$input,$meta['state']);
            $database->commit();
            header('Content-Type: '.($format==='csv'?'text/csv':'application/json').'; charset=utf-8');
            header('Content-Disposition: attachment; filename="contacts-locaux.'.$format.'"');
            header('X-Content-Type-Options: nosniff');
            header('X-Contact-Count: '.$count);
            $stat=fstat($file);
            if ($stat) header('Content-Length: '.$stat['size']);
            fpassthru($file);
            fclose($file);
            exit;
        }
        if (preg_match('/^(?:bulk|repair)-[a-z]+$/D',(string)($input['action'] ?? ''))) {
            require_once __DIR__.'/contact_sql_bulk.php';
            json_response(['ok'=>true,'verified'=>true]+contact_bulk_dispatch($database,$input,$actor));
        }
        if (preg_match('/^terrain-[a-z]+$/D',(string)($input['action'] ?? ''))) {
            require_once __DIR__.'/contact_sql_terrain.php';
            json_response(['ok'=>true,'verified'=>true]+contact_terrain_dispatch($database,$input,$actor));
        }
        if (preg_match('/^letter-[a-z]+$/D',(string)($input['action'] ?? ''))) {
            require_once __DIR__.'/contact_sql_letters.php';
            json_response(['ok'=>true,'verified'=>true]+contact_letter_dispatch($database,$input,$actor));
        }
        if (preg_match('/^inst-[a-z]+$/D',(string)($input['action'] ?? ''))) {
            require_once __DIR__.'/contact_sql_institutions.php';
            json_response(['ok'=>true,'verified'=>true]+contact_inst_dispatch($database,$input,$actor));
        }
        if (($input['action'] ?? '')==='retire'&&!can_administer($actor)) json_response(['ok'=>false,'error'=>'Suppression réservée aux administrateurs.'],403);
        $result=contact_screen_mutate($database,$input,$actor);
        json_response(['ok'=>true,'verified'=>true]+$result);
    } catch (ContactSqlRevisionConflict | ContactSqlProtected | SqlAdminMetadataConflict $e) {
        if (isset($database)&&$database->inTransaction()) $database->rollBack();
        json_response(['ok'=>false,'error'=>$e->getMessage()],409);
    } catch (InvalidArgumentException | JsonException | TypeError $e) {
        if (isset($database)&&$database->inTransaction()) $database->rollBack();
        json_response(['ok'=>false,'error'=>'Critères ou champs SQL invalides.'],400);
    } catch (Throwable $e) {
        if (isset($database)&&$database->inTransaction()) $database->rollBack();
        json_response(['ok'=>false,'error'=>'Stockage SQL de recette indisponible.'],503);
    }
}

$user = require_moderator();
// Authentication and schema initialization are complete. Release the session lock
// so a large administrative response cannot block other requests from this user.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (($_GET['action'] ?? '') === 'version') {
        json_response(['ok' => true, 'version' => state_version('admin_state')], 200, ['Cache-Control' => 'no-store']);
    }
    $state = read_admin_state();
    json_response([
        'ok' => true,
        'state' => $state,
        'version' => state_version('admin_state'),
        'contactStorage' => contact_sql_production_phase(),
        'permissions' => [
            'moderate' => can_moderate($user),
            'publish' => can_collaborate($user),
            'admin' => can_administer($user),
        ],
    ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'error' => 'Methode non autorisee.'], 405);
}
admin_legacy_write_guard();

if (($_GET['action'] ?? '') === 'import-contacts') {
    if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
        json_response(['ok' => false, 'error' => 'Aucun fichier recu.'], 400);
    }
    $state = read_admin_state();
    $mapping = [];
    if (isset($_POST['mapping'])) {
        $decodedMapping = json_decode((string) $_POST['mapping'], true);
        if (is_array($decodedMapping)) {
            $mapping = $decodedMapping;
        }
    }
    $imported = import_contacts_from_csv($_FILES['file']['tmp_name'], $state, $mapping);
    append_activity($state, $user, 'import', 'contacts', $imported . ' contact(s) importe(s)');
    write_admin_state($state);
    json_response([
        'ok' => true,
        'imported' => $imported,
        'totalContacts' => count($state['localContacts'] ?? []),
    ]);
}

$data = request_json();
$operation = clean_string($data['operation'] ?? '', 80);
$target = clean_string($data['target'] ?? 'administration', 120);
$detail = clean_string($data['detail'] ?? '', 500);
$repairContactGroups = $data['repairContactGroups'] ?? null;
$repairContactFields = $data['repairContactFields'] ?? null;
$deleteContactIds = $data['deleteContactIds'] ?? null;
$entityUpdates = $data['entityUpdates'] ?? null;
$changes = $data['changes'] ?? null;
$state = $data['state'] ?? null;
unset($data);

if ($repairContactGroups !== null) {
    if (!is_array($repairContactGroups)) json_response(['ok'=>false,'error'=>'Groupes de réparation invalides.'],400);
    $result=repair_admin_contact_groups($repairContactGroups,$user);
    json_response(['ok'=>true,'verified'=>true,'repaired'=>$result['repaired'],'version'=>state_version('admin_state')]);
}

if ($repairContactFields !== null) {
    if (!is_array($repairContactFields)) json_response(['ok' => false, 'error' => 'Lot de corrections invalide.'], 400);
    $result = repair_admin_contact_fields($repairContactFields,$user);
    json_response(['ok' => true, 'verified' => true, 'repaired' => $result['repaired'], 'version' => state_version('admin_state')]);
}

if ($deleteContactIds !== null) {
    if (!is_array($deleteContactIds)) {
        json_response(['ok' => false, 'error' => 'La sélection doit être une liste.'], 400);
    }
    $result = delete_admin_contacts_by_ids($deleteContactIds, $user);
    json_response(['ok' => true, 'verified' => true, 'deleted' => $result['deleted'], 'remaining' => $result['remaining'], 'version' => state_version('admin_state')]);
}

if (is_array($entityUpdates)) {
    write_admin_entity_updates($entityUpdates, $user, $operation, $target, $detail);
    json_response(['ok' => true, 'verified' => true, 'partial' => true, 'version' => state_version('admin_state')]);
}

if (is_array($changes)) {
    write_admin_changes($changes, $user, $operation, $target, $detail);
    json_response(['ok' => true, 'partial' => true, 'version' => state_version('admin_state')]);
}

if (!is_array($state)) {
    json_response(['ok' => false, 'error' => 'Etat administration invalide.'], 400);
}

$adminOnly = ['delete', 'user-role', 'user-disable', 'user-reset-password'];
$publisherOnly = ['publish', 'unpublish', 'validate'];
if (in_array($operation, $adminOnly, true) && !can_administer($user)) {
    json_response(['ok' => false, 'error' => 'Action reservee aux administrateurs.'], 403);
}
if (in_array($operation, $publisherOnly, true) && !can_collaborate($user)) {
    json_response(['ok' => false, 'error' => 'Action reservee aux collaborateurs ou administrateurs.'], 403);
}

if (($state['localContacts'] ?? null) === '__KEEP_EXISTING_LOCAL_CONTACTS__') {
    unset($state['localContacts']);
    write_admin_state_partial($state, $user, $operation ?: 'mise a jour', $target, $detail);
    json_response(['ok' => true, 'partial' => true, 'version' => state_version('admin_state')]);
}

$previous = read_admin_state();
$state = merge_preserved_admin_files(array_merge(default_admin_state(), $state), $previous);
unset($previous);
append_activity($state, $user, $operation ?: 'mise a jour', $target, $detail);
write_admin_state($state);

json_response(['ok' => true, 'saved' => true, 'version' => state_version('admin_state')]);
