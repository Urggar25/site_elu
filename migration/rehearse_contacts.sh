#!/usr/bin/env bash
# Synthetic, private, disposable MariaDB rehearsal. No production connection.
set -euo pipefail
umask 077
here=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
base=${1:?Usage: rehearse_contacts.sh /absolute/path/to/MariaDB [record_count]}
count=${2:-407425}
[[ "$count" =~ ^[0-9]{1,6}$ ]] && (( count >= 3 && count <= 500000 ))
[[ "$base" = /* && -x "$base/bin/mariadbd" && -x "$base/scripts/mariadb-install-db" ]]
work=$(mktemp -d /tmp/site-elu-sql-test.XXXXXXXX)
cleanup() { rm -rf -- "$work"; }
trap cleanup EXIT
mkdir "$work/data"
python3 - "$work/source.json" "$count" <<'PY'
import json
import sys
n = int(sys.argv[2])
with open(sys.argv[1], "w", encoding="utf-8") as f:
    f.write('{"notes":{"retained":true},"localContacts":[')
    for i in range(n):
        if i:
            f.write(",")
        cid = f"TEST_{i:06d}" if i < n-2 else ("TEST_000000" if i == n-2 else None)
        f.write(json.dumps({"id": cid, "firstName": "Élodie", "lastName": f"FICTIF_{i:06d}",
                            "city": "Vesoul", "zip": "07000", "keywords": ["art", "Éducation"],
                            "notes": "x"*288, "custom": {"nested": ["\n", "🥐", True, i]}},
                           ensure_ascii=False, separators=(",", ":")))
    f.write('],"activityLog":[]}')
PY
chmod 0644 "$work/source.json" # Synthetic fixture; its parent directory remains private.
"$base/scripts/mariadb-install-db" --no-defaults --basedir="$base" --datadir="$work/data" \
    --auth-root-authentication-method=normal --skip-test-db >"$work/init.log" 2>&1 || {
    cat "$work/init.log" >&2; exit 1;
}
cat >"$work/fixture.sql" <<SQL
CREATE DATABASE synthetic_migration;
USE synthetic_migration;
CREATE TABLE admin_state (id INT PRIMARY KEY,state_json LONGTEXT NOT NULL) ENGINE=InnoDB;
INSERT INTO admin_state VALUES (1, CONVERT(LOAD_FILE('$work/source.json') USING utf8mb4));
SELECT SHA2(state_json,256) INTO OUTFILE '$work/source-before.tsv' FROM admin_state WHERE id=1;
SQL
cat "$here/contacts_set_based.sql" >>"$work/fixture.sql"
cat >>"$work/fixture.sql" <<SQL
SELECT VERSION(), @@max_statement_time, OCTET_LENGTH(state_json), JSON_LENGTH(state_json,'$.localContacts')
INTO OUTFILE '$work/source.tsv' FROM admin_state WHERE id=1;
SELECT SHA2(state_json,256) INTO OUTFILE '$work/source-after.tsv' FROM admin_state WHERE id=1;
SELECT COUNT(*), SUM(contact_id IS NULL OR contact_id='') INTO OUTFILE '$work/staged.tsv'
FROM migration_contacts_v1;
SELECT COUNT(*) INTO OUTFILE '$work/duplicates.tsv' FROM (
    SELECT contact_id FROM migration_contacts_v1
    WHERE contact_id IS NOT NULL AND contact_id<>'' GROUP BY contact_id HAVING COUNT(*)>1
) AS duplicates;
SELECT COUNT(*) INTO OUTFILE '$work/mismatches.tsv' FROM admin_state AS a
CROSS JOIN JSON_TABLE(a.state_json,'$.localContacts[*]' COLUMNS (
  ordinal FOR ORDINALITY, payload JSON PATH '$' ERROR ON EMPTY ERROR ON ERROR
)) AS j
LEFT JOIN migration_contacts_v1 AS c ON c.ordinal=j.ordinal
WHERE a.id=1 AND (c.ordinal IS NULL OR BINARY c.payload<>BINARY j.payload);
SQL
start=$SECONDS
"$base/bin/mariadbd" --no-defaults --bootstrap --basedir="$base" --datadir="$work/data" \
    --skip-networking --secure-file-priv="$work" --innodb-buffer-pool-size=512M \
    --max-allowed-packet=512M --max-statement-time=120 \
    <"$work/fixture.sql" >"$work/result.log" 2>&1 || { cat "$work/result.log" >&2; exit 1; }
python3 - "$work" "$count" "$((SECONDS-start))" <<'PY'
import json
import sys
from pathlib import Path
w, expected, seconds = Path(sys.argv[1]), int(sys.argv[2]), int(sys.argv[3])
def read(name): return (w/(name+".tsv")).read_text().strip().split("\t")
version, limit, size, records = read("source")
rows, missing = map(int, read("staged"))
duplicates, mismatches = int(read("duplicates")[0]), int(read("mismatches")[0])
source_unchanged = read("source-before")==read("source-after")
assert int(records)==rows==expected and missing==duplicates==1 and mismatches==0 and source_unchanged
print(json.dumps(dict(version=version, sql_statement_limit_seconds=float(limit), source_bytes=int(size),
                      expected=expected, copied=rows, missing_ids=missing, duplicate_id_groups=duplicates,
                      payload_mismatches=mismatches, source_unchanged=source_unchanged,
                      elapsed_seconds=seconds)))
PY
