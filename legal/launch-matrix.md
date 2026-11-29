# Launch Matrix

Status per country / Canadian province or territory, assuming the documents
in this package are approved after owner review and the `[OWNER INPUT
REQUIRED]` fields are filled. As of today **everything is blocked by owner
review** — the env vars below are set only in local dev, and docs carry
DRAFT status markers.

Legend:
- **Ready**: documents drafted; launchable once owner inputs are filled and texts approved.
- **Published v1.0**: launchable only after owner supplies missing facts.
- **Legal-blocked**: a legal requirement is not yet satisfied by the package.

## Mexico

| Market | Package | Status | Notes |
|---|---|---|---|
| MX (all states) | `mx-package` (contrato + convenio encargado + aviso, es-MX) | **Published v1.0** | Owner-approved defaults: email-based notices, subprocessor annex as of effective date, federal MX law + CDMX courts. Reglamento tracking continues — see `uncertain-clauses.md`. |

## Canada — federal baseline

PIPEDA applies everywhere no substantially-similar private-sector statute
exists. The English package (`ca-package`: SaaS agreement + DPA + privacy
notice) is the baseline.

| Province/Territory | Private-sector statute | Status | Notes |
|---|---|---|---|
| Ontario | PHIPA (health custodian law) | **Published v1.0** | Drafted under PIPEDA baseline + PHIPA-aware DPA clauses (agent relationship). Recommend counsel check that "agent" language tracks PHIPA s.17 before signing ON custodians. |
| British Columbia | PIPA BC | **Published v1.0** | PIPA applies instead of PIPEDA; package includes accountability language. US hosting permitted; customer transparency clause covers it. |
| Alberta | PIPA AB | **Published v1.0** | Same as BC; s. 13.1 breach duties flow through DPA §5 to the customer. |
| Quebec | P-39.1 (Law 25) + Charter of the French language | **Excluded at launch** | `AGREEMENT_CA_QC_*` deliberately unconfigured in production — QC province selection shows a not-available-yet notice + early-access/demo path. Do NOT configure until French texts pass review, officer designation is published (s.3.1), and PIA cooperation is confirmed (s.17). |
| Manitoba | PHIA | **Published v1.0** | Health-information law; DPA agent language applies; counsel spot-check recommended. |
| Saskatchewan | HIPA | **Published v1.0** | Same posture as Manitoba. |
| Nova Scotia, New Brunswick, PEI, NL, Yukon, NWT, Nunavut | PIPEDA | **Published v1.0** | Baseline package covers; no province-specific addendum drafted. NB/NS have health-sector statutes of limited private-sector scope — counsel spot-check if a practice there flags it. |

## United States (unchanged)

| Market | Package | Status |
|---|---|---|
| US | Built-in `us_baa` (HIPAA BAA) v1.0-2026-08-07 | **Live / unchanged** — untouched by this work. |

## Gating summary (implemented)

- US → always the built-in BAA; no change.
- CA non-QC → `AGREEMENT_CA_*` → `partials/agreements/ca-package.php` (EN; FR variant auto-selected if `*-fr.php` exists and language is French).
- CA QC → `AGREEMENT_CA_QC_*` → `ca-package-fr.php` (FR incl. QC addendum). Unconfigured → early access; the English package is never substituted.
- MX → `AGREEMENT_MX_*` → `mx-package.php` (ES).
- Any other country → early access (no agreement presented).
- Consent flags required server-side: `privacy_acknowledged` (all non-US), `sensitive_declared` (MX), `privacy_officer_name` (QC).
