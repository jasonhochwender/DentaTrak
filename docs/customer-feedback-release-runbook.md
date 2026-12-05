# Customer Feedback Framework — Release Runbook

Status: functionally complete, local validation passed, NOT deployed.
All commands assume the `feature/customer-feedback` branch.

## 1. Git

- Worktree: `C:\MAMP\htdocs\DentaTrak-feedback`
- Branch: `feature/customer-feedback` (base `main` @ `71ffd98`)
- Commits: `cfc9c3c` (Phase 1) → `966224a` (Phase 1 hardening + Phase 2) → `b9fa7ad` (Phase 3) + hardening commit
- No pushes, merges or releases performed. Merge requires explicit approval.

## 2. Shared-file merge considerations

| File | Change | Conflict risk |
|---|---|---|
| `index.php` | flag var + one `include` before final-CTA | low — small hunk |
| `main.php` | one `survey-banner.php` include | low |
| `api/feature-flags.php` | one array entry `LANDING_SHOW_TESTIMONIALS` | trivial |
| `admin-layout.php` | nav section `feedback` | low |
| `locales/*.json` (11 files) | additive `survey.*` + `marketing.testimonials.*` keys | additive-only merges |
| `AGENTS.md` | documentation block | trivial |

The pending pricing branch (`feature/2027-pricing-update` @ `8c2f875`) does not touch these areas except `locales/` and `index.php` where the pricing copy lives — merge order should favor reviewing `index.php` hunks manually but they are far apart (pricing edits vs. pre-final-CTA include).

## 3. Database migration sequence (additive, idempotent)

Run in order against the application database:

```bash
php migrations/2026_12_04_customer_feedback.php
php migrations/2026_12_05_customer_feedback_p2.php
php migrations/2026_12_06_customer_feedback_p3.php
```

All migrations require `api/bootstrap.php` first (loads `.env`). Safe to re-run — they check existing tables/columns before applying. 12 tables total; **no existing tables or columns are modified**.

## 4. Required environment variables

| Var | Required | Purpose |
|---|---|---|
| `CUSTOMER_FEEDBACK` | yes | `true` to enable; `false`/unset = entire subsystem inert (non-destructive kill switch) |
| `SURVEY_TOKEN_KEY` | **yes in production** | AES-256-GCM key for `token_enc`. **Production refuses to derive a fallback** — delivery aborts with `SURVEY_TOKEN_KEY missing` if unset. Dev-only derivation exists for local fixtures |
| `LANDING_SHOW_TESTIMONIALS` | no (default false) | public testimonial section; also requires `CUSTOMER_FEEDBACK` |
| `QUEUE_WORKER_TOKEN` | existing | `X-Queue-Worker-Token` auth for the delivery endpoint |
| `DENTATRAK_TEST_RECORD_EMAILS` | dev only | captures emails to `testResults/` instead of sending |
| `EMAIL_OUTBOUND_DISABLED` | honored | outbound safety switch |

## 5. Secret Manager

- `dtk-prod-survey-token-key` (suggested name): random 32+ byte secret → `SURVEY_TOKEN_KEY` env.
- **Key rotation procedure**: rotating `SURVEY_TOKEN_KEY` makes existing `survey_invitations.token_enc` undecryptable — already-delivered invitation links still validate via `token_hash` and keep working, but reminder sends lose the stable-link reuse and would re-issue a new link. Procedure: deploy new key as `SURVEY_TOKEN_KEY`; optionally backfill `token_enc` for pending invites (needs the old key); no plaintext tokens are ever stored so hashes are unaffected. Never log or commit the key; never reuse it for other purposes.
- Encryption: AES-256-GCM, 12-byte random IV + 16-byte GCM tag prepended, base64 payload. Authenticated: tampered ciphertext fails `openssl_decrypt` → treated as absent → minted anew.

## 6. Logging / load balancer (REQUIRED before enabling)

GCP HTTPS load balancer and Cloud Run request logs record `httpRequest.requestUrl` **including the query string**, which would capture `?t=` tokens on the first click. Before enabling `CUSTOMER_FEEDBACK` in any external environment:

1. Add Cloud Logging exclusion filters (project sink `_Default` or the LB log sink):
   - `httpRequest.requestUrl:"/survey.php"` → excluded (or narrower `:"/survey.php?t="`)
   - `httpRequest.requestUrl:"/testimonial-review.php"` → excluded
2. If a CDN/WAF log pipeline exists (e.g. Cloud Armor request logging, third-party analytics), apply the same exclusion; verify no analytics JS runs on those pages (none does).
3. Verify: send a test invite to an internal account, click the link, confirm no `?t=` value appears in Cloud Logging.
4. Local reference implementation: `C:\MAMP\conf\apache\httpd.conf` LogFormats use `%m %U %H` (query strings excluded) — verified post-restart: `GET /survey.php` logs with no `?t=`; historical token lines scrubbed.
5. Defense in depth already in code: token-exchange redirects `?t=` → encrypted HttpOnly cookie (`dt_svy`, SameSite=Lax, Secure on HTTPS, session-scoped, cleared on submit/decision) → clean URL; pages send `no-store`/`noindex`/`no-referrer`.

