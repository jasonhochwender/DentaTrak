#!/usr/bin/env bash
# Provision an isolated, disposable test database.
#
# Creates a scratch database from the committed baseline schema
# (tests/fixtures/baseline-schema.sql) and replays every migration in
# migrations/ in filename order. Migrations are idempotent by project
# convention, so replaying them over the baseline is safe and catches up any
# schema drift since the baseline was captured.
#
# The database is a THROWAWAY: dropping and re-provisioning is the normal
# reset workflow. Never point this at a database containing real data.
#
# Usage:
#   scripts/provision-test-database.sh [dbname]
#     default dbname: dental_case_tracker_test
#
# Connection inputs (env):
#   DB_HOST_LOCAL  default 127.0.0.1     DB_PORT_LOCAL default 3308
#   DB_USER_LOCAL  default root          DB_PASSWORD_LOCAL default root
#
# To run tests against the provisioned database:
#   DB_NAME=dental_case_tracker_test node tests/run-tests.js
#
# Safety: refuses to provision over the primary dev database name.

set -euo pipefail
cd "$(dirname "$0")/.."

DBNAME="${1:-dental_case_tracker_test}"
HOST="${DB_HOST_LOCAL:-127.0.0.1}"
PORT="${DB_PORT_LOCAL:-3308}"
USER="${DB_USER_LOCAL:-root}"
PASS="${DB_PASSWORD_LOCAL:-root}"

if [ "$DBNAME" = "dental_case_tracker" ]; then
    echo "REFUSAL: '$DBNAME' is the primary dev database name." >&2
    echo "The test database must be a separate, disposable schema." >&2
    exit 2
fi

# Locate mysql client: PATH first, then MAMP fallback
MYSQL=mysql
if ! command -v mysql >/dev/null 2>&1; then
    if [ -x /c/MAMP/bin/mysql/bin/mysql.exe ]; then
        MYSQL=/c/MAMP/bin/mysql/bin/mysql.exe
    else
        echo "mysql client not found on PATH or in MAMP" >&2
        exit 2
    fi
fi

runsql() {
    "$MYSQL" -h "$HOST" -P "$PORT" -u "$USER" ${PASS:+-p"$PASS"} "$@"
}

echo "== provisioning isolated test database '$DBNAME' on $HOST:$PORT"

# Drop + recreate for deterministic state (this is the documented reset path)
runsql -e "DROP DATABASE IF EXISTS \`$DBNAME\`; CREATE DATABASE \`$DBNAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
echo "   scratch database created"

if [ ! -s tests/fixtures/baseline-schema.sql ]; then
    echo "baseline schema missing: tests/fixtures/baseline-schema.sql" >&2
    exit 2
fi
runsql "$DBNAME" < tests/fixtures/baseline-schema.sql
echo "   baseline schema loaded"

# Replay all migrations in filename order (idempotent by project convention).
# Excluded: these two files live in migrations/ but are NOT schema migrations -
# they are live-environment operational probes (one appends rows to a Google
# Sheet, the other reads live integration credentials) with hardcoded
# production container paths. Replaying them in test/CI would be meaningless
# or cause external side effects.
EXCLUDE_MIGRATIONS="2026_11_02_mcp_sheet_check.php 2026_11_03_medit_verify.php"
count=0
fail=0
for mig in migrations/*.php; do
    base=$(basename "$mig")
    case " $EXCLUDE_MIGRATIONS " in
        *" $base "*) echo "   skipped non-schema probe: $base"; continue ;;
    esac
    out=$(DB_HOST_LOCAL="$HOST" DB_PORT_LOCAL="$PORT" DB_USER_LOCAL="$USER" DB_PASSWORD_LOCAL="$PASS" DB_NAME="$DBNAME" php "$mig" 2>&1) || {
        echo "   migration FAILED: $mig"
        echo "   $out" | head -5
        fail=$((fail+1))
        continue
    }
    count=$((count+1))
done
echo "   migrations replayed: $count ok, $fail failed"

# Verify object counts for a smoke signal
tables=$(runsql -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DBNAME'")
echo "   tables present: $tables"
if [ "$fail" -gt 0 ]; then
    echo "== provisioning completed WITH migration failures - investigate before trusting" >&2
    exit 1
fi
echo "== isolated test database ready: $DBNAME"
echo "   run tests against it with: DB_NAME=$DBNAME node tests/run-tests.js"
