<?php
declare(strict_types=1);

// An isolated, explicit, read-only rehearsal endpoint. It is not the active
// storage for the application; existing routes and client do not call it.
$privateConfig = __DIR__ . '/db.php';
if (is_file($privateConfig)) {
    require_once $privateConfig;
}
if (!defined('SITE_SQL_CONTACT_PREVIEW') || SITE_SQL_CONTACT_PREVIEW !== true
    || !defined('DB_NAME') || !preg_match('/^[a-zA-Z0-9_]+_migration$/D', DB_NAME)) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/contact_sql_read_model.php';

$ncache = ['Cache-Control' => 'private, no-store'];
try {
    if (empty($_SESSION['user_id'])) {
        json_response(['ok' => false, 'error' => 'Connexion requise.'], 401, $ncache);
    }
    $userId = $_SESSION['user_id'];
    session_write_close();
    // Do not call current_user(): it may initialize tables and seed data.
    $auth = db()->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
    $auth->execute([$userId]);
    $role = $auth->fetchColumn();
    if ($role === false) {
        json_response(['ok' => false, 'error' => 'Connexion requise.'], 401, $ncache);
    }
    if (!can_moderate(['role' => $role])) {
        json_response(['ok' => false, 'error' => 'Accès refusé.'], 403, $ncache);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        json_response(['ok' => false, 'error' => 'Méthode non autorisée.'], 405, $ncache);
    }
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if ($type !== 'application/json') {
        json_response(['ok' => false, 'error' => 'Type de contenu invalide.'], 415, $ncache);
    }
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    if ($raw === false || strlen($raw) > 8192) {
        json_response(['ok' => false, 'error' => 'Requête trop volumineuse.'], 413, $ncache);
    }
    $request = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($request) || substr(ltrim($raw), 0, 1) !== '{') {
        throw new InvalidArgumentException('Objet JSON requis.');
    }
    $plan = contact_sql_read_plan($request);
    [$status, $response] = contact_sql_read_result($plan, contact_sql_read(db(), $plan));
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo $response;
} catch (InvalidArgumentException | JsonException $error) {
    json_response(['ok' => false, 'error' => 'Paramètres de recherche invalides.'], 400, $ncache);
} catch (Throwable $error) {
    json_response(['ok' => false, 'error' => 'Aperçu SQL indisponible.'], 503, $ncache);
}
