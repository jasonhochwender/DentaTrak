# Incident Report: Open Dental subscription auto-stop — Meng Dentistry PLLC

**Status:** resolved 2026-12-08
**Severity:** high (single-practice sync outage, ~4 days undetected)
**Scope:** one Open Dental connection (Meng Dentistry PLLC); no other
integration or practice affected.

## Timeline (all UTC unless noted)

| When | Event |
|---|---|
| 2026-11-22 | Cloud Armor `dtk-edge-armor` CRS enforcement enabled (evaluatePreconfiguredWaf at sensitivity 1) |
| 2026-12-01 | Production deploy `71ffd98` (geo routing; no integration-code changes) — the serving revision for the entire incident |
| 2026-12-04 19:22:26 | Cloud Armor rule 1380 (`php-v33-stable`, CRS `owasp-crs-v030301-id933210-php` "Variable Function Call Found") DENYed an OD webhook delivery. LabCase 10525's `Instructions` text contained adjacent parenthesized notation matching the rule — a false positive |
| 2026-12-04 20:35:13 | OD retried the delivery; second identical 403 DENY |
| 2026-12-04 13:35:13 MST | Open Dental auto-stopped the LabCase watch subscription (SubNum=1): `FailureReason: "Subscription Stopped Automatically: HTTP Response: Forbidden"` |
| 2026-12-04 – 12-08 | LabCaseDeleted watch (SubNum=2) kept delivering delete events, stamping `last_delivery_at` — integration UI continued to read "normal" |
| 2026-12-07 ~23:54–23:58 | Office staff manually created two cases in DentaTrak; one (case 3474) was a re-creation of OD LabCase 10526 |
| 2026-12-08 | Customer report received; root cause confirmed from LB `enforcedSecurityPolicy` logs + remote subscription state |

## Root cause

A legitimate free-text clinical `Instructions` field matched OWASP CRS
933210's variable-function-call regex (`(...)(...)`) at the edge WAF. Open
Dental treats consecutive HTTP 403 responses as delivery failures and
permanently stops the subscription. DentaTrak never saw the deliveries
(denied at the edge) and had no remote-subscription monitoring, so the
outage was invisible until the customer reported it.

## Customer impact

- ~4 days with no new/updated lab cases imported (Dec 4 13:35 MST – Dec 8).
- 10 upstream lab cases missed; 1 already-imported case had a stale field
  update. Staff manually re-created at least one case, producing a
  potential duplicate on recovery.

## Remediation performed (production, 2026-12-08)

1. **Cloud Armor** (see `docs/cloud-armor-monitoring.md` for the full
   change record): new rule 1375 evaluates `php-v33-stable` on
   `POST /api/integrations/open-dental-events.php` with only
   `owasp-crs-v030301-id933210-php` opted out; rule 1380 excludes that
   scoped path. All other protections intact.
2. **Subscription restore**: supported `PUT /subscriptions/1` clearing
   `DateTimeStop` → verified active remotely; callback URL/credentials
   preserved. OD's resend window then delivered all missed rows.
3. **Case recovery**: resend events imported 9 new cases; LabCase 10526
   was pre-linked to the manually-created case 3474 (identity verified:
   patient name + DOB + clinical details) preventing a duplicate; the
   stale 10525 record reconciled; upstream-deleted 10529/10534 were not
   recreated. One event (10531) hit a transient upstream HTTP 400 and
   imported after requeue.
4. **Data note**: the linked-case sync cleared a manually-entered
   appointment date on case 3474 (OD-owned field, upstream value absent)
   and overwrote the manually-entered provider name — reported to the
   customer; rollback snapshot retained locally.

## Why detection failed

- `subscriptionProjection` reported `status: 'active'` from the LOCAL
  `subscription.enabled` flag — remote `DateTimeStop`/`FailureReason` was
  never polled.
- `test_connection` verifies credentials only (`GET /clinics`), not sync
  health.
- `last_delivery_at` is connection-level — the healthy LabCaseDeleted
  watch masked the dead LabCase watch.
- No alert existed on Cloud Armor denials of webhook endpoints.

## Preventative measures implemented by this branch

- Periodic remote subscription verification (`IntegrationHealth`,
  15-minute interval, per-watch status).
- Truthful aggregate health model (healthy / degraded / stopped /
  unavailable / disconnected / disabled / unknown) replacing the
  local-flag projection in customer and admin surfaces.
- Proactive admin alerts (`integration_admin_alerts` + structured
  `[IntegrationAlert]` log markers) with dedup, cooldown, and recovery
  notifications.
- Authorized `repair_subscription` action (remote verify → supported PUT
  → re-verify; cooldown; no duplicate subs; callback preserved).
- Manual-case reconciliation holds (`integration_reconciliation_candidates`)
  so an outage-window manual case can never silently collide with a late
  import.
- Transient upstream HTTP 400s ("An unexpected error occurred" body)
  classified as retryable; all other 400s remain terminal.
- `cleared_nonempty` audit detail when sync clears a previously-set field.

## Remaining monitoring deficiencies (follow-ups)

- Cloud Logging alert policies for `[IntegrationAlert]` markers and edge
  WAF denials on `/api/integrations/*` are documented but must be
  provisioned manually (not IaC) — see `docs/cloud-armor-monitoring.md`.
- Cloud Armor policy is managed manually via gcloud, not version
  controlled — regression risk remains until exported to IaC.
- The OD events endpoint was notably ABSENT from the shared webhook path
  exclusion list used by rules 1300–1380 (stripe/medit/callback paths are
  all in it). That gap is what exposed it to 933210. Other webhook
  endpoints are already exempt; residual exposure assessment lives in
  `docs/cloud-armor-monitoring.md`.

## Housekeeping dispositions

- **Parked `failed` backfill-scan event** (conn 9, 2026-12-08 15:15:59,
  triggered by a manual backfill attempt that hit the transient OD 400):
  recommended disposition is **leave parked**. Recovery already completed
  via subscription resend, so a re-run would be a no-op scan; the failed
  row is a durable record that the scan failed. If a future backfill is
  actually needed, it can be requeued via the new admin
  `retry_failed_events` action — no manual SQL needed.
- **Local diagnostic artifacts** (`C:\tmp\od-probe*.php`,
  `od-compare.php`, `diff-3474.php`): plain scripts, no secrets embedded —
  retain under `C:\tmp` or delete; nothing in them is required for
  rollback.
- **`C:\tmp\case-3474-before.sql`** (before-state snapshot of case 3474 +
  activity): contains PHI-adjacent case data — retain for 30 days as the
  rollback artifact for mapping 1475, then delete. Do NOT commit or copy
  to shared storage.
- **`C:\tmp\dtk-edge-armor-backup-20261208.yaml`**: WAF rollback artifact —
  retain permanently alongside this report's IaC recommendation.
- **Cloud SQL proxy** on `127.0.0.1:3390`: investigation-only — stop the
  process once any follow-up queries are done; the `DTK_DB_*`/
  `DTK_ENCRYPTION_KEY`/`DTK_OD_DEV_KEY` env vars live only in that
  shell session.
