#!/usr/bin/env bash
# Weekly isolated browser regression run.
#
# Isolation architecture (no production, no dev-database, no MAMP dependency):
#   1. scratch database reset from baseline + migrations (dental_case_tracker_test)
#   2. dedicated php -S instance serving the app with DB_NAME pointed at scratch
#      and EMAIL_OUTBOUND_DISABLED - all fixtures synthetic, created per-run
#   3. browser lane executed with BASE_URL pointed at that instance
#   4. everything torn down afterwards, zombies swept
#
# Dedicated credentials: browser tests authenticate with DENTATRAK_TEST_EMAIL /
# DENTATRAK_TEST_PASSWORD. The account is provisioned fresh into the scratch
# database by tests/test-helper-seed.php before the lane starts (the database
# is reset every run, so no state accumulates week over week).
#
# Schedule: registered as a Windows weekly task (see register-weekly-browser-task.ps1).
# Manual invocation: bash scripts/run-browser-lane-isolated.sh [--quick]
set -u
cd "$(dirname "$0")/.."
LOG_DIR=tests/.results/browser-weekly
mkdir -p "$LOG_DIR"
STAMP=$(date +%Y%m%d-%H%M%S)
RUNLOG="$LOG_DIR/run-$STAMP.log"
exec > >(tee "$RUNLOG") 2>&1

echo "== browser weekly run $STAMP =="

# 1. fresh scratch database
bash scripts/provision-test-database.sh || { echo "FATAL: scratch provisioning failed"; exit 1; }

# 2. dynamic port + isolated server
PORT=$(php -r 'require "tests/test-server-helper.php"; echo allocateTestPort();' | tail -1)
echo "isolated server port: $PORT"
DB_NAME=dental_case_tracker_test EMAIL_OUTBOUND_DISABLED=true \
    php -S 127.0.0.1:$PORT -t "$(pwd)" > "$LOG_DIR/server-$STAMP.log" 2>&1 &
SERVER_PID=$!
cleanup() {
    kill $SERVER_PID 2>/dev/null
}
trap cleanup EXIT

# readiness probe
ready=0
for i in $(seq 1 30); do
    code=$(curl -s -o /dev/null -w "%{http_code}" "http://127.0.0.1:$PORT/api/test-helpers.php" 2>/dev/null)
    if [ "$code" != "000" ] && [ -n "$code" ]; then ready=1; break; fi
    sleep 0.5
done
[ "$ready" = "1" ] || { echo "FATAL: isolated server never became ready"; exit 1; }
echo "isolated server ready"

# 2c. dedicated shared test credentials: several lane suites authenticate as
# one pre-existing account (DENTATRAK_TEST_EMAIL). Provisioned fresh into the
# scratch database through the test-helpers endpoint - synthetic, per-run.
TEST_EMAIL="browsertest@fixture.invalid"
TEST_PASSWORD="BrowserLane-Synthetic-1!"
seed=$(curl -s -X POST "http://127.0.0.1:$PORT/api/test-helpers.php" \
    -H "Content-Type: application/json" \
    -d "{\"action\":\"setup_test_user\",\"email\":\"$TEST_EMAIL\",\"password\":\"$TEST_PASSWORD\"}" 2>/dev/null)
echo "shared credential seed: $(echo "$seed" | head -c 120)"

# 3. lane execution (browser tests self-provision through registration or
#    test-helpers; tests sharing account state already serialize per house rules).
# DT_SKIP_SERVER_SWEEP=1 protects this script's own isolation server from the
# runner's zombie sweep - its lifecycle is owned by the EXIT trap above.
BASE_URL="http://127.0.0.1:$PORT" DB_NAME=dental_case_tracker_test EMAIL_OUTBOUND_DISABLED=true \
DT_SKIP_SERVER_SWEEP=1 \
DENTATRAK_TEST_EMAIL="$TEST_EMAIL" DENTATRAK_TEST_PASSWORD="$TEST_PASSWORD" \
    node tests/run-tests.js --browser --jobs 1 --timeout 180
rc=$?

echo "== run complete rc=$rc =="
exit $rc
