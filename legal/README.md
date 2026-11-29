# DentaTrak international agreement package (DRAFT — pending owner review)

Status: **DRAFT v0.9 (2026-11-29)**. These documents are complete drafts prepared
for owner and counsel review. They are NOT legal advice, have NOT been reviewed
by a lawyer, and MUST NOT be published or presented for acceptance until every
`[OWNER INPUT REQUIRED: …]` field is resolved and counsel approves final text.

## Layout

- `ca/` — Canada package, English (`*.en.md`) and French (`*.fr.md`) versions.
  The French versions are working drafts that still require review by a
  qualified French legal translator / Quebec counsel before any Quebec launch.
- `mx/` — Mexico package, Spanish (`*.es.md`).
- `shared/` — signup disclosure + checkbox text and the US/CA/MX
  agreement-selection table.
- `source-requirement-matrix.md` — clause → primary-source mapping with
  URLs and access dates.
- `product-fact-checklist.md` — verified product facts (with locations)
  and the unresolved `[OWNER INPUT REQUIRED]` fields.
- `launch-matrix.md` — Ready / owner-blocked / legal-blocked status by
  country and Canadian province/territory.
- `uncertain-clauses.md` — clauses whose meaning or enforceability is
  genuinely uncertain.

## Document versioning

Each document carries a `doc-id` and `version` in its first HTML comment
(`<!-- doc-id: … version: … language: … -->`). The acceptance flow records
exactly these values, plus a rendered snapshot, per practice.

## How they reach the product

- `api/legal-docs.php` renders a markdown file to safe HTML and parses the
  version marker.
- `partials/agreements/ca-package.php` / `mx-package.php` assemble the
  country document set (language + region aware — Quebec adds its addendum).
- `baa-acceptance.php` shows the resolved package inside the practice-setup
  form; `api/agreement-document.php` re-fetches it when the person changes
  country, province, or preferred language.
- `api/accept-baa.php` persists an `agreement_acceptances` row per accepted
  document with signer, timestamp, language, IP/user-agent, and snapshot.
- Agreements activate per country only when `AGREEMENT_{CC}_ID`,
  `AGREEMENT_{CC}_VERSION`, and `AGREEMENT_{CC}_PARTIAL` env vars are set.
  Until then the signup flow shows the early-access/demo path — no country
  silently falls back to the US BAA.
