<?php
declare(strict_types=1);

/**
 * Restartable preparation of the working tables from the existing mirror.
 * No JSON extraction, no activation, no deletion of the historical mirror.
 * This command deliberately remains separate from the production cutover.
 */
function contact_install_tables(PDO $db, string $directory, int $batch = 2000): array
{
    if ($db->inTransaction() || $batch < 1 || $batch > 10000) {
        throw new InvalidArgumentException('Paramètres de préparation invalides.');
    }
    $name = $db->query('SELECT DATABASE()')->fetchColumn();
    if (!is_string($name) || !preg_match('/^[a-zA-Z0-9_]+_migration$/D', $name)) {
        throw new LogicException('Préparation réservée à une base isolée.');
    }
    $lockName = 'contact-install-' . substr(hash('sha256', $name), 0, 40);
    $lock = $db->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$lockName]);
    if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Préparation déjà en cours.');
    $lock->closeCursor();
    try {
        $exists = static function(string $table) use ($db): bool {
            $s = $db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $s->execute([$table]);
            return (int)$s->fetchColumn() === 1;
        };
        if (!$exists('migration_contacts_v1')) throw new RuntimeException('Miroir initial absent.');
        // Refuse to resume over an already used or reconciled working copy.
        foreach (['migration_contacts_journal_v1','migration_contact_search_v1',
            'migration_contact_keyword_v1','migration_contact_alias_v1','migration_contact_lifecycle_v1',
            'migration_contact_index_ready_v1','migration_admin_metadata_v1','migration_contact_catchup_v1'] as $table) {
            if ($exists($table) && $db->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn()) {
                throw new RuntimeException('Copie déjà utilisée ou réconciliée.');
            }
        }
        // The only SQL loaded here is the fixed schema shipped in this repository.
        foreach (['contacts_write_rehearsal.sql','contact_keyword_index.sql',
            'admin_metadata_rehearsal.sql','contact_snapshot_catchup.sql'] as $file) {
            $sql = file_get_contents($directory . '/' . $file);
            if ($sql === false) throw new RuntimeException('Schéma indisponible.');
            $sql = preg_replace('/^--[^\\r\\n]*$/m', '', $sql);
            foreach (explode(';', $sql) as $statement) {
                $statement = trim($statement);
                if ($statement === '') continue;
                if (preg_match('/^INSERT INTO migration_contacts_work_v1\\b/i', $statement)) continue;
                if (preg_match('/^CREATE TABLE\\s+(migration_[a-z0-9_]+)\\b/i', $statement, $match)) {
                    if (!$exists($match[1])) $db->exec($statement);
                    continue;
                }
                if (preg_match('/^ALTER TABLE migration_contacts_work_v1\\b/i', $statement)) {
                    $columns = $db->query('SHOW COLUMNS FROM migration_contacts_work_v1')->fetchAll(PDO::FETCH_ASSOC);
                    $byName = array_column($columns, null, 'Field');
                    if (!isset($byName['revision'], $byName['retired'])) {
                        if (isset($byName['revision']) || isset($byName['retired'])) throw new RuntimeException('Schéma de travail incomplet.');
                        $db->exec($statement);
                    }
                    continue;
                }
                if (preg_match('/^INSERT INTO migration_contact_index_lock_v1\\b/i', $statement)) {
                    $db->exec('INSERT INTO migration_contact_index_lock_v1 (id) VALUES (1) ON DUPLICATE KEY UPDATE id=id');
                    continue;
                }
                throw new RuntimeException('Instruction de schéma inattendue.');
            }
        }
        $count = (int)$db->query('SELECT COUNT(*) FROM migration_contacts_v1')->fetchColumn();
        if ($count === 0) throw new RuntimeException('Miroir vide.');
        $cursor = 0;
        $copied = 0;
        $next = $db->prepare("SELECT ordinal FROM migration_contacts_v1 WHERE ordinal>? ORDER BY ordinal LIMIT $batch");
        $insert = $db->prepare('INSERT INTO migration_contacts_work_v1 (ordinal,contact_id,first_name,last_name,city,payload)
            SELECT m.ordinal,m.contact_id,m.first_name,m.last_name,m.city,m.payload
            FROM migration_contacts_v1 m LEFT JOIN migration_contacts_work_v1 w ON w.ordinal=m.ordinal
            WHERE m.ordinal>? AND m.ordinal<=? AND w.ordinal IS NULL ORDER BY m.ordinal');
        while (true) {
            $next->execute([$cursor]);
            $ids = $next->fetchAll(PDO::FETCH_COLUMN);
            $next->closeCursor();
            if (!$ids) break;
            $end = (int)end($ids);
            $insert->execute([$cursor,$end]);
            $copied += $insert->rowCount();
            $cursor = $end;
        }
        $work = (int)$db->query('SELECT COUNT(*) FROM migration_contacts_work_v1')->fetchColumn();
        $differences = (int)$db->query('SELECT COUNT(*) FROM migration_contacts_v1 m
            LEFT JOIN migration_contacts_work_v1 w ON w.ordinal=m.ordinal
            WHERE w.ordinal IS NULL OR w.revision<>1 OR w.retired<>0
            OR BINARY w.payload<>BINARY m.payload
            OR NOT (BINARY w.contact_id <=> BINARY m.contact_id)
            OR NOT (BINARY w.first_name <=> BINARY m.first_name)
            OR NOT (BINARY w.last_name <=> BINARY m.last_name)
            OR NOT (BINARY w.city <=> BINARY m.city)')->fetchColumn();
        if ($count !== $work || $differences !== 0) throw new RuntimeException('Copie de travail non conforme au miroir.');
        return ['verified'=>true,'mirrorContacts'=>$count,'workingContacts'=>$work,'insertedThisRun'=>$copied,'differences'=>$differences];
    } finally {
        $release = $db->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
        $release->closeCursor();
    }
}

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (realpath($argv[0] ?? '') === __FILE__) {
    try {
        if (count($argv) !== 2 || $argv[1] !== '--isolated') throw new InvalidArgumentException('Confirmation requise.');
        require_once __DIR__.'/../api/config.php';
        echo json_encode(contact_install_tables(db(), __DIR__), JSON_THROW_ON_ERROR), PHP_EOL;
    } catch (Throwable $e) {
        fwrite(STDERR, "Préparation interrompue. Vérifier les préconditions avant reprise.\n");
        exit(1);
    }
}
