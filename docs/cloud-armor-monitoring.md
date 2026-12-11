# Cloud Armor monitoring & incident change record

Scope: global policy `dtk-edge-armor` (project `dtk-prod-core`), protecting
`dentatrak.com` behind the external HTTPS load balancer.

## 1. Production change made during the Dec 2026 incident (for the record)

**Problem:** rule priority **1380** (`php-v33-stable`, sensitivity 1) DENYed
two legitimate Open Dental webhook deliveries to
`POST /api/integrations/open-dental-events.php` via CRS rule
`owasp-crs-v030301-id933210-php` ("Variable Function Call Found"). Dental
lab `Instructions` text containing adjacent parenthesized notation
(`(...)​(...)`) is a known false-positive shape for that rule. Open Dental
auto-stopped the subscription after consecutive 403s.

**Change applied (2026-12-08), mirroring the existing 1355/1360 carve-out
pattern:**

- **New rule 1375** — action `deny(403)`:

  ```
  request.path == '/api/integrations/open-dental-events.php'
    && request.method == 'POST'
    && evaluatePreconfiguredWaf('php-v33-stable',
         {'sensitivity': 1,
          'opt_out_rule_ids': ['owasp-crs-v030301-id933210-php']})
  ```

  The endpoint still receives the FULL PHP-injection ruleset — only the
  single false-positive-prone rule is opted out.

- **Rule 1380 amended** — added to its exclusion clause:

  ```
  && !(request.path == '/api/integrations/open-dental-events.php'
       && request.method == 'POST')
  ```

  so POSTs to that path are governed by 1375, not the global eval. GETs and
  every other path retain unchanged protection.

**Preserved:** all other rulesets (sqli/xss/lfi/rfi/protocolattack/
methodenforcement/scanner/rate-limits) and all other paths untouched. The
PHP ruleset is NOT disabled globally; no other endpoint gained an opt-out.

**Rollback:**

```bash
# Full rollback (from pre-change export):
gcloud compute security-policies import \
  --file-name dtk-edge-armor-backup-20261208.yaml \
  --security-policy dtk-edge-armor

# Surgical rollback:
gcloud compute security-policies rules delete 1375 \
  --security-policy dtk-edge-armor
gcloud compute security-policies rules update 1380 \
  --security-policy dtk-edge-armor \
  --expression "<original expression from the backup file>"
```

## 2. Cloud Logging alert policies (manual setup required)

These are NOT provisioned by code — create them once in Cloud Monitoring
(Logs-based metrics + alerting policies, or log-alert conditions).
Every policy below routes to the notification channel
**`dtk-integrations-alerts`** → email `support@dentatrak.com` (the
`SUPPORT_EMAIL` env value — already the monitored support inbox). The
`integration_admin_alerts` table remains the in-app system of record;
log alerts are the paging layer on top.

Auto-close: enable with a reasonable window (e.g. 7 days) so recovered
conditions clear themselves. `incident` naming below is a suggestion;
group all eight under a "Integration Reliability" policy set.

### 2a. WAF denial on integration webhook endpoints

Filter (load-balancer request log):

```
resource.type="http_load_balancer"
jsonPayload.enforcedSecurityPolicy.outcome="DENY"
httpRequest.requestUrl=~"/api/(integrations/.*|medit-webhook.php|stripe-webhook.php)"
```

Condition: count > 0 over a 5-minute alignment window. A single denial on
any push-style webhook path is already noteworthy — legitimate provider
deliveries must never be denied. The regex covers the three raw-body
receivers: Open Dental events (`/api/integrations/*`), Medit case events
(`/api/medit-webhook.php`), and Stripe billing events
(`/api/stripe-webhook.php`). OAuth callbacks (dscore/medit/google) are
browser GET redirects, not push deliveries, and are intentionally out of
scope.

Dedup note: one policy → one incident per firing window regardless of
denial count; the log entries carry the matched rule for triage. No PHI
— LB logs carry URL/status/rule ids only.

### 2b. Remotely stopped subscription

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationAlert\] type=subscription_stopped"
```

Condition: count > 0 over 15 minutes (one health pass is enough — the
marker only emits on state transitions, never repeats while unchanged).

### 2c. Repeated health-check failures

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationAlert\] type=health_check_failing"
```

The app raises this only after `UNAVAILABLE_THRESHOLD` (3) consecutive
failures, so a single marker means a sustained (~45 min) outage —
condition: count > 0 over 15 minutes.

