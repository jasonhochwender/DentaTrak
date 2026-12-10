# Product-Fact Checklist

Every factual claim in the legal package is either verified here against the
code/config or marked `[OWNER INPUT REQUIRED: ...]` in the document itself.
Verified on 2026-11-29 against the working tree.

## Verified facts (with location)

| Fact | Value used in documents | Where verified |
|---|---|---|
| Legal entity name | **DentaTrak LLC** | `api/marketing/MarketingFooter.php` (COPYRIGHT_HOLDER); asserted in brand-assets/marketing-eligibility tests |
| Mailing address | **PO Box 1, Tryon, NC 28782, United States** | `api/marketing/MarketingFooter.php` (ADDRESS_HTML/ADDRESS_TEXT) — the postal address rendered in every marketing footer; asserted in `tests/brand-assets-test.php` |
| Privacy contact | `privacy@dentatrak.com` | `partials/legal-privacy.php` |
| General/support contact | `support@dentatrak.com` | `partials/legal-terms.php`, support flows |
| Terms effective date | 2026-09-01 | `partials/legal-terms.php` |
| Privacy notice effective date | 2026-09-01 | `partials/legal-privacy.php` |
| Hosting region | Google Cloud Platform **us-east1** (Cloud Run + Cloud SQL + GCS) | `Dockerfile`, `cloudbuild.yaml`, deploy history (`dtk-app-prod` revisions, `dtk-sql-prod` instance) |
| Data collected | Account, practice, and dental case records incl. patient-related info and images | `partials/legal-privacy.php`; case schema (`cases_cache`, attachments via GCS) |
| Authentication | Google OAuth (auth-only) + email/password + TOTP 2FA | `login.php`, `api/auth-*` |
| Service providers named | Google Cloud/Workspace (hosting, Drive backup integration), Stripe (billing), Resend (transactional email), Gmail API (marketing outreach), Google Analytics, Microsoft Clarity, YouTube embed, jsdelivr CDN, OpenAI/Google Gemini ("Ask DentaTrak" help) | CSP in `api/security-headers.php`, `api/send-email.php`, `api/ask-dentatrak-help.php`, billing code |
| Export window | 30-day post-termination export | `partials/legal-terms.php`; export feature (`DATA_EXPORT_V2`) |
| Deletion | Account/practice deletion honored within 30 days of request; backups may persist beyond live deletion | `partials/legal-privacy.php`; retention-warning logic in `admin-practices.php` (`data_deletion_eligible_at`) |
| Acceptance evidence | `practices.baa_accepted/_at/_version/_accepted_by_user_id/_signer_name/_signer_title`; new `agreement_acceptances` table (per-document: id, version, language, HTML snapshot, consent flags, IP, UA, UTC timestamp) | `api/accept-baa.php`, `api/legal-docs.php::recordAgreementAcceptances`, `migrations/2026_11_29_agreement_acceptances.php` |
| Pricing | USD-only ($79/$199/$799/mo tiers; shown in USD on all markets) | `api/appConfig.php` display_prices, `index.php`, `formatCurrency(..., 'USD')` |
| Trial | 90-day trial terms unchanged | subscription/trial code paths |
| Integrations | Open Dental (production); DS Core/Primescan and Medit Link (sandbox/staging, allowlist-gated) | `api/integrations/*`, AGENTS.md |

## Unresolved owner inputs — `[OWNER INPUT REQUIRED]` fields in the docs

| Missing fact | Appears in | Why it blocks |
|---|---|---|
| Legal notice address (registered agent / mailing) | CA agreement "Notices", convenio-encargado "Notificaciones", privacy notices | Contracts require a notice address; only emails are verified |
| Designated privacy officer title/email to publish (P-39.1 s.3.1) | QC addendum §2, privacy notices | Law 25 requires publishing the responsible person's title + contact — `privacy@dentatrak.com` may suffice but owner must designate |
| Written incident-notification window (hours/days) | CA DPA §5, convenio-encargado §5, QC addendum §6 | Docs say "without undue delay" + placeholder; owner should commit a number |
| Subprocessor identification method (list vs. mechanism) | CA DPA §7, convenio-encargado §6 | Verified providers exist but no published list; owner must decide whether the annexed list is contractual |
| Breach-notification contact mailbox for practices | CA DPA §5, convenio §5 | Docs point to support@/privacy@; confirm which is contractual |
| Data-return format/timing beyond 30-day export | CA DPA §9, convenio §7 | Export exists; formal return format statement needs confirmation |
| Liability cap / indemnity posture for non-US agreements | CA agreement §10, contrato §9 | US terms cap at 12 months paid; confirm CA/MX may reuse |
| Governing law/venue for CA and MX contracts | CA agreement §12, contrato §11 | Drafts propose options with placeholders; owner/counsel must choose |
| French-translation review sign-off | All `*.fr.md` files (translation-status marker) | Draft translations — must be reviewed before Quebec launch |
