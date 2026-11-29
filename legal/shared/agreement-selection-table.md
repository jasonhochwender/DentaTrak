# US / Canada / Mexico — agreement-selection table

**Status:** DRAFT v0.9 (2026-11-29). Describes the implemented selection logic
plus what is stored as evidence for each acceptance.

## Which document is shown

| Practice country | Region / language | Document(s) shown | How it is selected |
|---|---|---|---|
| US | any state, any locale | Existing inline **HIPAA Business Associate Agreement** (`us_baa` v1.0-2026-08-07) + existing "authorized to bind" checkbox | Built-in; unchanged. Shown only when confirmed country = US |
| CA | All provinces/territories **except Québec** (any preferred language) | `ca_saas_customer_agreement` + `ca_data_processing_addendum` + `ca_privacy_notice` — English versions; French versions when practice locale = fr-CA **and** the French package is enabled | `AGREEMENT_CA_ID / _VERSION / _PARTIAL` env config → `partials/agreements/ca-package.php` |
| CA | **Québec** | Early-access/demo panel — NOT a contract | Requires `AGREEMENT_CA_QC_*` env config **and** finalized French package (`ca-package-fr.php`). Until both exist, QC shows early access: no agreement is presented and the practice cannot be enrolled. See launch matrix |
| MX | any state, any locale | `mx_contrato_servicio` + `mx_convenio_encargado` + `mx_aviso_privacidad` — Spanish versions | `AGREEMENT_MX_ID / _VERSION / _PARTIAL` env config → `partials/agreements/mx-package.php` |
| Any other country | — | Early-access/demo panel | No agreement is configured; the practice can request early access or create a demo practice with sample data |

Country detection order: `?country=` URL parameter (campaign link) → Google LB
geo header `X-Client-Geo-Location` ({client_region} custom request header,
estimate only) → form default. The person always confirms or changes country in
the form before submitting — no detection result is ever trusted silently.

## Who accepts

- The individual creating the practice workspace (account owner) or a member
  with authority, in all cases by affirming they are **authorized to bind** the
  practice (signer name + signer title recorded).
- For Québec, the form additionally collects the practice's designated
  **person in charge of the protection of personal information** (name, title,
  email) for the s.18.3 notification clause.
- For Mexico, the signer additionally declares that the practice holds the
  patient consents required by art. 8 LFPDP for sensitive data (checkbox 3).

## What is stored as evidence

Existing fields (all paths, unchanged):

- `practices.baa_accepted`, `practices.baa_accepted_at` (UTC timestamp),
  `practices.baa_version`, `practices.baa_accepted_by_user_id`,
  `practices.baa_signer_name`, `practices.baa_signer_title`
- `practices.agreement_type` (e.g. `us_baa`, `ca_saas_package`, `mx_paquete`)
- `practices.country_code`, `state_province`, `postal_code`, `timezone`,
  `default_locale`
- `users.terms_accepted_at`

New evidence table `agreement_acceptances` (migration
`2026_12_05_agreement_acceptances`), one row per accepted document:

- `practice_id`, `user_id` (accepting user), `country_code`, `region`
- `agreement_id` (package id), `document_id` (per-document id),
  `document_version`, `document_language`
- `signer_name`, `signer_title`, `consent_flags` (JSON: privacy acknowledgment,
  sensitive-data declaration, Quebec language choice, QC privacy-officer
  details)
- `accepted_at` (UTC), `ip_address`, `user_agent`
- `document_snapshot` — the rendered HTML of the exact text shown and accepted

Retrieval: Dev Tools → Practice detail → Compliance tab shows the acceptance
record list (`api/admin-practices.php?action=agreement_acceptances`).

## What is never allowed

- A CA or MX practice is never shown the US BAA as its governing agreement and
  can never be enrolled under it (`api/accept-baa.php` resolves the agreement
  server-side from the confirmed country; mismatched `agreementId` is rejected).
- An unconfigured country never silently receives an agreement; the
  early-access/demo path is the only outcome.
- A Québec practice is never offered the English package while the French
  package is unconfigured.
