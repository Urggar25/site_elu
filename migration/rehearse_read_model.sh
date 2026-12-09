#!/usr/bin/env bash
# Small synthetic fixture only; no network, existing config or production data.
set -euo pipefail
umask 077
here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
base=${1:?Usage: rehearse_read_model.sh /absolute/path/to/MariaDB}
php=${PHP_BIN:-php}
work=$(mktemp -d /tmp/site-elu-read-test.XXXXXXXX)
trap 'rm -rf -- "$work"' EXIT
mkdir "$work/data"
"$php" --syntax-check "$here/../api/contact_sql_preview.php"
"$php" "$here/../tests/contact-sql-read.test.php" --plans >"$work/plans.json"
"$php" --syntax-check "$here/../api/contact_sql_write_model.php"
"$php" "$here/../tests/contact-sql-write.test.php" --plan >"$work/write-plan.json"
"$base/scripts/mariadb-install-db" --no-defaults --basedir="$base" --datadir="$work/data" \
    --auth-root-authentication-method=normal --skip-test-db >"$work/init.log" 2>&1 || {
    cat "$work/init.log" >&2; exit 1;
}
python3 - "$work" "$here" <<'PY'
import json
from pathlib import Path
import sys
w, here = map(Path, sys.argv[1:])
def lit(s): return "CONVERT(UNHEX('%s') USING utf8mb4)" % s.encode().hex()
fixture = {"deathCases":[{"id":"case1","deceasedId":"ID_A"}], "localContacts":[
    {"id":"ID_A","firstName":"Élo","lastName":"A_!% L","city":"Lure","unused":{"x":[]}},
    {"id":"ID_A","firstName":"Bob","lastName":"Axx","city":"Lure"},
    {"firstName":"Clara","lastName":"Li","city":"Vesoul","zip":"00321"},
    {"id":"ID_B","firstName":"Dan","lastName":"A_!% R","city":"Paris"},
]}
sql = ["CREATE DATABASE synthetic_migration;", "USE synthetic_migration;",
       """CREATE TABLE admin_state (id int PRIMARY KEY,state_json longtext
            CHARACTER SET utf8mb4 NOT NULL) ENGINE=InnoDB;""",
       "INSERT INTO admin_state VALUES (1,%s);" % lit(json.dumps(fixture,ensure_ascii=False)),
       (here/"contacts_set_based.sql").read_text()]
plans = json.loads((w/"plans.json").read_text())
for name, plan in plans.items():
    if name == "working_after":
        continue
    query = plan["sql"] + " INTO OUTFILE '%s';" % (w/(name+".tsv"))
    sql.append("SET @src=%s;\nPREPARE preview FROM @src;" % lit(query))
    args = []
    for i, v in enumerate(plan["args"]):
        args.append("@p%d" % i)
        sql.append("SET %s = %s;" % (args[-1], str(v) if type(v) is int else lit(v)))
    sql.append("EXECUTE preview%s;\nDEALLOCATE PREPARE preview;" %
               ((" USING "+",".join(args)) if args else ""))
write_plan = json.loads((w/"write-plan.json").read_text())
sql += [(here/"contacts_write_rehearsal.sql").read_text(),
        "SET @update_sql=%s;" % lit(write_plan["sql"]),
        "PREPARE mutate FROM @update_sql;",
        "SET @payload=%s, @ordinal=%d, @revision=%d;" % (lit(write_plan["args"][0]), *write_plan["args"][1:]),
        "START TRANSACTION;",
        "SET @before = (SELECT payload FROM migration_contacts_work_v1 WHERE ordinal=1 FOR UPDATE);",
        "EXECUTE mutate USING @payload,@ordinal,@revision;",
        "SET @won = ROW_COUNT();",
        """INSERT INTO migration_contacts_journal_v1 (ordinal,before_revision,before_payload,after_payload_sha256)
           SELECT ordinal,1,@before,SHA2(payload,256) FROM migration_contacts_work_v1 WHERE ordinal=1;""",
        "COMMIT;",
        "EXECUTE mutate USING @payload,@ordinal,@revision;",
        "SET @stale = ROW_COUNT();",
        "START TRANSACTION;",
        "SET @payload = %s, @revision = 2;" % lit('"must not persist"'),
        "EXECUTE mutate USING @payload,@ordinal,@revision;",
        "ROLLBACK;",
        """SELECT @won, @stale, revision,
           HEX(JSON_UNQUOTE(JSON_EXTRACT(c.payload,'$.notes'))),
           JSON_EXTRACT(c.payload,'$.unused.x'),
           (SELECT COUNT(*) FROM migration_contacts_journal_v1),
           BINARY m.payload = BINARY j.before_payload,
           BINARY SHA2(c.payload,256) = BINARY j.after_payload_sha256
           INTO OUTFILE '%s'
           FROM migration_contacts_work_v1 c
           JOIN migration_contacts_v1 m ON m.ordinal=c.ordinal
           JOIN migration_contacts_journal_v1 j ON j.ordinal=c.ordinal
           WHERE c.ordinal=1;""" % (w/"write.tsv")]
working = plans["working_after"]
sql += ["SET @work_sql=%s;" % lit(working["sql"]+" INTO OUTFILE '%s';" % (w/"working-after.tsv")),
        "PREPARE working_lookup FROM @work_sql;",
        "SET @work_ordinal=%d;" % working["args"][0],
        "EXECUTE working_lookup USING @work_ordinal;",
        "DEALLOCATE PREPARE working_lookup;"]
(w/"fixture.sql").write_text("\n".join(sql)+"\n")
PY
"$base/bin/mariadbd" --no-defaults --bootstrap --basedir="$base" --datadir="$work/data" \
    --skip-networking --secure-file-priv="$work" \
    <"$work/fixture.sql" >"$work/result.log" 2>&1 || { cat "$work/result.log" >&2; exit 1; }
python3 - "$work" <<'PY'
import json
from pathlib import Path
import sys
w=Path(sys.argv[1])
def read(k): return [r.split("\t", 1) for r in (w/(k+".tsv")).read_text().splitlines()]
def keys(k): return list(map(lambda r: int(r[0]),read(k)))
assert keys("page1")==[1,2,3],read("page1")
assert keys("page2")==[3,4],read("page2")
assert keys("prefix")==[1],read("prefix")
assert keys("id")==[1,2] and keys("id_missing")==[]
assert keys("ordinal")==[3] and json.loads(read("ordinal")[0][1])["zip"]=="00321"
meta=json.loads(read("metadata")[0][0])
assert "localContacts" not in meta and meta["deathCases"][0]["deceasedId"]=="ID_A"
print("MariaDB rehearsal: prepared page, accent/literal prefix, ambiguous ID, ordinal and metadata OK")
write=(w/"write.tsv").read_text().strip().split("\t")
assert write==["1","0","2","Écrit\nen deux lignes".encode().hex().upper(),"[]","1","1","1"],write
working = (w/"working-after.tsv").read_text().strip().split("\t",2)
assert working[:2]==["1","2"], working
assert json.loads(working[2].replace("\\\\n","\\n"))["notes"]=="Écrit\nen deux lignes"
print("MariaDB write fixture: one winner, stale revision rejected, rollback and mirror untouched")
PY
