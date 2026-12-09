#!/usr/bin/env bash
# End-to-end PHP + MariaDB rehearsal on 127.0.0.1 with temporary synthetic data only.
set -euo pipefail
umask 077
here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
base=${1:?Usage: rehearse_workbench_http.sh /absolute/path/to/MariaDB}
php=${PHP_BIN:-php}
work=$(mktemp -d /tmp/site-elu-http-test.XXXXXXXX)
sql_pid='' php_pid='' php2_pid=''
clean() {
    if [[ -n "$php2_pid" ]]; then kill "$php2_pid" 2>/dev/null || true; wait "$php2_pid" 2>/dev/null || true; fi
    if [[ -n "$php_pid" ]]; then kill "$php_pid" 2>/dev/null || true; wait "$php_pid" 2>/dev/null || true; fi
    if [[ -n "$sql_pid" ]]; then kill "$sql_pid" 2>/dev/null || true; wait "$sql_pid" 2>/dev/null || true; fi
    rm -rf -- "$work"
}
trap clean EXIT
mkdir -p "$work/data" "$work/site/api" "$work/site/assets" "$work/sessions"
cp "$here/../api/"{config,admin}.php "$here/../api/"contact_sql_*.php "$work/site/api/"
cp "$here/../assets/"contact-sql-workbench.{css,js} "$work/site/assets/"
"$php" -r 'if (!in_array("mysql", PDO::getAvailableDrivers(), true)) exit(2);'
read -r dbport webport web2port < <(python3 - <<'PY'
import socket
with socket.socket() as a, socket.socket() as b, socket.socket() as c:
    for sock in (a,b,c): sock.bind(("127.0.0.1",0))
    print(*(sock.getsockname()[1] for sock in (a,b,c)))
PY
)
"$base/scripts/mariadb-install-db" --no-defaults --basedir="$base" --datadir="$work/data" \
    --auth-root-authentication-method=normal --skip-test-db >"$work/init.log" 2>&1 || {
    cat "$work/init.log" >&2; exit 1;
}
cat >"$work/fixture.sql" <<'SQL'
CREATE DATABASE synthetic_migration CHARACTER SET utf8mb4;
USE synthetic_migration;
CREATE TABLE users (id INT PRIMARY KEY, role VARCHAR(30) NOT NULL);
INSERT INTO users VALUES (1,'admin'),(2,'moderator');
CREATE TABLE admin_state (id INT PRIMARY KEY,state_json LONGTEXT NOT NULL,updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB;
INSERT INTO admin_state (id,state_json) VALUES (1,'{"localContacts":[
{"id":"SYNTH_A","firstName":"Élo","lastName":"FICTIF","city":"Lure","phone":"00123","custom":{"kept":[]},"keywords":["Éducation","sport"]},
{"id":"SYNTH_B","firstName":"Zoé","city":"Lure","tags":[{"label":"Education"}]},
{"id":"SYNTH_DEAD","city":"Lure","keywords":["décès","sport"]},
{"id":"SYNTH_INST","city":"Lure","entityType":"institution","keywords":["Éducation"]},
{"id":"SYNTH_EXCLUDED","city":"Lure","keywords":["education","sport","archive"]},
{"id":"SYNTH_OTHER","city":"Vesoul","keywords":["sport"]},
{"id":"AMBIGUOUS","firstName":"Nina","city":"Vesoul"},
{"id":"AMBIGUOUS","firstName":"Agathe","city":"Vesoul"}
],"deathCases":[{"id":"D1","deceasedId":"NOM_ZOE_00_00_0000"}]}');
SQL
cat "$here/contacts_set_based.sql" "$here/contacts_write_rehearsal.sql" "$here/contact_keyword_index.sql" "$here/admin_metadata_rehearsal.sql" >>"$work/fixture.sql"
"$base/bin/mariadbd" --no-defaults --bootstrap --basedir="$base" --datadir="$work/data" \
    --skip-networking <"$work/fixture.sql" >"$work/bootstrap.log" 2>&1 || { cat "$work/bootstrap.log" >&2; exit 1; }
