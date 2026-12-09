<?php
declare(strict_types=1);

require_once __DIR__ . '/contact_sql_workbench_guard.php';
contact_workbench_boot();
contact_workbench_require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    json_response(['ok'=>false,'error'=>'Méthode non autorisée.'], 405);
}
if (!contact_workbench_token_matches($_SESSION['contact_workbench_csrf'] ?? null, $_SERVER['HTTP_X_CONTACT_WORKBENCH_TOKEN'] ?? null)) {
    json_response(['ok'=>false,'error'=>'Recharge l’atelier avant de réessayer.'], 403);
}
session_write_close();
require_once __DIR__ . '/contact_sql_write_model.php';
require_once __DIR__ . '/contact_sql_lifecycle.php';

try {
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if ($type !== 'application/json') {
        json_response(['ok'=>false,'error'=>'Type de requête invalide.'], 415);
    }
    $raw = file_get_contents('php://input', false, null, 0, 100001);
    if ($raw === false || strlen($raw) > 100000) {
        json_response(['ok'=>false,'error'=>'Requête trop volumineuse.'], 413);
    }
    $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($input) || substr(ltrim($raw), 0, 1) !== '{') {
        throw new InvalidArgumentException('Objet JSON requis.');
    }
    $action = $input['action'] ?? 'page';
    if (in_array($action, ['create','rename','retire'], true)) {
        if (!defined('SITE_SQL_CONTACT_LIFECYCLE') || SITE_SQL_CONTACT_LIFECYCLE !== true) {
            json_response(['ok'=>false,'error'=>'Mutations indisponibles sur cette copie.'], 404);
        }
        $receipt=contact_lifecycle_apply(db(),$input);
        json_response(['ok'=>true,'verified'=>true]+$receipt);
    }
    if ($action === 'save') {
        contact_sql_only_keys($input, ['action','ordinal','revision','patch']);
        $ordinal = contact_sql_pos($input['ordinal'] ?? null, 'ordinal', 1, PHP_INT_MAX);
        $revision = contact_sql_pos($input['revision'] ?? null, 'revision', 1, PHP_INT_MAX - 1);
        $patch = $input['patch'] ?? null;
        if (!is_array($patch)) {
            throw new InvalidArgumentException('Modification invalide.');
        }
        // Return only after the transaction and matching journal entry have committed.
        $savedRevision = contact_sql_stage_edit(db(), $patch, $ordinal, $revision);
        json_response(['ok'=>true,'verified'=>true,'revision'=>(string) $savedRevision]);
    }
    if (in_array($action, ['search-page','search-select','search-export','search-count'], true)) {
        if (!defined('SITE_SQL_CONTACT_FILTERS') || SITE_SQL_CONTACT_FILTERS !== true
            || !db()->query('SELECT id FROM migration_contact_index_ready_v1 WHERE id=1')->fetchColumn()) {
            json_response(['ok'=>false,'error'=>'Index de recherche non disponible sur cette copie.'], 503);
        }
        require_once __DIR__ . '/contact_sql_search.php';
        $plan = contact_sql_search_plan($input);
        [$status, $response] = contact_sql_search_reply($plan, contact_sql_read(db(), $plan));
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo $response;
        exit;
    }
    if (!in_array($action, ['page','by-ordinal'], true)) {
        throw new InvalidArgumentException('Action inconnue.');
    }
    $plan = contact_sql_read_plan($input, true);
    [$status, $response] = contact_sql_read_result($plan, contact_sql_read(db(), $plan));
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo $response;
} catch (ContactSqlProtected $error) {
    json_response(['ok'=>false,'error'=>$error->getMessage()], 409);
} catch (ContactSqlRevisionConflict $error) {
    json_response(['ok'=>false,'error'=>'La fiche a été modifiée. Copie tes changements avant de recharger.'], 409);
} catch (InvalidArgumentException | JsonException $error) {
    json_response(['ok'=>false,'error'=>'Paramètres invalides.'], 400);
} catch (Throwable $error) {
    json_response(['ok'=>false,'error'=>'Résultat non confirmé. Vérifie la fiche avant de réessayer.'], 503);
}
