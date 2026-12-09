<?php
declare(strict_types=1);

require_once __DIR__.'/contact_sql_screen.php';

/*
 * Mail campaign recipients from SQL contacts.
 * The saved list is compiled by contact_screen_plan, the very predicate of the contact screen,
 * so dynamic, manual, hybrid, merged and frozen lists keep their exact criteria: nothing is
 * approximated or widened. Deceased persons, invalid or unsubscribed addresses, missing explicit
 * consent and repeated addresses are removed, in this order of ordinal (the historical order).
 */
function contact_mail_recipients(PDO $db, array $state, string $searchId, array $blocked, callable $optedIn): array
{
    if ($searchId === '') throw new InvalidArgumentException('Liste invalide.');
    $plan = contact_screen_plan(['savedListId' => $searchId, 'includeDeceased' => false], $state);
    $fields = ['email', 'emailCampaignStatus', 'firstName', 'lastName', 'city'];
    $select = 'SELECT c.ordinal';
    foreach ($fields as $field) $select .= ",JSON_EXTRACT(c.payload,'$.".$field."') AS `$field`";
    $seen = [];
    $out = [];
    $after = 0;
    $members = 0;
    while (true) {
        $rows = contact_lifecycle_statement($db, $select.$plan['from'].' AND c.ordinal>? ORDER BY c.ordinal LIMIT 5000', array_merge($plan['args'], [$after]))->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) break;
        foreach ($rows as $row) {
            $after = (int)$row['ordinal'];
            $members++;
            $contact = [];
            foreach ($fields as $field) {
                $value = $row[$field] === null ? null : json_decode((string)$row[$field], true, 512, JSON_THROW_ON_ERROR);
                if ($value !== null) $contact[$field] = $value;
            }
            $email = strtolower(trim(is_scalar($contact['email'] ?? null) ? (string)$contact['email'] : ''));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || isset($seen[$email]) || isset($blocked[$email])) continue;
            if (!$optedIn($contact)) continue;
            $seen[$email] = true;
            $text = static fn($v): string => is_scalar($v) ? (string)$v : '';
            $out[] = ['email' => $email, 'firstName' => $text($contact['firstName'] ?? ''), 'lastName' => $text($contact['lastName'] ?? ''), 'city' => $text($contact['city'] ?? '')];
        }
    }
    return ['recipients' => $out, 'members' => $members];
}
