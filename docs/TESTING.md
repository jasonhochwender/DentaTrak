# DentaTrak Regression Testing

How to run, extend, and reason about the test suites. For the deployment-gate
mechanics see "CI deployment gate" below.

## Quick start

```bash
# Fast lane (no browser, no production, no live vendors) - the default:
node tests/run-tests.js

# Against an isolated scratch database instead of dev (recommended):
bash scripts/provision-test-database.sh            # one-time / reset
DB_NAME=dental_case_tracker_test node tests/run-tests.js

# The deployment-gate suite exactly as CI runs it:
DB_NAME=dental_case_tracker_test node tests/run-tests.js --tests-file tests/critical-suite.txt

# Other lanes:
node tests/run-tests.js --browser     # playwright/puppeteer tests (need MAMP + browsers)
node tests/run-tests.js --live        # live-vendor probes (sandbox credentials, network)
node tests/run-tests.js --prod        # production smoke tests - use deliberately

# Narrowing:
node tests/run-tests.js --filter workflow     # path substring
node tests/run-tests.js --tests-file FILE     # explicit list, one per line
node tests/run-tests.js --jobs 8 --timeout 90 # parallelism / per-test timeout
node tests/run-tests.js --list                # lane classification census
```

Exit code is 0 only when every executed test passes. Results land in
`tests/.results/<lane>.tsv` (path, verdict, seconds, rc, first output lines).

## Lanes

| lane | meaning | when it runs |
|---|---|---|
| fast | no browser, no production, no live-vendor network | local dev, CI gate (critical subset) |
| browser | playwright/puppeteer, needs the MAMP site or its own server | manual / pre-release |
| live | hits external vendor sandboxes (Open Dental demo, webhook.site, DS Core, Medit staging) | operational probing only, never a gate |
| prod | touches production dentatrak.com | deliberate post-deploy verification only |

Browser-lane automated execution (configured 2026-12-20):
`scripts/run-browser-lane-isolated.sh` runs the lane in a fully isolated
environment - scratch database reset, dedicated `php -S` instance with
`DB_NAME` pointed at scratch, per-run synthetic shared credentials seeded
through test-helpers, `DT_SKIP_SERVER_SWEEP=1` protecting the isolation
server from the runner's zombie sweep. Scheduled weekly on the dev
workstation (Sundays 03:00, task `DentaTrakBrowserRegressionWeekly`,
registration script `scripts/register-weekly-browser-task.ps1`); results in
`tests/.results/browser-weekly/`. Manual: `bash scripts/run-browser-lane-isolated.sh`.

Browser-lane prerequisites for MAMP-based manual runs: the MAMP site on
http://localhost/DentaTrak, playwright browsers installed, and test
credentials via `DENTATRAK_TEST_EMAIL`/`DENTATRAK_TEST_PASSWORD`. Suites
sharing the same account must run sequentially (the lane runner uses
--jobs 1 for browser lanes for this reason). Known per-test content rot
(selector/marker drift, hardcoded credential expectations in some suites)
is tracked as a separate work item from infrastructure - infrastructure
validated 2026-12-20: zero connection failures, UI login succeeds through
the isolated environment.

Classification is automatic by content (see `classify()` in run-tests.js) -
no manifest to keep in sync. A test that starts hitting a vendor sandbox
moves itself to the live lane automatically.

## The isolated test database

`scripts/provision-test-database.sh` creates a **disposable** database
(default `dental_case_tracker_test`) from `tests/fixtures/baseline-schema.sql`
plus a full replay of `migrations/*.php` in filename order. Re-running the
script drops and recreates - that is the intended reset workflow.

Rules:
- Never provision over `dental_case_tracker` (the script refuses).
- Tests must create and clean their own fixtures. Depending on rows that
  merely happen to exist in the dev database is a defect - repair the test
  (see the dscore-scan-connector self-provisioning repair for the pattern).
- The dev database is polluted with historical fixture residue
  (hundreds of `E2E Test`, `Parity Practice`, ... rows). Count-sensitive
  assertions are only meaningful against the isolated database.

## CI deployment gate

`cloudbuild.yaml` runs, in order, before the application image build:

1. build `Dockerfile.ci` (php-cli + node + mysql client, never deployed)
2. start scratch `mysql:8.4` (same major as production Cloud SQL) on the
   shared `cloudbuild` docker network
3. `scripts/ci-run-tests.sh` inside the runner image: provision scratch DB,
   then execute `tests/critical-suite.txt` with a 90s per-test timeout

Any failure stops the build: no candidate deploy, no production promotion,
no worker provisioning. The gate is fail-closed by construction - a broken
runner or missing file fails the step identically to a failing test.

### critical-suite.txt membership

Tests in the gate must be: audit-relevant, self-contained, externally
independent, clock-stable, and reliably green. Addition rule: three green
CI runs before a test may be added. Never weaken an assertion to gain entry.

## Writing new tests

House style (see tests/unified-identity-test.php for the template):

- CLI guard (`if (PHP_SAPI !== 'cli') exit;`)
- Self-provision fixtures with unique run suffixes; clean up in
  `register_shutdown_function` so even fatal errors clean up
- Neutralize external effects through documented environment guards
  (`EMAIL_OUTBOUND_DISABLED=true` first, before any include)
- Behavioral assertions on outcomes, not source-string matching; source-grep
  tests rot silently (exact whitespace, CRLF, refactored-but-correct code)
- Exit non-zero on any failure; print `PASS`/`FAIL <name>` per check
- MySQL note: `users.email` and similar use case-insensitive collation -
  a `WHERE` match cannot verify letter case; compare the fetched value in PHP
- Timezone note: never compare `strtotime()` of a database timestamp with
  `time()` - MySQL returns TIMESTAMP values in the session timezone while PHP
  runs UTC. Compute time differences inside SQL (see the account-lockout fix
  in unified-identity.php) or store/compare UTC consistently.

## Known hazards (learned the hard way)

- **Zombie dev servers**: tests that spawn `php -S` via proc_open orphan the
  server when force-killed; the next run hangs on the occupied fixed port.
  The runner sweeps these before/after lane runs. If tests hang locally:
  `powershell "Get-CimInstance Win32_Process -Filter \"Name='php.exe'\" |
  Where-Object { \$_.CommandLine -match '-S 127' } | Stop-Process -Force"`
- **Parallel fixture contention**: some suites share fixture tables; run
  `--jobs 1` or `--jobs 2` when in doubt. The CI gate uses `--jobs 2`.
- **Rate-limit burst tests** (demo-request-spam) are slow by design - they
  are excluded from the gate; give them 120s+ when run manually.
- **MSYS/Git-Bash**: background process management is unreliable - use
  persistent shell sessions for long runs; `xargs -P` stalls on this platform.