**Do not enable `CUSTOMER_FEEDBACK` in staging/production until step 3 verification passes.** Mail-client link prefetch is safe: GET only marks `opened` (informational) and performs the exchange; eligibility is consumed only by a POST submission, which prefetchers never perform.

## 7. Cloud Scheduler

Provision AFTER logging exclusions verified:

```
POST https://<host>/api/survey-delivery-worker.php
Header: X-Queue-Worker-Token: <QUEUE_WORKER_TOKEN>
Schedule: */5 * * * * (recommended; per-minute also safe)
```

Concurrency: `GET_LOCK('dt_survey_delivery')` prevents overlap; each invite is claimed by an atomic `pending→sent` UPDATE — retries and overlapping invocations cannot duplicate sends. Failed sends mark `bounced` (or revert to `pending` when no deliverable channel); reminders cap at `max_reminders`.

## 8. Staging validation checklist

- [ ] Migrations applied, `information_schema` shows 12 `survey_%` tables
- [ ] `SURVEY_TOKEN_KEY` present; worker dry-run reports no `SURVEY_TOKEN_KEY missing` error
- [ ] Logging exclusions verified with a test invite click
- [ ] `CUSTOMER_FEEDBACK=false` → survey.php unavailable, no banner, worker no-ops
- [ ] Admin tabs all render (Overview, Surveys, Campaigns, Responses, Testimonials, Marketing, Settings)
- [ ] Email capture/stubbed outbound confirmed — zero real sends
- [ ] FABG campaign still `draft`

## 9. Production deployment checklist

- [ ] Branch merged and deployed
- [ ] 3 migrations run
- [ ] Env: `SURVEY_TOKEN_KEY` (Secret Manager), `CUSTOMER_FEEDBACK=false` initially
- [ ] Scheduler job provisioned (calls worker; worker is a no-op while flag off)
- [ ] Logging exclusions live + verified
- [ ] Rollback plan below confirmed

## 10. Feature activation sequence

1. Deploy code (flags OFF) → migrations → verify inert.
2. Infra prerequisites (§6, §7) validated.
3. `CUSTOMER_FEEDBACK=true` → monitor `survey_audit_log`, error logs.
4. Create/activate a small internal campaign first (test invites to admin).
5. FABG campaign per §11.
6. `LANDING_SHOW_TESTIMONIALS=true` only after ≥1 testimonial reaches `published` with active consent.

## 11. FABG campaign activation checklist

Campaign `FABG - 90-Day Trial Feedback` (draft; invite −20d, reminder −8d, max 1):

- [ ] Audience preview reviewed (eligible count + exclusions match expectation)
- [ ] Test invite sent to admin and survey completed end-to-end
- [ ] `broad_confirm` acknowledgement recorded at activation
- [ ] Activation timestamp vs. trial cohort dates sanity-checked
- [ ] Reminder + completion + opt-out verified on test invitation

## 12. Monitoring

- `survey_audit_log` — all admin actions, consent, redaction, approval events
- `survey_invitations` funnel: `sent`/`bounced`/`completed`/`expired` rates
- Worker runs: send/reminder counts, `errors[]` (incl. missing key)
- Cloud Logging exclusion coverage for token paths
- Opt-out volume and follow-up queue depth

## 13. Non-destructive rollback

1. `CUSTOMER_FEEDBACK=false` — halts worker, banner, admin page, token-gated pages. **All data preserved.**
2. `LANDING_SHOW_TESTIMONIALS=false` — hides public section.
3. Pause/cancel active campaigns via admin (or `UPDATE survey_campaigns SET status='paused'`).
4. Destructive table drops are a SEPARATE, explicitly authorized operation — never part of rollback.

## 14. Data retention recommendations (configurable, NOT implemented)

Proposed defaults — implement as a scheduled cleanup worker only after explicit approval:

| Data | Default |
|---|---|
| Structured survey responses | 36 months |
| Raw free-text responses (`survey_answers.value_text`) | 24 months (then NULL the text, keep row) |
| Expired invitation token material (`token_hash`, `token_enc`) | purge 90 days after `expires_at` |
| Delivery history (`survey_invitations` rows) | 24 months |
| Test responses (`is_test=1`) | 30 days |
| De-identified aggregate stats (`survey_marketing_stats` computed values) | indefinite |
| Testimonial consent/approval history, opt-outs, audit log | per applicable business/privacy/legal requirements |

All retention processing must remain opt-in and logged; nothing is automated yet.
