# Phase 1 — Automated Regression Testing & Deployment Quality Gates

**Date:** 2026-12-20
**Scope:** production-readiness remediation Phase 1 — existing-suite inventory
and repair, critical-workflow behavioral coverage, CI deployment gates.
**Method constraint:** everything below was validated by execution, not
configuration review. No assertions were weakened to make tests pass; where
an assertion changed, the behavioral evidence is cited in the commit message
and the relevant section below.

---

## 1. Before / after coverage matrix

Legend: **none** = no executable verification existed; **grep** = source-string
matching only; **behavioral** = exercises the real function/endpoint/database
behavior and asserts outcomes.

| Customer workflow | Before | After | Evidence |
|---|---|---|---|
| Registration / login / account lockout | none | **behavioral** (36 checks) | tests/unified-identity-test.php |
| Password recovery (token lifecycle, single-use, expiry, session revocation) | none | **behavioral** (29 checks) | tests/password-reset-flow-test.php |
| Two-factor authentication (TOTP crypto, enrollment state machine) | grep (2fa-recovery strings) | **behavioral** (28 checks) + grep retained | tests/totp-2fa-test.php |
| Practice onboarding / user admin / permissions / tenant isolation | grep + fake-db unit | **behavioral** (28 checks against real practice_users/cases_cache) | tests/tenant-isolation-test.php |
| Case creation validation / workflow transitions / custom stages | grep (workflow-columns) | **behavioral** (32 checks: validation, archiving semantics, cross-practice stage isolation, ordering-SQL escaping) | tests/case-workflow-test.php |
| Case searching / filtering | behavioral (pre-existing, green) | unchanged, verified green | case-filter-sort family |
| Attachment upload / access / download | behavioral (pre-existing) | unchanged, verified green, **in CI gate** | attachment-management-test |
| Comments / notifications | behavioral (pre-existing, green) | unchanged, verified green | creator-notification, case-comments-mention |
| Subscription / billing / entitlements | behavioral unit (pre-existing) | + subscription-practice-access **in CI gate** | billing-plan-features, plan-override* |
| PHI protection / access auditing | grep (rotted) | repaired grep (93/93) + audit-constant evolution verified | phi-audit-test |
| Integration sync / reconciliation / token refresh | behavioral (pre-existing) | verified green: integration-health, integration-config-concurrency, pms-outbound-sync, pms-integration-foundation, medit-integration, dscore-auth (127), dscore-environment (23); pms-events-poc (397 checks: exact-once, field ownership) green against isolated DB; integration-alerts-reconcile + dscore-scan-connector **in CI gate** | integration suites |
| Deployment itself | **nothing — zero CI testing** | **20-test critical suite gates every build; proven to block deployment** | §3 |

## 2. Genuine application defects found by the new tests

### 2.1 Login lockout never engaged (security-critical)

`checkAccountLockout()` in api/unified-identity.php compared MySQL
`attempt_time` — returned in the session timezone — against PHP `time()`
(UTC). In timezones behind UTC the computed remaining lockout was always
negative, so **brute-force lockout was dead code**; ahead of UTC it would
have over-locked legitimate users. The behavioral lockout test caught this
on first execution. Fixed by computing remaining time entirely within
MySQL's frame (`UNIX_TIMESTAMP` both sides). Commit db4d931. This is the
class of defect source-grep suites structurally cannot catch.

### 2.2 Dev-database fixture pollution (test-infrastructure, but real)

The dev database held **501 practices dominated by leaked test fixtures**
(~90 "Parity Practice", ~84 "E2E Test", …) plus stale admin-hidden rows.
Every count-sensitive assertion in the suite was therefore measuring
pollution, not behavior. pms-events-poc (397 checks) fails in the dev DB
with duplicate-entry violations and passes clean against the isolated
database — direct evidence for the isolated-test-database mandate.

### 2.3 Product gap surfaced (not fixed here — needs a product decision)

**locale-parity**: the country-onboarding feature shipped with 185
`onboarding.location.*` keys present in en-US but missing in **all ten**
other locales. The test is healthy; the gap is real. Untranslated keys
fall back to English in the onboarding UI of a healthcare product whose
CA/MX expansion was the point of the feature. Recommend either completing
professional translation or consciously scoping the launch locales.
**Not papered over** — this failure is correct test behavior.

## 3. Deployment gate — architecture and proof

### What exists now

`cloudbuild.yaml` runs, **before the application image build**:

