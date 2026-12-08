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

## 2. Recommended Cloud Logging alert policies (manual setup required)

These are NOT provisioned by code — create them once in Cloud Monitoring.

### 2a. Edge denial on integration webhooks

Log filter (log `requests`, type `http_load_balancer`):

```
resource.type="http_load_balancer"
jsonPayload.enforcedSecurityPolicy.outcome="DENY"
httpRequest.requestUrl=~"/api/(integrations|medit-webhook|stripe-webhook|dscore-callback|medit-callback|google-drive-callback|google-auth-callback)\.php"
```

Recommended: alert if count > 0 over 5 minutes. A single denial on these
paths is already noteworthy — legitimate deliveries should never be denied.

### 2b. Application-level integration alerts

Filter:

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationAlert\]"
severity>=ERROR
```

The `IntegrationAlerts` service emits exactly one structured marker per
alert open/dedup-window/resolve. To split severities, match
`severity=critical` / `severity=warning` inside the marker text.

### 2c. Event-worker failures

```
resource.type="cloud_run_revision"
textPayload=~"\[IntegrationEvents\] .* outcome=failed"
```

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
