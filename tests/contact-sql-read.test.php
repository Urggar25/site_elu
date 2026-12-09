<?php
declare(strict_types=1);
require __DIR__ . '/../api/contact_sql_read_model.php';

function eq($actual, $expected, string $test): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($test . ' failed: ' . json_encode($actual));
    }
}

$p = contact_sql_read_plan(['limit' => '2', 'after' => '4', 'city' => ' Lure ', 'lastNamePrefix' => 'A_!%']);
eq($p['args'], [4, 'Lure', 'A!_!!!%%', 3], 'Bound and escaped prefix');
eq(substr_count($p['sql'], '?'), count($p['args']), 'Placeholder arity');
eq(contact_sql_read_plan(['action' => 'by-id', 'id' => 'ID_A'])['args'], ['ID_A'], 'Exact ID');
foreach ([
    ['limit' => 201], ['limit' => []], ['after' => '-1'], ['after' => str_repeat('9', 25)],
    ['action' => 'by-id', 'id' => "ID\0A"], ['action' => 'by-ordinal', 'ordinal' => 0],
    ['action' => 'metadata', 'unknown' => 'x'], ['action' => 'update'],
] as $request) {
    try {
        contact_sql_read_plan($request);
        throw new RuntimeException('Request incorrectly accepted');
    } catch (InvalidArgumentException $expected) {
    }
}
$s = '{"id":"ID_A","custom":{},"large":12345678901234567890123,"zip":"07000"}';
$rows = [['ordinal'=>1,'payload'=>$s], ['ordinal'=>3,'payload'=>'{"id":"ID_A"}']];
[$status, $response] = contact_sql_read_result(['kind'=>'page','limit'=>1], $rows);
eq($status, 200, 'Page status');
eq($response, '{"ok":true,"records":[{"ordinal":"1","contact":' . $s . '}],"nextCursor":"1"}', 'Raw first page plus sentinel');
eq(contact_sql_read_result(['kind'=>'one'], $rows)[0], 409, 'Ambiguous legacy ID');
eq(contact_sql_read_result(['kind'=>'one'], [])[0], 404, 'Missing legacy ID');
eq(contact_sql_read_result(['kind'=>'metadata'], [['payload'=>'{"deathCases":[]}']]), [200, '{"ok":true,"state":{"deathCases":[]}}'], 'Metadata payload');
eq(contact_sql_read_result(['kind'=>'page','limit'=>10], [])[1], '{"ok":true,"records":[],"nextCursor":null}', 'Empty page');

if (in_array('--plans', $argv, true)) {
    $cases = [
        'page1' => ['limit'=>2],
        'page2' => ['limit'=>2, 'after'=>'2'],
        'prefix' => ['city'=>'Luré', 'lastNamePrefix'=>'A_!%'],
        'id' => ['action'=>'by-id', 'id'=>'ID_A'],
        'id_missing' => ['action'=>'by-id', 'id'=>'ID'],
        'ordinal' => ['action'=>'by-ordinal', 'ordinal'=>'3'],
        'metadata' => ['action'=>'metadata'],
    ];
    $result = array_map('contact_sql_read_plan', $cases);
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit;
}
echo "Contact SQL read contract: OK\n";