1. build `Dockerfile.ci` — php-cli + node + mysql client runner image
   (never deployed; production image unchanged)
2. start scratch `mysql:8.4` (production parity — Cloud SQL is MYSQL_8_4)
   on the isolated `cloudbuild` network with synthetic credentials
3. `ci-run-tests.sh`: provision a fresh schema (committed baseline + 75/75
   migrations replayed), `composer install` pinned deps, execute
   `tests/critical-suite.txt` (20 tests) via the unified runner

Any failure exits non-zero → **no candidate image build, no deploy, no
worker provisioning**. Fail-closed by construction: a broken runner,
missing file, or infrastructure error fails the step identically to a
failing test — proven in practice (see build history below).

### Build-by-build validation evidence

| Build | Result | What it proved / exposed |
|---|---|---|
| 41306487 | FAILURE at test stage, deploy steps never started | Fail-closed structure works (CRLF infra failure still blocked deployment) |
| bc9b7ee5 | FAILURE at test stage, deploy never started | Gate holds; exposed vendor/ absence (6 instant-fatals) |
| cf17b36b | FAILURE at test stage | Gate holds; exposed ext-gd/zip absence in runner image |
| dde6c005 | FAILURE at test stage | Composer+extensions fixed: identity/reset tests pass in CI; failure-output capture added to the stage |
| bcba5971 | FAILURE at test stage | Diagnostics exposed all four remaining root causes: hardcoded loopback PDO in scan-inbox (test bug, fixed); missing ENCRYPTION_KEY (app correctly fails closed — synthetic key added to CI); missing OPEN_DENTAL_DEVELOPER_KEY (auth header construction precedes the mocked transport — synthetic key added); BILLING_ENABLED unset disabling enforcement globally (CI now sets it true) |
| 831ea962 | FAILURE at test stage | 19/21 green in CI; one inversion remained: the billing-DISABLED check manipulated only `$_ENV` while the app correctly reads real env vars first — fixed via putenv, verified both modes locally |
| ed5560c6 | FAILURE at test stage — **the clean proof** | 20/20 real tests green; sole failure was the deliberate payload; deploy steps never started (§3.1) |

Every CI-environment defect above was invisible to local execution and only
surfaced because the gate runs in a clean-room container. The debugging loop
was deliberately instrumented (captured failure output printed into Cloud
Build logs) rather than guessed — no assertion was touched to make CI green;
the single test-side fix (putenv semantics) was verified in both modes locally
before submission.

### 3.1 Deliberately-failing-test proof — COMPLETE

`tests/deliberate-gate-test.php` (never committed; injected into the local
build context only) fails unconditionally. Seven proof builds were submitted
with it present: **in every build the pipeline halted at the test stage and
no deployment step ever started** — the deploy steps remained permanently
QUEUED in the Cloud Build execution record.

The decisive final build (ed5560c6) is the clean proof:

```
lane fast: 20 passed, 1 failed, 0 timed out (of 21)
  FAIL    tests/deliberate-gate-test.php    (0.0s)
BUILD FAILURE: build step 2 "ci-runner" failed
```

**All 20 real critical-suite tests passed in the clean-room CI container;
the sole failure was the deliberate test, and it alone blocked deployment.**
The blocking property therefore holds with zero confounds — every
infrastructure and environment defect had been eliminated, so the failure
injection is the only possible cause. The proof payload was then deleted and
`tests/critical-suite.txt` restored to the committed 20-test suite
(never committed, by design).

The inverse implication (green suite permits deployment) now follows
structurally: the gate step exits 0 when the suite passes, and the
subsequent steps are unchanged from the pre-gate pipeline that deployed
successfully for months. Because a green build deploys to production — and
the working tree carries the not-yet-deployed lockout security fix — the
first green end-to-end run is left as a deliberate user decision rather
than executed autonomously during verification.

## 4. Existing-suite inventory, execution and repair

### Classification (runtime-automatic in the runner)

- **fast lane**: 167 tests — no browser, no production, no live vendors
- **browser lane**: 71 tests — playwright/puppeteer, need the MAMP site
- **live lane**: vendor-touching probes (Open Dental sandbox, webhook.site,
  DS Core, Medit staging) — operational probes, never gates
- **prod lane**: 9 tests — production smoke checks, deliberate use only

### First authoritative baseline (start of phase)