### 2d. Repeated event-processing failures

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationAlert\] type=event_processing_failing"
```

Raised only after `EVENT_FAILURE_THRESHOLD` (3) failures inside a 60-min
window; auto-resolves on recovery. Condition: count > 0 over 15 minutes.
(Per-event diagnostics are the `[IntegrationEvents] ... outcome=failed`
lines — useful for triage, too noisy to alert on directly.)

### 2e. Unresolved reconciliation candidates

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationAlert\] type=reconciliation_pending"
```

The app re-emits this marker at most once per 6 h while candidates stay
pending (dedup cooldown) and escalates severity to `warning` after 48 h.
Condition: count > 0 over 6 hours — fires on open and on each reminder;
resolves when the last candidate is actioned (`resolution=resolved`
marker, not matched by this filter).

### 2f. Integration authorization expiring

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationAlert\] type=auth_expiring"
```

Raised when a token-based integration's refresh credential is inside the
actionable window — either proactive rotation is failing (severity
escalates `warning`→`critical` inside 24 h of expiry) or the stored
metadata shows an expiring credential on a healthy connection. Condition:
count > 0 over 15 minutes. Live policy:
`integration-auth-expiring` (`alertPolicies/6151778776172130827`).

### 2g. Integration requires re-authorization

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationAlert\] type=auth_reconnect_required"
```

Critical — the stored credentials were rejected and the connection
cannot recover on its own; a practice admin must re-authorize. Condition:
count > 0 over 15 minutes. Live policy:
`integration-auth-reconnect-required` (`alertPolicies/13162869608896541164`).

### 2h. Integration connection error

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationAlert\] type=connection_error"
```

Warning — a token-based integration (Medit/DS Core) is in an `error`
state per its stored connection metadata (monitoring is metadata-only —
it never calls the provider or touches case data). Condition: count > 0
over 15 minutes. Live policy:
`integration-connection-error` (`alertPolicies/14729937688478108812`).

### 2i. Alert-fatigue controls (already in code — verify, don't duplicate)

- Dedup key `(connection_id, alert_type)`: repeat firings update one row
  and emit at most one marker per `LOG_COOLDOWN_SECONDS` (6 h).
- Recovery notifications (`subscription_recovered`, `resolution=resolved`)
  are single-shot state transitions — do not alert on them.
- Markers carry `type`, `severity`, `conn`, `practice`,
  `practice_name`, `provider`, `category`, `consecutive`, `duration_s`,
  `title` — no PHI, credentials, callback tokens, or patient identifiers
  in any payload (asserted in `tests/integration-alerts-reconcile-test.php`).

### 2i-b. Internal/test connection notification channel

Connections designated internal/test get
`config_json.notifications.channel = "internal"` — set in Practice
Administration → Subscription tab → "Ops notification channel" (writes
`admin_audit_log`), or via the super-user action
`admin-practices.php?action=set_integration_notification_channel`. Such
connections emit `[IntegrationSuppressedAlert]` instead of
`[IntegrationAlert]` — a tag sharing NO contiguous substring with
`IntegrationAlert`, so neither the exact-match filters above nor a
substring filter on `IntegrationAlert` can ever match it; no external
e-mail fires — while the `integration_admin_alerts` rows, dedup, and
history are identical. No practice IDs are hardcoded; the flag lives on
the connection row and any connection can be moved between channels.
Severity on the row stays meaningful (check-failing on a customer
connection is `critical`).

**Isolation check:** suppression is per-connection inside `emitMarker` —
an internal channel can never affect another connection's tag, and a
customer (external-channel) connection always emits the alertable tag.

### 2k. Deletion-reconciliation failures (recommended policy — not yet provisioned)

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationAlert\] type=deletion_reconcile_failing"
```

Raised when the daily sweep (`OD_DELETE_RECONCILE`) aborts: transient
upstream errors (`network|auth|rate_limited|...`), the positive-control
check failing (`no_positive_control` — reads broken, 404s untrusted), or
an unexpectedly large missing set (`mass_missing` — needs human review).
Auto-resolves on the next clean pass. Confirmed deletions emit
`deletion_reconcile_confirmed` as resolved info rows — operational
history, not alert-worthy. Provision only after `OD_DELETE_RECONCILE`
is enabled.

### 2l. Recovery reliability alerts (recommended policies — provision with the remediation rollout)

Automatic recovery exhaustion:

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationAlert\] type=automatic_recovery_exhausted"
```

Raised when transient event failures reach the bounded automatic-recovery
limit and need an authorized retry after the upstream cause is fixed.
Auto-resolves when no exhausted transient failures remain.

Historical import failure:

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationAlert\] type=historical_import_failed"
```

