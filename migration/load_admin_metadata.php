<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../api/config.php';
require_once __DIR__ . '/../api/contact_sql_metadata.php';

try {
    $reconciled=count($argv)===2 && $argv[1]==='--reconciled';
    if (count($argv)!==1 && !$reconciled) throw new InvalidArgumentException('Usage: php load_admin_metadata.php [--reconciled]');
    echo json_encode(sql_admin_load_compact(db(),$reconciled),JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,"Initialisation non effectuée : vérifier la copie et ses permissions.\n");
    exit(1);
}