"$base/bin/mariadbd" --no-defaults --basedir="$base" --datadir="$work/data" --socket='' \
  --bind-address=127.0.0.1 --port="$dbport" --skip-name-resolve --pid-file="$work/sql.pid" \
  --log-error="$work/sql.log" --max-statement-time=120 >"$work/sql.stdout" 2>&1 &
sql_pid=$!
"$php" -d session.save_path="$work/sessions" -S "127.0.0.1:$webport" -t "$work/site" >"$work/php.log" 2>&1 &
php_pid=$!
"$php" -d session.save_path="$work/sessions" -S "127.0.0.1:$web2port" -t "$work/site" >"$work/php2.log" 2>&1 &
php2_pid=$!
client=("$base/bin/mariadb" --no-defaults --protocol=TCP --host=127.0.0.1 --port="$dbport" --user=root --skip-ssl)
for n in {1..20}; do
  if "${client[@]}" -e 'SELECT 1' >"$work/ping.log" 2>&1; then break; fi
  sleep .15
done
"${client[@]}" -e 'SELECT 1' >/dev/null 2>&1 || { cat "$work/sql.log" >&2; exit 1; }
web="http://127.0.0.1:$webport/api"
http() { curl --noproxy '*' -sS --max-time 10 -w '%{http_code}' "$@"; }
[[ $(http -o "$work/off" "$web/contact_sql_workbench.php") == 404 ]]

dbauth=$(python3 -c 'import secrets; print(secrets.token_hex(18))')
"${client[@]}" <<SQL
CREATE USER 'rehearsal_cli'@'127.0.0.1' IDENTIFIED BY '$dbauth';
GRANT SELECT ON synthetic_migration.users TO 'rehearsal_cli'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON synthetic_migration.migration_contacts_work_v1 TO 'rehearsal_cli'@'127.0.0.1';
GRANT INSERT ON synthetic_migration.migration_contacts_journal_v1 TO 'rehearsal_cli'@'127.0.0.1';
GRANT SELECT, INSERT, UPDATE ON synthetic_migration.migration_contact_search_v1 TO 'rehearsal_cli'@'127.0.0.1';
GRANT SELECT, INSERT, DELETE ON synthetic_migration.migration_contact_keyword_v1 TO 'rehearsal_cli'@'127.0.0.1';
GRANT SELECT ON synthetic_migration.migration_contact_index_ready_v1 TO 'rehearsal_cli'@'127.0.0.1';
GRANT SELECT, INSERT ON synthetic_migration.migration_contact_alias_v1 TO 'rehearsal_cli'@'127.0.0.1';
GRANT SELECT, INSERT ON synthetic_migration.migration_contact_lifecycle_v1 TO 'rehearsal_cli'@'127.0.0.1';
GRANT SELECT ON synthetic_migration.migration_contact_index_lock_v1 TO 'rehearsal_cli'@'127.0.0.1';
GRANT SELECT ON synthetic_migration.admin_state TO 'rehearsal_cli'@'127.0.0.1';
GRANT SELECT, UPDATE ON synthetic_migration.migration_admin_metadata_v1 TO 'rehearsal_cli'@'127.0.0.1';
SQL
cat >"$work/site/api/db.php" <<PHP
<?php
define('SITE_SQL_CONTACT_WORKBENCH', true);
define('SITE_SQL_CONTACT_FILTERS', true);
define('SITE_SQL_CONTACT_LIFECYCLE', true);
define('SITE_SQL_DEATH_ENTITY_REHEARSAL', true);
define('SITE_SQL_ADMIN_COMPACT', true);
define('SITE_SESSION_NAME', 'rehearsal_contacts');
define('DB_NAME', 'synthetic_migration');
define('DB_HOST', '127.0.0.1');
define('DB_PORT', $dbport);
define('DB_USER', 'rehearsal_cli');
define('DB_PASSWORD', '$dbauth');
PHP
for uid in 1 2; do
  "$php" -d session.save_path="$work/sessions" -r '
    session_name("rehearsal_contacts"); session_id("fixture-user-".$argv[1]);
    session_start(); $_SESSION["user_id"]=(int)$argv[1]; session_write_close();
  ' "$uid"