Raised when a preview scan fails permanently, hits the explicit resource
ceiling, or a confirmed import finishes with terminal event failures. A
subsequent complete preview/import resolves it. The import is never
represented as successful while terminal failures remain.

Incremental creation-discovery interruption:

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationAlert\] type=case_discovery_failing"
```

Raised after repeated interruption of the durable post-activation
discovery scan; the scan backs off and resumes automatically. Resolves on
the next completed scan. Discovery never scans pre-activation rows into
automatic import eligibility.

Field-ownership conflicts:

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationAlert\] type=field_conflicts_pending"
```

Raised while provider-owned upstream fields diverge from intentional local
edits. Local values are preserved; the alert is a review signal, not a
sync failure. Resolves when no open conflicts remain.

Patient/provider identity ambiguity:

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationAlert\] type=patient_identity_ambiguity"
```

Raised when outbound creation cannot determine a unique upstream identity
and must fail closed to explicit review. Markers include connection,
practice, provider and category metadata only — never patient names,
patient numbers, case notes or other PHI.

All five use the existing `(connection_id, alert_type)` dedup row and the
six-hour marker cooldown. They route to the same
`dtk-integrations-alerts` notification channel (`support@dentatrak.com`);
internal/test connections remain suppressed through
`[IntegrationSuppressedAlert]`.

### 2j. Worker budget check (verified)

Health polling runs inside the per-minute worker AFTER the event drain
(`IntegrationEvents::processDue` first, `IntegrationHealth::processDue`
interval-gated at 15 min and `GET_LOCK`ed per connection). Queued events
therefore wait ≤ one scheduler tick regardless of health-check duration;
health work only ever occupies otherwise-idle worker time.

Deletion reconciliation runs last in the same worker tick (after inbound,
outbound and health work). Two bounds keep it from delaying anything:
`OD_DELETE_RECONCILE_TIME_BUDGET` (90 s per connection pass, cursor
carries the rest) and `OD_DELETE_RECONCILE_GLOBAL_BUDGET` (240 s across
all connections per invocation — later connections defer to the next
tick). Requests are paced at `OD_DELETE_RECONCILE_DELAY_MS` (1.1 s),
well under the ApiReadAll ~1 req/5 s guidance, so a large customer base
spreads its ~1-GET-per-mapped-case-per-day cost across ticks.

## 3. Other webhook endpoints — false-positive exposure review

Machine-to-machine POST endpoints that accept provider-generated free text
are exposed to the same class of CRS false positives (the provider controls
payload content; free text can match injection signatures):

| Endpoint | Provider content | Current carve-outs | Assessment |
|---|---|---|---|
| `POST /api/integrations/open-dental-events.php` | OD lab rows incl. `Instructions` | 933210 opt-out (rules 1375/1380) | Fixed for the observed rule; other CRS rules could still false-positive on clinical text |
| `POST /api/medit-webhook.php` | Medit case JSON (HMAC-signed) | path excluded from 1355/1360/1380 chain? — verify: it IS in the general path exclusion list of rules 1300–1380 | Already exempt from those rulesets via the existing exclusion list; residual exposure is low |
| `POST /api/stripe-webhook.php` | Stripe event JSON | in exclusion list | Same — exempt |
| `POST /api/*-callback.php` | OAuth callbacks (GET params only) | in exclusion list | Low risk |

Recommendation: keep the opt-out NARROW (rule-id + path + method scoped).
Do NOT add the medit webhook or other paths to 933210 exclusions
preemptively without an observed false positive — the general webhook path
exclusions already cover those endpoints for the php ruleset; the OD
endpoint's exemption was deliberately NOT extended to other paths.
Re-evaluate if Medit moves out of staging or a denial is observed.

## 4. Configuration management recommendation

The `dtk-edge-armor` policy is currently **manual** (`gcloud compute
security-policies`), not infrastructure-as-code. The Dec 2026 outage was a
rule-config regression that no deploy pipeline could catch or revert.

**Recommendation (for approval, not implemented in this branch):**

- Export the policy to Terraform (`google_compute_security_policy` +
  `google_compute_security_policy_rule`) and manage changes by review, OR
- Commit a versioned YAML export (`gcloud compute security-policies
  export --file-name policy.yaml`) into the repo, refreshed by a CI step
  that diffs the live policy against the committed file and fails on
  drift.

Either approach would have made the 933210 false-positive risk visible at
review time and provided a single-command rollback. Rollback for the Dec
2026 change is documented above and the pre-change export is retained.