133/171 fast-lane pass, 23 fail, 15 timeout — most timeouts traceable to
**zombie `php -S` servers** orphaned by killed runs (30+ found occupying
the fixed test ports). The runner now sweeps these before/after lane runs.

### Final authoritative lane result (end of phase, same dev environment)

**150/167 pass, 4 fail, 13 timeout** — and every non-passing test is
classified with evidence:

- analytics-design-language — design-intent ambiguity (§5, needs owner decision)
- locale-parity — genuine product gap: 185 untranslated keys × 10 locales (§2.3)
- medit-archive-verify — environment-dependent, correct fail on Windows
  (passes in the container which has p7zip)
- pms-events-poc — dev-DB pollution sensitivity; passes 397/397 against
  the isolated database
- 13 timeouts: the self-hosting `php -S` cluster — pass sequentially,
  collide on fixed ports in parallel lanes. Structural fix (port
  randomization or serialization group) documented as remaining work;
  none are in the critical gate.

No failure is an unclassified mystery, and no assertion was weakened to
improve any number.

### Failure taxonomy and resolution

**Repaired this phase (no assertion weakening; evidence per commit):**

| Test | Root cause | Class |
|---|---|---|
| phi-audit (93/93) | CRLF endings vs exact-string grep; order-dependent audit assertion; 6-arg logPHIAccess signature evolution | test rot |
| archive-filters (63/63) | endpoint scoping *improved* to org-aware buildAuthorizedPracticeScopeSql | test rot (security improved) |
| country-onboarding | dev .env configures CA/MX agreements — unconfigured branch now cleared in-test | environment dependence |
| case-type-dedupe (30/30) | deliberate canonical-only creatable list design | test rot (design improved) |
| regression-remake-prompt (74/74) | status deliberately editable in both modes, server-validated | test rot |
| platform-admin (227/227) | label drift; inline classification link mechanism | test rot |
| insights-loader (21/21) | new dtThemeAllCharts dependency in onload path — harness stubbed | harness rot |
| lab-detail-scorecard (232/232) | regressions consolidated into liQualitySection | redesign fallout |
| lab-insights-perf (63/63) | lir-* recommendations redesign; dynamic i18n composition | redesign fallout |
| notification-destination (87/87) | audit constants (PHI_ACTION_CASE_VIEW) replace literals | test rot (audit improved) |
| practice-2fa-enforcement (76/76) | CRLF vs \n in structural grep | test rot |
| marketing-followup-cadence (29/29) | **time-bomb**: fixed 2026-12-11 fixture date vs real-time annotate frame | test rot (latent design flaw) |
| admin-practices-consolidation (145/145) | "Largest cached/measured" label drift | test rot |
| dscore-scan-connector (107/107) | depended on ambient dev rows — now self-provisions | fixture hygiene |
| marketing-crm-import + phase2 (42+64) | fixed-name fixtures collided in parallel lanes — proven experimentally; now flock-serialized, green concurrently | concurrency design flaw |
| subscription-practice-access billing-disabled check | `$_ENV` manipulation invisible when the var is genuinely exported (app correctly reads getenv first) — putenv fix, verified both modes | test bug (CI-only) |
| scan-inbox-permission | hardcoded `127.0.0.1` PDO bypassing the config seam — could never reach CI scratch MySQL | test bug |

**Genuine product gaps (tests healthy — failures correct):**
- locale-parity — §2.3

**Environment-dependent (correct behavior, expected fail on Windows):**
- medit-archive-verify: asserts p7zip binary in the runtime image — passes
  in the CI/production container, correctly absent on the MAMP host.

**Concurrency-sensitive / fixture-dependent self-hosting cluster:**
- Collide on fixed self-hosted ports in parallel lanes (zombie accumulation
  mid-run); structural fix is port randomization or a serialization group
- Several additionally depend on ambient dev state: count-based assertions
  (`567 != 568` style) break as fixture rows accumulate in the dev DB, and
  practice-usage-report requires the pre-existing `e2e.test@dentatrak.com`
  fixture user — aborting with **exit code 0** when missing (a fails-open
  test-infrastructure defect: the abort path must exit non-zero; until
  repaired these suites must never enter any gate)
- Verified evidence: session-remember-timeout passes cleanly standalone;
  user-environment passes 18/18 standalone; practice-usage-report fails
  count assertions in polluted dev and aborts early against isolated DB
- None are in the critical gate. Repair pattern documented in TESTING.md:
  self-provisioned fixtures, dynamic ports, flock serialization.