done
admin='rehearsal_contacts=fixture-user-1'
mod='rehearsal_contacts=fixture-user-2'
[[ $(http -o "$work/no-session" "$web/contact_sql_workbench.php") == 401 ]]
[[ $(http -b "$mod" -o "$work/moderator" "$web/contact_sql_workbench.php") == 403 ]]
[[ $(http -b "$admin" -o "$work/page.html" "$web/contact_sql_workbench.php") == 200 ]]
token=$(sed -n 's/.*name="contact-workbench-token" content="\([a-f0-9]\{64\}\)".*/\1/p' "$work/page.html")
[[ "$token" =~ ^[a-f0-9]{64}$ ]]
api="$web/contact_sql_workbench_api.php"
post() {
  local data="$1" out="$2"
  http -b "$admin" -H "X-Contact-Workbench-Token: $token" -H 'Content-Type: application/json' --data "$data" -o "$work/$out" "$api"
}
[[ $(http -b "$admin" -H 'Content-Type: application/json' --data '{"action":"page"}' -o "$work/no-csrf" "$api") == 403 ]]
[[ $(post '{"action":"search-page"}' before-index.json) == 503 ]]
metaurl="$web/admin.php?action=sql-metadata-rehearsal"
[[ $(http -o "$work/meta-unauth" "$metaurl") == 401 ]]
[[ $(http -b "$mod" -o "$work/meta-mod" "$metaurl") == 403 ]]
[[ $(http -b "$admin" -o "$work/meta-before" "$metaurl") == 503 ]]
load_metadata() {
  "$php" -r '
    require $argv[1];
    $db = new PDO("mysql:host=127.0.0.1;port=".$argv[2].";dbname=synthetic_migration;charset=utf8mb4","root","",[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false
    ]);
    try { echo json_encode(sql_admin_load_compact($db)) ."\n"; }
    catch (Throwable $e) { fwrite(STDERR,"Fixture metadata load refused: ".$e->getMessage()."\n"); exit(2); }
  ' "$here/../api/contact_sql_metadata.php" "$dbport"
}
"${client[@]}" synthetic_migration -e "UPDATE migration_contacts_v1 SET payload=JSON_SET(payload,'$.city','Mutated') WHERE ordinal=1"
if load_metadata 2>/dev/null; then exit 13; fi
"${client[@]}" synthetic_migration -e "UPDATE migration_contacts_v1 m JOIN (SELECT j.ordinal,j.payload FROM admin_state a CROSS JOIN JSON_TABLE(a.state_json,'$.localContacts[*]' COLUMNS (ordinal FOR ORDINALITY,payload JSON PATH '$')) j WHERE a.id=1 AND j.ordinal=1) x ON x.ordinal=m.ordinal SET m.payload=x.payload"
load_metadata >"$work/compact-initialized.json"
if load_metadata 2>/dev/null; then exit 14; fi
[[ $(http -b "$admin" -o "$work/compact-before.json" "$metaurl") == 200 ]]

version=$(node -pe 'JSON.parse(require("fs").readFileSync(process.argv[1])).version' "$work/compact-before.json")
meta_post() {
  http -b "$admin" -H "X-Contact-Workbench-Token: $token" -H 'Content-Type: application/json' --data "$1" -o "$work/$2" "$metaurl"
}
changes="{\"version\":\"$version\",\"changes\":{\"mobileAdminMenu\":[\"contacts\",\"death\"]}}"
[[ $(http -b "$admin" -H 'Content-Type: application/json' --data "$changes" -o "$work/meta-csrf" "$metaurl") == 403 ]]
[[ $(meta_post "${changes/mobileAdminMenu/localContacts}" compact-contacts-refused.json) == 400 ]]
[[ $(meta_post "$changes" compact-saved.json) == 200 ]] || { cat "$work/compact-saved.json"; exit 16; }
[[ $(meta_post "$changes" compact-stale.json) == 409 ]]


"${client[@]}" --batch --raw --skip-column-names synthetic_migration \
  -e 'SELECT ordinal,HEX(payload) FROM migration_contacts_v1 ORDER BY ordinal' >"$work/index.tsv"
