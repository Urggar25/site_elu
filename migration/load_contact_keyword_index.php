<?php
declare(strict_types=1);

function contact_index_simple_batch(PDO $db, string $table, array $rows): void
{
    if (!$rows) return;
    if ($table === 'migration_contact_search_v1') {
        $columns = '(ordinal,institution,deceased)';
        $placeholders = '(?,?,?)';
    } elseif ($table === 'migration_contact_keyword_v1') {
        $columns = '(ordinal,keyword_id)';
        $placeholders = '(?,?)';
    } elseif ($table === 'migration_contact_alias_v1') {
        $columns = '(ordinal,alias_id)';
        $placeholders = '(?,?)';
    } else {
        throw new LogicException('Table inattendue.');
    }
    $stmt = $db->prepare("INSERT INTO $table $columns VALUES " . implode(',',array_fill(0,count($rows),$placeholders)));
    $index = 1;
    foreach ($rows as $row) {
        foreach ($row as $value) $stmt->bindValue($index++, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();
}

function contact_index_load(PDO $db, $input, bool $reconciled = false): array
{
    $database = $db->query('SELECT DATABASE()')->fetchColumn();
    if (!is_string($database) || !preg_match('/^[a-zA-Z0-9_]+_migration$/D', $database)) {
        throw new LogicException('Opération réservée à une copie isolée.');
    }
    $db->beginTransaction();
    try {
        $lock = $db->query('SELECT id FROM migration_contact_index_lock_v1 WHERE id=1 FOR UPDATE');
        if (!$lock->fetchColumn()) throw new RuntimeException('Verrou absent.');
        $lock->closeCursor();
        if ($db->query('SELECT id FROM migration_contact_index_ready_v1 WHERE id=1')->fetchColumn()
            || $db->query('SELECT 1 FROM migration_contact_search_v1 LIMIT 1')->fetchColumn()) {
            throw new RuntimeException('Index non vide ; aucune écriture.');
        }
        $sourceTable='migration_contacts_v1';
        if ($reconciled) {
            require_once __DIR__.'/../api/contact_sql_snapshot.php';
            contact_snapshot_require_reconciled($db);
            $sourceTable='migration_contacts_work_v1';
        }
        $count = $terms = 0;
        $block = [];
        $commitBlock = static function(array $batch) use ($db, &$terms, $sourceTable): void {
            if (!$batch) return;
            [$first, $last] = [(int) $batch[0]['ordinal'], (int) $batch[count($batch)-1]['ordinal']];
            // Verify frozen source bytes by bounded ranges, not by comparing IDs.
            $s = $db->prepare("SELECT ordinal,SHA2(payload,256) FROM $sourceTable WHERE ordinal BETWEEN ? AND ? ORDER BY ordinal");
            $s->execute([$first,$last]);
            $hashes=$s->fetchAll(PDO::FETCH_KEY_PAIR);
            $flags = $index = $aliases = [];
            foreach ($batch as $row) {
                $id = (int) $row['ordinal'];
                if (!isset($hashes[$id]) || !hash_equals($hashes[$id], $row['sha256'])) throw new RuntimeException('Photographie différente.');
                $flags[] = [$id,(int) $row['institution'],(int) $row['deceased']];
                foreach ($row['aliases'] as $alias) $aliases[] = [$id,$alias];
                foreach ($row['keywords'] as $keyword) {
                    $index[] = [$id,$keyword];
                    ++$terms;
                }
            }
            contact_index_simple_batch($db,'migration_contact_search_v1',$flags);
            contact_index_simple_batch($db,'migration_contact_alias_v1',$aliases);
            foreach (array_chunk($index,400) as $termsBatch) contact_index_simple_batch($db,'migration_contact_keyword_v1',$termsBatch);
        };
        while (($line=fgets($input,131074))!==false) {
            if (!str_ends_with($line,"\n")) throw new RuntimeException('Projection tronquée.');
            $row=json_decode($line,true,8,JSON_THROW_ON_ERROR);
            ++$count;
            if (($row['ordinal'] ?? null)!==(string) $count || !is_bool($row['institution'] ?? null)
                || !is_bool($row['deceased'] ?? null) || !is_string($row['sha256'] ?? null)
                || !preg_match('/^[0-9a-f]{64}$/D',$row['sha256'])
                || !is_array($row['keywords'] ?? null) || count($row['keywords'])>500
                || !is_array($row['aliases'] ?? null) || !count($row['aliases']) || count($row['aliases'])>2) {
                throw new RuntimeException('Projection incompatible.');
            }
            foreach ($row['aliases'] as $alias) {
                if (!is_string($alias) || $alias==='' || strlen($alias)>768) throw new RuntimeException('Alias invalide.');
            }
            foreach ($row['keywords'] as $keyword) {
                if (!is_string($keyword) || strlen($keyword)>768 || $keyword==='item'
                    || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D',$keyword)) {
                    throw new RuntimeException('Identifiant de mot-clé invalide.');
                }
            }
            $block[]=$row;
            if (count($block)>=200) { $commitBlock($block); $block=[]; }
        }
        $commitBlock($block);
        $source=(int) $db->query("SELECT COUNT(*) FROM $sourceTable")->fetchColumn();
        $working=(int) $db->query('SELECT COUNT(*) FROM migration_contacts_work_v1')->fetchColumn();
        if (($count===0 && !$reconciled) || $count!==$source || $count!==$working) throw new RuntimeException('Projection incomplète.');
        $marker=$db->prepare('INSERT INTO migration_contact_index_ready_v1 (id,indexed_rows) VALUES (1,?)');
        $marker->execute([$count]);
        $db->commit();
        return ['indexedContacts'=>$count,'indexedTerms'=>$terms];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (realpath($argv[0] ?? '') === __FILE__) {
    try {
        $reconciled=count($argv)===3 && $argv[2]==='--reconciled';
        if ((count($argv)!==2 && !$reconciled) || !is_file($argv[1])) throw new InvalidArgumentException('Usage: php load_contact_keyword_index.php projection.jsonl [--reconciled]');
        require __DIR__ . '/../api/config.php';
        $input=fopen($argv[1],'rb');
        if (!$input) throw new RuntimeException('Projection illisible.');
        try { echo json_encode(contact_index_load(db(),$input,$reconciled),JSON_THROW_ON_ERROR) . "\n"; }
        finally { fclose($input); }
    } catch (Throwable $e) {
        fwrite(STDERR,"Chargement de l’index annulé. Source et index non modifiés.\n");
        exit(1);
    }
}