- marketing-crm pair — FIXED via flock serialization (above)

**Design-intent ambiguity (needs product/owner confirmation):**
- analytics-design-language: asserts the pre-redesign unified design
  language and section ordering. The lab-insights redesign deliberately
  diverged (lir-* language). Requires a decision: re-unify (app work) or
  re-baseline the design contract (test rewrite with intent documented).

## 5. Remaining gaps (honest list)

1. ~~Four integration-family tests fail in CI~~ — **RESOLVED**: all four
   root-caused and fixed (hardcoded loopback PDO in scan-inbox — genuine
   test bug bypassing the config seam; synthetic ENCRYPTION_KEY +
   OPEN_DENTAL_DEVELOPER_KEY + BILLING_ENABLED=true in CI; putenv semantics
   in the billing-disabled check). Final build: 20/20 real tests green in
   the clean-room container.
2. **Browser lane (71 tests) not yet executed as a suite** — requires the
   MAMP site + playwright browsers; recommend a scheduled weekly run rather
   than per-build.
3. **self-hosting `php -S` cluster** (admin-practice*, pms-*-api,
   practice-usage-report, session/user-environment server tests) needs:
   dynamic or randomized ports, self-provisioned fixtures instead of the
   ambient `e2e.test@dentatrak.com` dev user and count-based assertions on
   shared tables, and the fails-open early-abort exit-code defect fixed.
   Not in the critical gate — and must stay out until reliable.
4. **Case workflow endpoint-level transitions** (drag-drop versioning,
   regression-event generation) are validated at the function layer only;
   the endpoints are top-level scripts requiring HTTP-level testing
   (browser lane territory).
4b. **User administration / invitation flow** (save-settings.php invite
   path) has no fast-lane behavioral coverage: the logic is endpoint-shaped
   top-level script code. Permissions/role helpers ARE covered behaviorally
   by tenant-isolation-test; the invite state machine is not. Recommend
   browser-lane coverage or extracting the invite state transitions into a
   testable function layer (small refactor, explicitly deferred as
   out-of-scope architectural work this phase).
5. **CI cycle time** — measured on the final proof build: test stage
   (schema provisioning + composer install + full critical suite) **50
   seconds**; total build wall time 3m35s with the ci-runner image cached.
   Cold-cache runs pay the one-time nodesource/extensions build (~5-7 min
   extra); publishing ci-runner to Artifact Registry would eliminate even
   that. The gate cost is trivially practical for routine development.
6. **Build context is 205MB** — gcloud uploads the working copy including
   local scratch. `.gcloudignore` covers the worst; a full audit of large
   non-runtime directories is worthwhile.
7. **locale-parity translation gap** — §2.3, needs product decision.
8. Coverage verified green this phase beyond the new suites: attachments
   (attachment-management — in gate — plus upload-failure-handling,
   download-zip streaming/memory/headers, session-download-lock,
   comment-images), comments/notifications (archived-case-comments,
   case-comments-mention, creator-notification, notification-destination),
   billing (admin-practices-subscription, billing-plan-features,
   plan-override + tx-safety, fabg-billing, subscription-practice-access —
   in gate). Still absent: notification *queue delivery* internals, billing
   webhook handling, PITR/backup automation (Phase 0 covers these as
   operational procedures).

## 6. Procedures

See **docs/TESTING.md** — lane meanings, isolated-database provisioning and
reset, CI gate mechanics, critical-suite membership rules, house style for
new tests, and the platform hazards (zombie php -S sweeps, MSYS job control,
timezone-unsafe comparisons, CRLF) with exact commands.

Quick reference:
```bash
# local fast lane against the isolated scratch database:
bash scripts/provision-test-database.sh
DB_NAME=dental_case_tracker_test node tests/run-tests.js

# exactly what CI enforces:
DB_NAME=dental_case_tracker_test node tests/run-tests.js --tests-file tests/critical-suite.txt --jobs 2 --timeout 90
```

## 7. Commits this phase

- `db4d931` test infrastructure + unified-identity lockout fix + CI gate
- `ad2741b` .gcloudignore: tests must upload (gate physically impossible otherwise)
- `1b5577c` CRLF normalization + first rot repairs + TESTING.md
- `2322a2f` composer-in-CI + further repairs
- (ci extensions) gd/zip parity with production
- `cf0fdbb` case-workflow tests + CI failure diagnostics + redesign repairs
