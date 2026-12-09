<?php
declare(strict_types=1);
require __DIR__ . '/../api/contact_sql_write_model.php';

function eq($actual, $expected, string $test): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($test . ' failed: ' . json_encode($actual));
    }
}

final class FixtureStatement extends PDOStatement
{
    private array $bound = [];
    private array $data = [];
    private int $affected = 0;
    public function __construct(private FixtureDb $db, private string $q) {}
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->bound[$param] = $value;
        return true;
    }
    public function execute(?array $params = null): bool
    {
        $p = $params ?? array_values($this->bound);
        if (str_starts_with($this->q, 'SELECT revision, payload FROM migration_contacts_work_v1')) {
            if (!$this->db->inTransaction()) {
                throw new LogicException('not in transaction');
            }
            $this->data = $this->db->work[$p[0]] ?? [];
        } elseif (str_starts_with($this->q, 'UPDATE migration_contacts_work_v1 SET payload')) {
            [$v,$id,$rev] = $p;
            if ($this->db->work[$id]['revision'] === $rev) {
                $obj = json_decode($this->db->work[$id]['payload'], false, 32, JSON_THROW_ON_ERROR);
                $obj->notes = json_decode($v, false, 32, JSON_THROW_ON_ERROR);
                $this->db->work[$id] = ['revision'=>$rev+1,'payload'=>json_encode($obj, JSON_THROW_ON_ERROR)];
                $this->affected = 1;
            }
        } elseif (str_starts_with($this->q, 'INSERT INTO migration_contacts_journal_v1')) {
            if ($this->db->rejectJournal) throw new RuntimeException('fixture journal error');
            $this->db->journal[] = $p;
        } else {
            throw new LogicException('unexpected query');
        }
        return true;
    }
    public function fetch(int $mode=PDO::FETCH_DEFAULT, int $cursorOrientation=PDO::FETCH_ORI_NEXT, int $cursorOffset=0): mixed
    { return $this->data ?: false; }
    public function fetchColumn(int $column=0): mixed { return $this->db->name; }
    public function rowCount(): int { return $this->affected; }
    public function closeCursor(): bool { $this->data = []; return true; }
}
final class FixtureDb extends PDO
{
    public array $work = [1=>['revision'=>1,'payload'=>'{"id":"DUP","notes":"avant","custom":{}}']];
    public array $journal = [];
    public string $name = 'fixture_migration';
    public bool $rejectJournal = false;
    private ?array $before = null;
    public function __construct() {}
    public function inTransaction(): bool { return $this->before !== null; }
    public function beginTransaction(): bool { $this->before = [$this->work, $this->journal]; return true; }
    public function commit(): bool { $this->before = null; return true; }
    public function rollBack(): bool { [$this->work,$this->journal] = $this->before; $this->before = null; return true; }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($query !== 'SELECT DATABASE()') throw new LogicException('unexpected direct query');
        return new FixtureStatement($this,$query);
    }
    public function prepare(string $query,array $options=[]): PDOStatement|false { return new FixtureStatement($this,$query); }
}
$plan = contact_sql_patch_plan(['notes'=>"Écrit\nen deux lignes"], 1, 1);
eq($plan['args'], ['"Écrit\nen deux lignes"', 1, 1], 'Bind exact JSON argument');
try {
    contact_sql_patch_plan(['id'=>'other'],1,1);
    throw new LogicException('ID edits must fail');
} catch (InvalidArgumentException $expected) {}
$d = new FixtureDb();
eq(contact_sql_stage_edit($d, ['notes'=>"Écrit\nen deux lignes"],1,1),2,'Revision persists');
eq(count($d->journal),1,'New journal entry');
eq($d->journal[0][2], '{"id":"DUP","notes":"avant","custom":{}}','Original private payload journal');
eq($d->journal[0][3],hash('sha256',$d->work[1]['payload']),'Expected result fingerprint');
try {
    contact_sql_stage_edit($d,['notes'=>'stale'],1,1);
    throw new LogicException('Stale edit incorrectly accepted');
} catch (ContactSqlRevisionConflict $expected) {}
$d->rejectJournal = true;
$before = $d->work;
try {
    contact_sql_stage_edit($d,['notes'=>'do not persist'],1,2);
    throw new LogicException('Failed journal incorrectly accepted');
} catch (RuntimeException $error) {
    eq($error->getMessage(),'fixture journal error','Expected failure');
}
eq($d->work,$before,'Rollback restores prior row');
eq(count($d->journal),1,'No partial history');
$d->name = 'production';
try {
    contact_sql_stage_edit($d,['notes'=>'no'],1,2);
    throw new RuntimeException('Production write incorrectly accepted');
} catch (LogicException $expected) {}
if (in_array('--plan', $argv, true)) {
    echo json_encode($plan, JSON_THROW_ON_ERROR);
    exit;
}
echo "SQL write contract: revision checks, rollback on journal failure and isolated database guard OK\n";