node "$here/contact_keyword_projection.cjs" "$work/index.tsv" >"$work/index.jsonl"
sed '1 s/"sha256":"./"sha256":"z/' "$work/index.jsonl" >"$work/index-invalid.jsonl"
load_index() {
  "$php" -r '
    require $argv[1];
    $db = new PDO("mysql:host=127.0.0.1;port=".$argv[2].";dbname=synthetic_migration;charset=utf8mb4","root","",[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false
    ]);
    try { echo json_encode(contact_index_load($db,fopen($argv[3],"rb"))) ."\n"; }
    catch (Throwable $e) { fwrite(STDERR,"Fixture index load refused.\n"); exit(2); }
  ' "$here/load_contact_keyword_index.php" "$dbport" "$1"
}
if load_index "$work/index-invalid.jsonl" 2>/dev/null; then exit 6; fi
load_index "$work/index.jsonl" >"$work/index-report.json"
[[ $(post '{"action":"search-page","city":"Lure","keywordIds":["education","sport"],"keywordExcludeIds":["archive"]}' search-page.json) == 200 ]]
[[ $(post '{"action":"search-select","city":"Lure","keywordIds":["education","sport"],"keywordExcludeIds":["archive"]}' search-select.json) == 200 ]]
[[ $(post '{"action":"search-export","city":"Lure","keywordIds":["education","sport"],"keywordExcludeIds":["archive"]}' search-export.json) == 200 ]]
[[ $(post '{"action":"search-count","city":"Lure","keywordIds":["education","sport"],"keywordExcludeIds":["archive"]}' search-count.json) == 200 ]]
[[ $(post '{"action":"search-select","city":"Lure","keywordIds":["education","sport","education"],"keywordMode":"AND","keywordExcludeIds":["archive"]}' search-and.json) == 200 ]]
[[ $(post '{"action":"search-select","city":"Lure","includeDeceased":true,"keywordIds":["deces","education"],"keywordExcludeIds":["education"]}' search-dead.json) == 200 ]]
[[ $(post '{"action":"page","limit":1,"city":"Lure"}' listing.json) == 200 ]]
[[ $(post '{"action":"page","limit":1,"city":"Lure","after":"1"}' following.json) == 200 ]]
[[ $(post '{"action":"save","ordinal":"1","revision":"1","patch":{"phone":"00097"}}' saved.json) == 200 ]]
[[ $(post '{"action":"save","ordinal":"1","revision":"1","patch":{"phone":"00090"}}' stale.json) == 409 ]]
[[ $(post '{"action":"by-ordinal","ordinal":"1"}' reload.json) == 200 ]]
# Separate PHP processes, shared MariaDB and a common expected revision:
# one writer must win, the other must receive 409 and leave no extra journal entry.
post '{"action":"save","ordinal":"2","revision":"1","patch":{"phone":"00011"}}' race-a.json >"$work/race-a.status" &
race1=$!
http -b "$admin" -H "X-Contact-Workbench-Token: $token" -H 'Content-Type: application/json' \
  --data '{"action":"save","ordinal":"2","revision":"1","patch":{"phone":"00022"}}' \
  -o "$work/race-b.json" "http://127.0.0.1:$web2port/api/contact_sql_workbench_api.php" >"$work/race-b.status" &
