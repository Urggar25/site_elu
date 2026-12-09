<?php
declare(strict_types=1);

require_once __DIR__ . '/contact_sql_read_model.php';

final class ContactSqlRevisionConflict extends RuntimeException {}

/** No public endpoint calls this rehearsal writer. Fields that affect IDs or references are intentionally forbidden. */
function contact_sql_patch_plan(array $patch, int $ordinal, int $expectedRevision): array
{
    contact_sql_pos($ordinal, 'ordinal', 1, PHP_INT_MAX);
    contact_sql_pos($expectedRevision, 'revision', 1, PHP_INT_MAX - 1);
    $limits = ['email' => 320, 'phone' => 80, 'mobile' => 80, 'notes' => 16000];
    if (!$patch) {
        throw new InvalidArgumentException('Aucune modification.');
    }
    contact_sql_only_keys($patch, array_keys($limits));
    $sets = [];
    $args = [];
    foreach ($patch as $field => $value) {
        if (!is_string($value) || strlen($value) > $limits[$field] || preg_match('//u', $value) !== 1
            || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)
            || ($field !== 'notes' && preg_match('/[\r\n\t]/', $value))) {
            throw new InvalidArgumentException('Valeur de champ invalide.');
        }
        // The field names come solely from the fixed allowlist above.
        $sets[] = "'$." . $field . "', JSON_EXTRACT(?, '$')";
        $args[] = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $args[] = $ordinal;
    $args[] = $expectedRevision;
    return [
        'sql' => 'UPDATE migration_contacts_work_v1 SET payload = JSON_SET(payload, '
            . implode(', ', $sets) . '), revision = revision + 1 WHERE ordinal = ? AND revision = ? AND retired = 0',
        'args' => $args,
    ];
}

function contact_sql_stage_edit(PDO $database, array $patch, int $ordinal, int $expectedRevision): int
{
    // Do not start a nested transaction or commit an upstream caller's work.
    if ($database->inTransaction()) {
        throw new LogicException('Transaction déjà active.');
    }
    $plan = contact_sql_patch_plan($patch, $ordinal, $expectedRevision);
    $name = $database->query('SELECT DATABASE()')->fetchColumn();
    if (!is_string($name) || !preg_match('/^[a-zA-Z0-9_]+_migration$/D', $name)) {
        throw new LogicException('Ecriture SQL réservée à une copie de répétition.');
    }
    $database->beginTransaction();
    try {
        $locked = $database->prepare('SELECT revision, payload FROM migration_contacts_work_v1 WHERE ordinal = ? AND retired = 0 FOR UPDATE');
        $locked->execute([$ordinal]);
        $before = $locked->fetch(PDO::FETCH_ASSOC);
        $locked->closeCursor();
        if (!$before || (int) $before['revision'] !== $expectedRevision) {
            throw new ContactSqlRevisionConflict('Fiche modifiée ou absente.');
        }

        $update = $database->prepare($plan['sql']);
        foreach ($plan['args'] as $i => $value) {
            $update->bindValue($i + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $update->execute();
        if ($update->rowCount() !== 1) {
            throw new ContactSqlRevisionConflict('La modification n’a pas été appliquée.');
        }

        $confirmed = $database->prepare('SELECT revision, payload FROM migration_contacts_work_v1 WHERE ordinal = ? AND retired = 0');
        $confirmed->execute([$ordinal]);
        $after = $confirmed->fetch(PDO::FETCH_ASSOC);
        $confirmed->closeCursor();
        $revision = $expectedRevision + 1;
        if (!$after || (int) $after['revision'] !== $revision) {
            throw new RuntimeException('La révision n’a pas été persistée.');
        }
        $values = json_decode($after['payload'], true, 512, JSON_THROW_ON_ERROR);
        foreach ($patch as $key => $value) {
            if (($values[$key] ?? null) !== $value) {
                throw new RuntimeException('La valeur n’a pas été persistée.');
            }
        }
        $journal = $database->prepare(
            'INSERT INTO migration_contacts_journal_v1 (ordinal, before_revision, before_payload, after_payload_sha256) VALUES (?, ?, ?, ?)'
        );
        $journal->execute([$ordinal, $expectedRevision, $before['payload'], hash('sha256', $after['payload'])]);
        $database->commit();
        return $revision;
    } catch (Throwable $error) {
        if ($database->inTransaction()) {
            $database->rollBack();
        }
        throw $error;
    }
}
