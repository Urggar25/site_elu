<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/../api/config.php';
require_once __DIR__.'/../api/contact_sql_snapshot.php';
try {
    if (count($argv)!==2 || $argv[1]!=='--frozen-rehearsal') throw new InvalidArgumentException('Confirmation requise.');
    echo json_encode(contact_snapshot_catchup(db()),JSON_THROW_ON_ERROR),PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,"Rattrapage refusé ou annulé. Vérifier la copie isolée, le gel des écritures et les préconditions.\n");
    exit(1);
}