race2=$!
wait "$race1"; wait "$race2"
# Bridge hosted in the existing admin API; no legacy settings are touched.
compat_post() {
  local data="$1" out="$2"
  http -b "$admin" -H "X-Contact-Workbench-Token: $token" -H 'Content-Type: application/json' --data "$data" \
    -o "$work/$out" "$web/admin.php?action=sql-contact-rehearsal"
}
create='{"action":"create","receipt":"00000000000000000000000000000001","firstName":"Anne","lastName":"FICTIF","city":"Lure"}'
[[ $(compat_post "$create" created.json) == 200 ]]
[[ $(compat_post "$create" replayed.json) == 200 ]]
[[ $(compat_post "${create/FICTIF/OTHER}" replay-bad.json) == 409 ]] || exit 9
[[ $(compat_post '{"action":"by-ordinal","ordinal":"9"}' created-row.json) == 200 ]]
[[ $(compat_post '{"action":"rename","receipt":"00000000000000000000000000000002","ordinal":"9","revision":"1","firstName":"Anna","lastName":"FICTIF","city":"Vesoul"}' renamed.json) == 200 ]]
[[ $(compat_post '{"action":"by-ordinal","ordinal":"9"}' renamed-row.json) == 200 ]]
[[ $(compat_post '{"action":"rename","receipt":"00000000000000000000000000000003","ordinal":"1","revision":"2","firstName":"Anna","lastName":"FICTIF"}' rename-source-refused.json) == 409 ]]
[[ $(compat_post '{"action":"retire","receipt":"00000000000000000000000000000004","ordinal":"2","revision":"2"}' linked-refused.json) == 409 ]]
[[ $(compat_post '{"action":"retire","receipt":"00000000000000000000000000000005","ordinal":"7","revision":"1"}' ambiguous-refused.json) == 409 ]]
[[ $(compat_post '{"action":"retire","receipt":"00000000000000000000000000000006","ordinal":"9","revision":"2"}' retired.json) == 200 ]]
[[ $(compat_post '{"action":"by-ordinal","ordinal":"9"}' retired-missing.json) == 404 ]]
[[ $(compat_post '{"action":"search-select","city":"Vesoul","limit":200}' retirement-search.json) == 200 ]]


deathurl="$web/admin.php?action=sql-death-entity-rehearsal"
death_post() {
  http -b "$admin" -H "X-Contact-Workbench-Token: $token" -H 'Content-Type: application/json' --data "$1" -o "$work/$2" "$deathurl"
}
[[ $(http -o "$work/death-no-session" "$deathurl") == 401 ]]
[[ $(http -b "$admin" -o "$work/death-no-token" --data '{}' "$deathurl") == 403 ]]
death='{"operation":"creation","entityUpdates":[{"collection":"deathCases","id":"D2","insertIfMissing":true,"value":{"id":"D2","deceasedId":"SYNTH_A","deathDate":"2026-01-02","updatedAt":"2026-01-10T00:00:00.000Z","relatives":[{"contactId":"SYNTH_OTHER"}]}},{"collection":"localContacts","id":"SYNTH_A","value":{"id":"SYNTH_A","phone":"STALE_SHOULD_NOT_COPY","deathDateApprox":"2026-01-02"}}]}'
[[ $(death_post "${death/01-02/01-99}" death-rollback.json) == 400 ]]
[[ $(death_post "$death" death-created.json) == 200 ]] || { cat "$work/death-created.json"; exit 11; }
[[ $(death_post "${death//D2/D3}" death-duplicate.json) == 409 ]]
stale='{"entityUpdates":[{"collection":"deathCases","id":"D2","expectedUpdatedAt":"old","value":{"id":"D2","deceasedId":"SYNTH_A","deathDate":"2026-01-02","updatedAt":"2026-01-10T00:00:00.001Z","relatives":[]}}]}'
[[ $(death_post "$stale" death-stale.json) == 409 ]]
[[ $(death_post "${stale/old/2026-01-10T00:00:00.000Z}" death-relative.json) == 200 ]]
[[ $(compat_post '{"action":"by-ordinal","ordinal":"1"}' death-row.json) == 200 ]]
[[ $(compat_post '{"action":"search-select","city":"Lure","keywordIds":["deces"],"includeDeceased":true}' death-filter.json) == 200 ]]


