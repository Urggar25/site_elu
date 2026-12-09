<?php
declare(strict_types=1);

/*
 * Single switch for the contact storage.
 *
 * Isolated rehearsal databases (name ending with _migration) keep their private opt-in flags.
 * Any other database follows the phase recorded in migration_activation_v1, changed only by the
 * administrator procedure of contact_sql_migration.php:
 *   legacy    historical JSON is the authority, SQL tables are not used by the site;
 *   locked    historical writes refused while the SQL storage is prepared;
 *   verifying SQL is the authority, open to administrators only for functional checks;
 *   active    SQL is the authority for everyone. Historical JSON is kept, never written again.
 * Reading the phase fails closed: only a missing table means "legacy".
 */
const CONTACT_SQL_PHASES = ['legacy', 'locked', 'verifying', 'active'];

function contact_sql_isolated_name($name): bool
{
    return is_string($name) && preg_match('/^[a-zA-Z0-9_]+_migration$/D', $name) === 1;
}

function contact_sql_rehearsal(): bool
{
    return defined('DB_NAME') && contact_sql_isolated_name(DB_NAME);
}

function contact_sql_phase(PDO $db): string
{
    try {
        $phase = $db->query('SELECT phase FROM migration_activation_v1 WHERE id=1')->fetchColumn();
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) === 1146) return 'legacy';
        throw $e;
    }
    if ($phase === false) return 'legacy';
    if (!in_array($phase, CONTACT_SQL_PHASES, true)) throw new RuntimeException('Phase de migration inconnue.');
    return $phase;
}

/** Phase of the site database; rehearsal copies never use it. */
function contact_sql_production_phase(): string
{
    if (contact_sql_rehearsal() || !function_exists('db')) return 'legacy';
    return contact_sql_phase(db());
}

/** SQL is the storage authority of the production database. */
function contact_sql_production_serving(): bool
{
    return in_array(contact_sql_production_phase(), ['verifying', 'active'], true);
}

/** The target database may receive SQL contact writes. */
function contact_sql_storage_allowed(PDO $db): bool
{
    if (contact_sql_isolated_name($db->query('SELECT DATABASE()')->fetchColumn())) return true;
    return in_array(contact_sql_phase($db), ['verifying', 'active'], true);
}

/** The target database may be prepared (catch-up, index, metadata): rehearsal or locked production. */
function contact_sql_preparation_allowed(PDO $db): bool
{
    if (contact_sql_isolated_name($db->query('SELECT DATABASE()')->fetchColumn())) return true;
    return contact_sql_phase($db) === 'locked';
}

/** Historical JSON writes are accepted only before the write lock. */
function contact_sql_legacy_writes_open(): bool
{
    if (contact_sql_rehearsal()) return !(defined('SITE_SQL_CONTACT_SCREEN') && SITE_SQL_CONTACT_SCREEN === true);
    return contact_sql_production_phase() === 'legacy';
}
