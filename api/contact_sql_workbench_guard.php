<?php
declare(strict_types=1);

function contact_workbench_enabled($flag, $dbName): bool
{
    return $flag === true && is_string($dbName)
        && preg_match('/^[a-zA-Z0-9_]+_migration$/D', $dbName) === 1;
}

function contact_workbench_boot(): void
{
    $private = __DIR__ . '/db.php';
    if (is_file($private)) {
        require_once $private;
    }
    if (defined('SITE_SQL_CONTACT_SCREEN') && SITE_SQL_CONTACT_SCREEN === true) { http_response_code(404); exit; }
    if (!contact_workbench_enabled(
        defined('SITE_SQL_CONTACT_WORKBENCH') ? SITE_SQL_CONTACT_WORKBENCH : false,
        defined('DB_NAME') ? DB_NAME : null
    )) {
        http_response_code(404);
        exit;
    }
    require_once __DIR__ . '/config.php';
}

/** Reuse the logged-in user, never helpers that can initialize the database. */
function contact_workbench_require_admin(): void
{
    header('Cache-Control: private, no-store');
    if (empty($_SESSION['user_id'])) {
        json_response(['ok'=>false,'error'=>'Connecte-toi au site de test.'], 401);
    }
    try {
        $select = db()->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
        $select->execute([$_SESSION['user_id']]);
        $role = $select->fetchColumn();
    } catch (Throwable $e) {
        json_response(['ok'=>false,'error'=>'Connexion à la copie de test indisponible.'], 503);
    }
    if ($role === false) {
        json_response(['ok'=>false,'error'=>'Session de test expirée.'], 401);
    }
    if (!can_administer(['role'=>$role])) {
        json_response(['ok'=>false,'error'=>'Cette copie est réservée aux administrateurs.'], 403);
    }
}

function contact_workbench_token_matches($sessionToken, $received): bool
{
    return is_string($sessionToken) && is_string($received) && strlen($sessionToken) === 64
        && strlen($received) === 64 && hash_equals($sessionToken, $received);
}
