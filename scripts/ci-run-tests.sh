#!/usr/bin/env bash
# Cloud Build regression-test stage orchestration.
#
# Runs INSIDE the ci-runner image (see Dockerfile.ci) with the scratch MySQL
# container reachable at $DB_HOST_LOCAL (default: testdb). Provisions a fresh
# isolated database from the committed baseline + migrations, then executes
# the critical regression suite against it. Any failure exits non-zero, which
# fails the build before any deployment step can run.
#
# Required env: DB_USER_LOCAL, DB_PASSWORD_LOCAL (scratch db credentials)
# Optional env: DB_HOST_LOCAL (default testdb), DB_PORT_LOCAL (default 3306)

set -euo pipefail
cd "$(dirname "$0")/.."

HOST="${DB_HOST_LOCAL:-testdb}"
PORT="${DB_PORT_LOCAL:-3306}"
USER="${DB_USER_LOCAL:?DB_USER_LOCAL required}"
PASS="${DB_PASSWORD_LOCAL:?DB_PASSWORD_LOCAL required}"
DBNAME="ci_regression_scratch"

echo "== ci regression stage: waiting for scratch mysql at $HOST:$PORT"
for i in $(seq 1 60); do
    if mysql -h "$HOST" -P "$PORT" -u "$USER" -p"$PASS" -e "SELECT 1" >/dev/null 2>&1; then
        echo "   mysql ready after ${i}s"
        break
    fi
    if [ "$i" = "60" ]; then
        echo "   mysql never became ready" >&2
        exit 1
    fi
    sleep 1
done

echo "== provisioning isolated scratch database"
DB_HOST_LOCAL="$HOST" DB_PORT_LOCAL="$PORT" DB_USER_LOCAL="$USER" DB_PASSWORD_LOCAL="$PASS" \
    bash scripts/provision-test-database.sh "$DBNAME"

echo "== installing composer dependencies (vendor/ is not in the build context)"
# Application code requires vendor/autoload.php (e.g. email-sender.php); the
# build context excludes vendor/ by design, so install pinned dependencies
# from composer.lock into the workspace before any test can run.
composer install --no-interaction --no-progress --prefer-dist --quiet

echo "== executing critical regression suite"
# EMAIL_OUTBOUND_DISABLED is the documented staging guard; belt-and-braces
# here since no credentials for any external service exist in this container.
export EMAIL_OUTBOUND_DISABLED=true
export DB_HOST_LOCAL="$HOST" DB_PORT_LOCAL="$PORT" DB_NAME="$DBNAME"
# .env does not exist in CI (gitignored secrets) - provide the dev credentials
# bootstrap expects, pointing at the scratch database.
export DB_USER_LOCAL="$USER" DB_PASSWORD_LOCAL="$PASS"

# Synthetic configuration the application requires before its behavior can be
# exercised. Every value is throwaway and encrypts/authenticates NOTHING real:
# - ENCRYPTION_KEY: IntegrationCredentials fails closed without a configured
#   key (correct production behavior); the scratch key encrypts synthetic
#   fixtures in the scratch database only.
# - BILLING_ENABLED: subscription enforcement is gated on this flag; the
#   critical suite verifies enforcement semantics, so billing must be ON.
# - OPEN_DENTAL_DEVELOPER_KEY: the adapter builds auth headers from server
#   config before the (mocked) transport is ever invoked; no network call
#   occurs in any critical-suite test.
export ENCRYPTION_KEY="ci-scratch-key-not-a-secret-$(echo -n ci | sha256sum | cut -c1-32)"
export BILLING_ENABLED=true
export OPEN_DENTAL_DEVELOPER_KEY="ci-synthetic-dev-key-no-vendor-contact"
export STRIPE_ENVIRONMENT=test

# jobs=2 balances speed against fixture-table contention; the scratch mysql
# in CI has no competing load so timeouts reflect genuine hangs.
rc=0
node tests/run-tests.js --tests-file tests/critical-suite.txt --jobs 2 --timeout 90 || rc=$?

if [ "$rc" -ne 0 ]; then
    echo "== critical suite FAILED - captured output of failing tests:"
    # The runner tsv carries the first ~300 chars of each failure's output -
    # print it here so Cloud Build logs diagnose without a reproduction cycle.
    awk -F'\t' '$2 != "PASS" { print "--- " $1; print substr($5, 1, 1200) }' tests/.results/fast.tsv 2>/dev/null || true
    exit "$rc"
fi

echo "== critical regression suite PASSED"
