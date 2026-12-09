#!/usr/bin/env bash
# Synthetic fixture only; no network, no site configuration, no production data.
set -euo pipefail
umask 077
here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
base=${1:?Usage: rehearse_contact_catchup.sh /absolute/path/to/MariaDB}
php=${PHP_BIN:-php}
"$php" -r 'if (!in_array("mysql",PDO::getAvailableDrivers(),true)) exit(2);'
[[ "$base" = /* && -x "$base/bin/mariadbd" && -x "$base/scripts/mariadb-install-db" ]]
work=$(mktemp -d /tmp/site-elu-catchup.XXXXXXXX)
pid=''
cleanup() {
    if [[ -n "$pid" ]]; then kill "$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true; fi
    rm -rf -- "$work"
}
trap cleanup EXIT
mkdir "$work/data"
"$base/scripts/mariadb-install-db" --no-defaults --basedir="$base" --datadir="$work/data" --auth-root-authentication-method=normal --skip-test-db >"$work/init.log" 2>&1
cat >"$work/fixture.sql" <<'SQL'
CREATE DATABASE synthetic_catchup_migration;
USE synthetic_catchup_migration;
CREATE TABLE admin_state (id INT PRIMARY KEY,state_json LONGTEXT NOT NULL,updated_at DATETIME(6) NOT NULL) ENGINE=InnoDB;
INSERT INTO admin_state VALUES (1,'{"localContacts":[{"id":"A","firstName":"Alpha","lastName":"FICTIF","city":"Lure"},{"id":"B","firstName":"Beta","lastName":"FICTIF","city":"Vesoul","keywords":["Éducation"]},{"id":"B","firstName":"Beta","lastName":"FICTIF","city":"Vesoul","keywords":["Éducation"]},{"id":null,"firstName":"Sans","lastName":"FICTIF"},{"id":"C","firstName":"Charlie","lastName":"FICTIF"},{"id":"D","firstName":"Delta","lastName":"FICTIF"}],"mobileAdminMenu":[]}',NOW(6));
SQL
cat "$here/contacts_set_based.sql" "$here/contacts_write_rehearsal.sql" "$here/contact_keyword_index.sql" "$here/admin_metadata_rehearsal.sql" "$here/contact_snapshot_catchup.sql" >>"$work/fixture.sql"
"$base/bin/mariadbd" --no-defaults --bootstrap --basedir="$base" --datadir="$work/data" --skip-networking <"$work/fixture.sql" >"$work/bootstrap.log" 2>&1
"$base/bin/mariadbd" --no-defaults --basedir="$base" --datadir="$work/data" --skip-networking --socket="$work/db.sock" --pid-file="$work/db.pid" >"$work/server.log" 2>&1 &
pid=$!
client=("$base/bin/mariadb" --no-defaults --socket="$work/db.sock" --user=root --batch --skip-column-names synthetic_catchup_migration)
for ((i=0;i<100;i++)); do
    if "${client[@]}" -e 'SELECT 1' >/dev/null 2>&1; then break; fi
    sleep .1
done
"${client[@]}" -e 'SELECT ordinal,HEX(payload) FROM migration_contacts_v1 ORDER BY ordinal' >"$work/mirror-before.tsv"
cat >"$work/current.sql" <<'SQL'
UPDATE admin_state SET state_json='{"localContacts":[{"id":"B","firstName":"Beta","lastName":"FICTIF","city":"Vesoul","keywords":["Éducation"],"custom":{"nested":[null,true,"07000"]}},{"id":"A","firstName":"Alpha","lastName":"FICTIF","city":"Lure"},{"id":"B","firstName":"Beta","lastName":"FICTIF","city":"Vesoul","keywords":["Éducation"]},{"id":"N","firstName":"Nouveau","lastName":"FICTIF"},{"id":null,"firstName":"Sans","lastName":"FICTIF"}],"mobileAdminMenu":["contacts"]}',updated_at=NOW(6) WHERE id=1;
SQL
"${client[@]}" <"$work/current.sql"
"${client[@]}" -e 'SELECT SHA2(state_json,256) FROM admin_state WHERE id=1' >"$work/source-before"
cat >"$work/test.php" <<'PHP'
<?php
declare(strict_types=1);
[$script,$root,$socket,$action]=$argv;
require_once $root.'/api/contact_sql_snapshot.php';
require_once $root.'/api/contact_sql_metadata.php';
require_once $root.'/migration/load_contact_keyword_index.php';
$db=new PDO('mysql:unix_socket='.$socket.';dbname=synthetic_catchup_migration;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
try {
    switch ($action) {
        case 'catchup': $result=contact_snapshot_catchup($db); break;
        case 'index': $input=fopen($argv[4],'rb'); $result=contact_index_load($db,$input,true); fclose($input); break;
        case 'metadata': $result=sql_admin_load_compact($db,true); break;
        default: throw new RuntimeException('Unexpected fixture command');
    }
    echo json_encode($result,JSON_THROW_ON_ERROR),PHP_EOL;
} catch (Throwable $e) { fwrite(STDERR,$e->getMessage().PHP_EOL); exit(1); }
PHP
run() { "$php" "$work/test.php" "$here/.." "$work/db.sock" "$@"; }
run catchup >"$work/catchup.json"
if run catchup >/dev/null 2>&1; then exit 3; fi
if run metadata >/dev/null 2>&1; then exit 4; fi
"${client[@]}" -e 'SELECT ordinal,HEX(payload) FROM migration_contacts_work_v1 ORDER BY ordinal' >"$work/work.tsv"
node "$here/contact_keyword_projection.cjs" "$work/work.tsv" >"$work/projection.jsonl"
# A change to non-contact metadata is enough to invalidate the source fingerprint.
"${client[@]}" -e "UPDATE admin_state SET state_json=JSON_SET(state_json,'$.drift',1) WHERE id=1"
if run index "$work/projection.jsonl" >/dev/null 2>&1; then exit 5; fi
[[ $("${client[@]}" -e 'SELECT COUNT(*) FROM migration_contact_search_v1') == 0 ]]
"${client[@]}" <"$work/current.sql"
run index "$work/projection.jsonl" >"$work/index.json"
run metadata >"$work/metadata.json"
"${client[@]}" -e 'SELECT ordinal,HEX(payload) FROM migration_contacts_v1 ORDER BY ordinal' >"$work/mirror-after.tsv"
"${client[@]}" -e 'SELECT SHA2(state_json,256) FROM admin_state WHERE id=1' >"$work/source-after"
cmp "$work/mirror-before.tsv" "$work/mirror-after.tsv"
cmp "$work/source-before" "$work/source-after"
[[ $("${client[@]}" -e "SELECT COUNT(*) FROM migration_contacts_work_v1 WHERE contact_id='B'") == 2 ]]
[[ $("${client[@]}" -e 'SELECT COUNT(*) FROM migration_contacts_work_v1 WHERE contact_id IS NULL') == 1 ]]
[[ $("${client[@]}" -e "SELECT JSON_CONTAINS_PATH(state_json,'one','$.localContacts') FROM migration_admin_metadata_v1 WHERE id=1") == 0 ]]
node -e 'const fs=require("fs"), assert=require("node:assert/strict"); const [catchup,index,metadata]=process.argv.slice(1).map(f=>JSON.parse(fs.readFileSync(f,"utf8"))); assert.deepEqual(catchup,{verified:true,contacts:5,changedPositions:4,removedPositions:1}); assert.equal(index.indexedContacts,5); assert.deepEqual(metadata,{contacts:5,verified:true});' "$work/catchup.json" "$work/index.json" "$work/metadata.json"
echo 'Catch-up rehearsal OK: order, changed positions, deletion, duplicate/missing IDs, stale source refusal, index and metadata, raw mirror and source untouched.'