"${client[@]}" --batch --skip-column-names synthetic_migration -e "
SELECT COUNT(*) FROM migration_contacts_journal_v1;
SELECT revision FROM migration_contacts_work_v1 WHERE ordinal=2;
SELECT CONCAT(retired,':',revision) FROM migration_contacts_work_v1 WHERE ordinal=9;
SELECT COUNT(*) FROM migration_contact_lifecycle_v1;
SELECT COUNT(*) FROM migration_contacts_v1;
SELECT JSON_UNQUOTE(JSON_EXTRACT(payload,'$.phone')) FROM migration_contacts_v1 WHERE ordinal=1;
SELECT JSON_UNQUOTE(JSON_EXTRACT(state_json,'$.localContacts[0].phone')) FROM admin_state WHERE id=1;
SELECT JSON_LENGTH(JSON_EXTRACT(state_json,'$.deathCases')) FROM admin_state WHERE id=1;
SELECT JSON_LENGTH(JSON_EXTRACT(state_json,'$.deathCases[1].relatives')) FROM migration_admin_metadata_v1 WHERE id=1;
SELECT JSON_LENGTH(JSON_EXTRACT(state_json,'$.deathCases')) FROM migration_admin_metadata_v1 WHERE id=1;
SELECT BINARY SHA2(a.state_json,256)=BINARY m.source_sha256 FROM admin_state a JOIN migration_admin_metadata_v1 m ON a.id=m.id;
SELECT JSON_CONTAINS_PATH(state_json,'one','$.localContacts') FROM migration_admin_metadata_v1 WHERE id=1;
" >"$work/preservation.txt"
[[ $(http -b "$admin" -o "$work/compact-after.json" "$metaurl") == 200 ]]
python3 - "$work" <<'PY'
import json
from pathlib import Path
import sys
w=Path(sys.argv[1])
def read(k): return json.loads((w/(k+".json")).read_text())
assert read("listing")["nextCursor"]=="1"
assert read("following")["records"][0]["contact"]["id"]=="SYNTH_B"
assert read("saved")=={"ok":True,"verified":True,"revision":"2"}
assert read("reload")["record"]["contact"]["phone"]=="00097"
assert read("reload")["record"]["contact"]["custom"]["kept"]==[]
assert read("index-report")=={"indexedContacts":8,"indexedTerms":9}
def ords(name): return [r["ordinal"] for r in read(name)["records"]]
assert ords("search-page")==ords("search-export")==read("search-select")["ordinals"]==["1","2"]
assert read("search-count")["total"]==2
assert read("search-and")["ordinals"]==["1"]
assert read("search-dead")["ordinals"]==["3"]

assert sorted((w/("race-"+k+".status")).read_text() for k in ("a","b"))==["200","409"]
assert read("created")=={"ok":True,"verified":True,"ordinal":"9","revision":"1","replayed":False}
assert read("replayed")=={**read("created"),"replayed":True}
assert read("renamed-row")["record"]["contact"]["id"]==read("created-row")["record"]["contact"]["id"]
assert read("renamed-row")["record"]["contact"]["firstName"]=="Anna"
assert "référencée" in read("linked-refused")["error"]
assert "ambiguë" in read("ambiguous-refused")["error"]
assert "9" not in read("retirement-search")["ordinals"]
assert (w/"preservation.txt").read_text().splitlines()==["5","2","1:3","3","8","00123","00123","1","0","2","1","0"]
death_contact=read("death-row")["record"]["contact"]
assert death_contact["phone"]=="00097" and death_contact["custom"]=={"kept":[]}
assert death_contact["deathDateApprox"]=="2026-01-02" and death_contact["keywords"]==death_contact["tags"]==["décès"]
assert read("death-filter")["ordinals"]==["1","3"]
assert read("death-created")["verified"] and read("death-relative")["verified"]
assert read("compact-initialized")=={"contacts":8,"verified":True}
assert len(read("compact-before")["state"]["deathCases"])==1
assert "localContacts" not in read("compact-before")["state"]
assert len(read("compact-after")["state"]["deathCases"])==2 and "localContacts" not in read("compact-after")["state"]
assert read("compact-after")["state"]["mobileAdminMenu"]==["contacts","death"]
assert read("compact-after")["version"]>read("compact-saved")["version"]>read("compact-before")["version"]
assert read("compact-saved")["verified"]
print("HTTP rehearsal OK: death-case create/edit, stale guard, reference and date validation, atomic rollback, SQL index and untouched legacy contacts; default-off, session/role/CSRF, paging, save/two-writer conflict/re-read, create, idempotency, stable rename, protected soft retirement, raw mirror and source untouched.")
PY
