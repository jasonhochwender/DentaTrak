# Phase 1 Closure Report — regression testing & deployment quality gates

**Date:** 2026-12-20
**Status:** CLOSED — both deployment paths validated end-to-end

## 1. Both deployment paths validated

### Blocking path (failing tests prevent deployment) — PROVEN

Seven consecutive builds carrying a deliberately failing test
(never committed, injected locally) all halted at the test stage; no
deployment step ever started. The clean proof build `ed5560c6`:

```
lane fast: 20 passed, 1 failed, 0 timed out (of 21)
  FAIL    tests/deliberate-gate-test.php    (0.0s)
BUILD FAILURE: build step 2 "ci-runner" failed
```

All 20 real tests green; the injected failure was the sole cause of the
block. Zero confounds.

### Green path (passing tests permit deployment) — PROVEN IN PRODUCTION

Build `fa4fa182` (2026-12-20 22:15–22:27 UTC), the first end-to-end
production deployment through the gate:

| Stage | Result |
|---|---|
| ci-runner image build | SUCCESS |
| scratch MySQL 8.4 provisioning | SUCCESS |
| **critical suite 20/20 PASS** | **SUCCESS — gate green** |
| application image build + push | SUCCESS |
| candidate deploy (staging) | SUCCESS — dtk-app-candidate-00117-6nz |
| verify-staged through load balancer | SUCCESS |
| **authenticated smoke (login → main.php → permissions → logout)** | **SUCCESS** |
| promotion + traffic shift | SUCCESS |
| production serving | **dtk-app-prod-01053-bdq, 100% traffic, created by this build** |
| post-deploy error scan | zero errors in production logs |

**The account-lockout security fix is live in production.** The fix was
validated behaviorally in the gate itself (unified-identity-test — 36
checks including lockout engagement/expiry — passed in the clean-room CI
container), and the deployed revision was built from the commit containing
it. Public health check post-deploy: dentatrak.com 200 in 0.43s.

Total wall time 12 minutes; test stage ~50 seconds.

## 2. Server/browser test infrastructure repaired

**Port collisions — eliminated structurally.** 13 self-hosting tests
converted from hardcoded ports / racy fixed-range scans to OS-assigned
allocation (`tests/test-server-helper.php: allocateTestPort()`). Zombies
can no longer collide with future runs regardless of cleanup. Verified:
previously-colliding suites green running concurrently (user-environment
18/18 + csrf-and-auth 80/80), pms-outbound-enable 32/32.

**Fixture isolation — self-provisioning.** `createLoginFixtureUser()`
creates a uniquely-suffixed login-capable user per run with shutdown
cleanup, replacing the ambient `e2e.test@dentatrak.com` /
`e2e_test_browser2` dependency. practice-usage-report 42/42 and
admin-practice-scope 19/19 with self-provisioned credentials. Other
suites in the cluster already self-provisioned via registration.

**Fail-open exits — closed.** PHP `die()` with a string exits 0, hiding
failures from any runner. 17 abort paths across the cluster converted to
`testFatal()` (print + exit 1), including the practice-usage-report
missing-fixture abort that would have passed a gate vacuously.

**Runner/orchestrator sweep conflict — fixed.** The zombie sweep killed
the weekly orchestrator's own isolation server mid-lane (29/29
ECONNREFUSED on first validation). `DT_SKIP_SERVER_SWEEP=1` opt-out;
validated zero connection failures afterward.

**Browser lane BASE_URL redirection.** 82 suites with a hardcoded
localhost const now honor `BASE_URL` (zero default-behavior change).

## 3. Weekly automated browser regression — configured

`scripts/run-browser-lane-isolated.sh` — fully isolated: scratch database
reset from baseline+migrations, dedicated `php -S` instance with
`DB_NAME` pointed at scratch, per-run synthetic shared credentials seeded
through test-helpers, lane executed serially (shared-account house rule),
everything torn down by EXIT trap. No production, no dev database, no
MAMP dependency, no real credentials possible.

**Windows task `DentaTrakBrowserRegressionWeekly` registered** — Sundays
03:00, next run 2026-12-27, status Ready. Results in
`tests/.results/browser-weekly/`. Re-register on other machines with
`scripts/register-weekly-browser-task.ps1`.

**Honest limitation**: the lane's per-test pass rate is currently limited
by content rot in individual suites (selector/marker drift such as
`#kanbanBoard.loaded`, hardcoded credential expectations in some suites)
— distinct from the infrastructure, which is validated end-to-end
(zero connection failures; UI login succeeds through isolation; one suite
fully passing on first validation). Per-test content repair is a separate
work item; the weekly run measures it week over week and every repaired
test becomes a permanent regression guard.

## 4. Deferred items documented (assertions intact)

`docs/2026-12-20-deferred-work-items.md`: localization completeness
(1,850 missing translations — needs budget/product decision) and
analytics design-language consistency (needs design-owner decision).
Both tests keep failing honestly in the fast lane; neither is in the gate;
neither assertion was weakened.

## 5. Secondary findings recorded

- pms-outbound-enable/pms-events-poc depend on the `OPEN_DENTAL_BASE_URL`
  env seam in OpenDentalAdapter (exists, functional); dual-server suites
  are load-sensitive in parallel lanes — serial execution is their correct
  mode.
- pms-events-poc passes 397/397 against the isolated database; dev-DB
  pollution blocks it there — evidence for the isolated-database mandate.
- ~150 stale tagged Cloud Run revisions (0% traffic staging tags) have
  accumulated on dtk-app-prod — cosmetic hygiene, worth a cleanup pass.
- Demo-request-spam needs the 120s lane timeout; rate-limit bursting is
  slow by design.

## 6. Final state of mandate items

| Requirement | State |
|---|---|
| Inventory + execute existing suites | done — 351 triaged, lanes classified automatically |
| Correct existing failures; distinguish behavioral vs grep | done — 17+ repaired without weakening; taxonomy documented |
| Critical workflow coverage | done — 153 new behavioral checks across auth/reset/2FA/tenant/workflow + verified-green pre-existing coverage in all mandated areas |
| CI integration preventing bad deploys | done — proven both directions in production pipeline |
| Isolated test DBs, synthetic data, mocked externals | done — scratch provisioning + per-run fixtures + transport mocks; CI has no real credentials structurally |
| Preserve smoke tests, supplement post-deploy verification | done — untouched, both passed in the green deployment |
| Deliberately-failing-test proof | done — 7 builds, clean proof ed5560c6 |
| Practical execution times | done — gate +50s; full build 12min; fast lane ~20min local |
| No major refactoring / no weakened assertions / no production data | honored throughout |
| Before/after matrix, pipeline results, gaps, procedures | docs/2026-12-20-phase1-regression-testing-report.md + docs/TESTING.md + this report |

## 7. Remaining open items (none blocking)

1. Per-test browser content rot repair (tracked weekly by the automated run)
2. locale-parity + analytics-design product decisions (deferred doc)
3. Self-hosting cluster fixture upgrades for count-based assertions
   (isolated-database migration of dev-dependent suites)
4. Invite-flow behavioral coverage (needs small function-layer extraction
   or browser-lane coverage once content rot is repaired)
5. ci-runner image publication to Artifact Registry (optional cold-cache
   speedup ~5min)
6. Cloud Run stale revision tag cleanup (cosmetic)
