<?php
declare(strict_types=1);
// Never expose migration via HTTP.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/shadow_storage.php';
if (count($argv)!==2 || !in_array($argv[1],['copy','verify'],true)) {
    fwrite(STDERR,"Usage: php migration/run.php copy|verify\n"); exit(2);
}
require_once __DIR__.'/../api/config.php';
try {
    $db=db();
    if ($argv[1]==='copy') {
        if (getenv('MIGRATION_MAINTENANCE_CONFIRMED')!=='yes') throw new RuntimeException('Stop all application writes and confirm maintenance first.');
        $report=shadow_copy($db);
    } else {
        $db->beginTransaction();
        if (!$db->query('SELECT id FROM admin_state WHERE id=1 FOR UPDATE')->fetchColumn()) throw new RuntimeException('Missing source');
        $report=shadow_verify_locked($db);
        $db->commit();
    }
    echo json_encode(['ok'=>true,'counts'=>$report,'peak_php_bytes'=>memory_get_peak_usage(true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
} catch(Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR,"Migration failed: ".$e->getMessage()."\n"); exit(1);
}
