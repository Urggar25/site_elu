<?php
declare(strict_types=1);

require_once __DIR__.'/contact_sql_excel.php';

/*
 * Condolence and special letters on SQL contacts: "letter generated" and "response received"
 * update the letter (death case relative or special letter) and append the note to the
 * recipient's record in one transaction. The new state is computed here from the stored one;
 * the browser only names the letter, the version it displayed and the note text.
 */

const CONTACT_LETTER_NOTE_MAX = 1000;

/** Unique holder of an alias: ordinal, null if absent or retired; ambiguous is refused. */
function contact_letter_recipient(PDO $db, string $alias): ?int
{
    if ($alias === '' || strlen($alias) > 768) return null;
    $rows = contact_lifecycle_statement($db, 'SELECT a.ordinal,c.retired FROM migration_contact_alias_v1 a JOIN migration_contacts_work_v1 c ON c.ordinal=a.ordinal WHERE a.alias_id=? LIMIT 2', [$alias])->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) > 1) throw new ContactSqlProtected('Destinataire ambigu (identifiant historique en double) : le courrier n’est pas enregistré.');
    if (!$rows || (int)$rows[0]['retired'] !== 0) return null;
    return (int)$rows[0]['ordinal'];
}

/** addContactNote of app.js: notes line, optional comment, updatedAt. */
function contact_letter_note(array $contact, string $body, bool $comment, array $actor, string $now): array
{
    $notes = trim(is_string($contact['notes'] ?? null) ? $contact['notes'] : (is_scalar($contact['notes'] ?? null) ? (string)$contact['notes'] : ''));
    $patch = ['notes' => implode("\n", array_filter([$notes, $body], static fn($v) => $v !== '')), 'updatedAt' => $now];
    $comments = is_array($contact['comments'] ?? null) && array_is_list($contact['comments']) ? $contact['comments'] : [];
    if ($comment) {
        $hex = bin2hex(random_bytes(16));
        $comments[] = ['id' => substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-4'.substr($hex, 13, 3).'-'.dechex(8 | (hexdec($hex[16]) & 3)).substr($hex, 17, 3).'-'.substr($hex, 20),
            'authorId' => $actor['id'], 'authorName' => trim(($actor['first_name'] ?? '').' '.($actor['last_name'] ?? '')) ?: ($actor['login'] ?? 'Equipe'),
            'body' => $body, 'createdAt' => $now];
        $patch['comments'] = $comments;
    } elseif (!is_array($contact['comments'] ?? null)) {
        $patch['comments'] = [];
    }
    return $patch;
}

function contact_letter_mark(PDO $db, array $input, array $actor): array
{
    $collection = $input['collection'] ?? null;
    $event = $input['event'] ?? null;
    $id = $input['id'] ?? null;
    $base = $input['base'] ?? null;
    $note = $input['note'] ?? '';
    if (!in_array($collection, ['deathCases', 'specialLetters'], true) || !in_array($event, ['sent', 'response'], true)) throw new InvalidArgumentException('Courrier invalide.');
    if (!is_string($id) || $id === '' || strlen($id) > 300 || !is_string($base) || strlen($base) > 60) throw new InvalidArgumentException('Courrier invalide.');
    if (!is_string($note) || mb_strlen($note) > CONTACT_LETTER_NOTE_MAX) throw new InvalidArgumentException('Note invalide.');
    $note = trim(preg_replace('/[\x00-\x09\x0b-\x1f\x7f]+/u', ' ', $note) ?? '');
    $relativeId = $input['relativeId'] ?? null;
    if ($collection === 'deathCases' && (!is_string($relativeId) || $relativeId === '' || strlen($relativeId) > 300)) throw new InvalidArgumentException('Proche invalide.');
    $receipt = contact_bulk_receipt($input);
    $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    contact_excel_require_intl();
    contact_screen_ready($db);
    contact_excel_schema($db);
    $db->beginTransaction();
    try {
        $meta = contact_bulk_lock($db);
        if (contact_bulk_replayed($db, $receipt, 'letter-mark', $hash)) {$db->commit(); return ['replayed' => true];}
        $before = $meta['object'];
        $after = json_decode(json_encode($before, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $list = isset($after->$collection) && is_array($after->$collection) ? $after->$collection : [];
        $item = null;
        foreach ($list as $candidate) if ($candidate instanceof stdClass && ($candidate->id ?? null) === $id) {$item = $candidate; break;}
        if (!$item) throw new ContactSqlRevisionConflict('Courrier supprimé entre-temps : rechargez la page.');
        if ((string)($item->updatedAt ?? '') !== $base) throw new ContactSqlRevisionConflict('Courrier modifié par une autre session : rechargez puis recommencez.');
        $target = $item;
        if ($collection === 'deathCases') {
            $target = null;
            foreach (is_array($item->relatives ?? null) ? $item->relatives : [] as $relative) if ($relative instanceof stdClass && ($relative->id ?? null) === $relativeId) {$target = $relative; break;}
            if (!$target) throw new ContactSqlRevisionConflict('Destinataire retiré du dossier : rechargez la page.');
        }
        $clock = microtime(true);
        $now = gmdate('Y-m-d\TH:i:s', (int)$clock).sprintf('.%03dZ', (int)(($clock - floor($clock)) * 1000));
        $answered = false;
        if ($event === 'sent') {
            $target->sentAt = is_string($target->sentAt ?? null) && $target->sentAt !== '' ? $target->sentAt : $now;
            $target->responseStatus = is_string($target->responseStatus ?? null) && $target->responseStatus !== '' ? $target->responseStatus : 'pending';
        } else {
            $answered = ($target->responseStatus ?? null) !== 'answered';
            $target->responseStatus = $answered ? 'answered' : 'none';
            $target->respondedAt = $answered ? $now : '';
        }
        $item->updatedAt = $now;
        $after->$collection = $list;
        $alias = $target->contactId ?? '';
        $ordinal = is_string($alias) ? contact_letter_recipient($db, $alias) : null;
        $label = '';
        if ($ordinal !== null && ($event === 'sent' || $answered) && $note !== '') {
            $record = contact_lifecycle_record($db, $ordinal);
            $contact = $record ? json_decode($record['payload'], true, 512, JSON_THROW_ON_ERROR) : null;
            if (!is_array($contact)) throw new ContactSqlProtected('Fiche du destinataire illisible.');
            $label = contact_excel_label($contact);
            contact_lifecycle_statement($db, "INSERT INTO migration_contacts_journal_v1 (ordinal,before_revision,before_payload,after_payload_sha256) VALUES (?,?,?,REPEAT('0',64))", [$ordinal, (int)$record['revision'], $record['payload']]);
            contact_excel_write($db, $ordinal, (int)$record['revision'], contact_letter_note($contact, $note, $event === 'response' && $answered, $actor, $now));
            contact_bulk_journal_after($db, [$ordinal]);
            contact_excel_refresh($db, 2, [$ordinal]);
        }
        $version = contact_bulk_save_metadata($db, $before, $after, $actor, $event === 'sent' ? 'envoi courrier' : 'reponse courrier',
            $collection === 'deathCases' ? 'dossier deces' : 'courrier special', $label);
        if ($ordinal !== null) contact_bulk_record_receipt($db, $receipt, 'letter-mark', $hash, $ordinal);
        $db->commit();
        return ['version' => $version, 'noted' => $label !== '', 'replayed' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function contact_letter_dispatch(PDO $db, array $input, array $actor): array
{
    if (($input['action'] ?? '') === 'letter-mark') return contact_letter_mark($db, $input, $actor);
    throw new InvalidArgumentException('Opération courrier inconnue.');
}
