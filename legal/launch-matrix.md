# Launch Matrix

Status per country / Canadian province or territory, assuming the documents
in this package are approved after owner review and the `[OWNER INPUT
REQUIRED]` fields are filled. As of today **everything is blocked by owner
review** — the env vars below are set only in local dev, and docs carry
DRAFT status markers.

Legend:
- **Ready**: documents drafted; launchable once owner inputs are filled and texts approved.
- **Owner-blocked**: launchable only after owner supplies missing facts.
- **Legal-blocked**: a legal requirement is not yet satisfied by the package.

## Mexico

| Market | Package | Status | Notes |
|---|---|---|---|
| MX (all states) | `mx-package` (contrato + convenio encargado + aviso, es-MX) | **Owner-blocked** | Docs drafted. Requires: notice address, privacy officer contact, incident window, subprocessor decision, counsel review of the 2025 LFPDPPP + pending Reglamento text before go-live. |

## Canada — federal baseline

PIPEDA applies everywhere no substantially-similar private-sector statute
exists. The English package (`ca-package`: SaaS agreement + DPA + privacy
notice) is the baseline.

| Province/Territory | Private-sector statute | Status | Notes |
|---|---|---|---|
| Ontario | PHIPA (health custodian law) | **Owner-blocked** | Drafted under PIPEDA baseline + PHIPA-aware DPA clauses (agent relationship). Recommend counsel check that "agent" language tracks PHIPA s.17 before signing ON custodians. |
| British Columbia | PIPA BC | **Owner-blocked** | PIPA applies instead of PIPEDA; package includes accountability language. US hosting permitted; customer transparency clause covers it. |
| Alberta | PIPA AB | **Owner-blocked** | Same as BC; s. 13.1 breach duties flow through DPA §5 to the customer. |
| Quebec | P-39.1 (Law 25) + Charter of the French language | **Legal-blocked until French review** | QC is gated on `AGREEMENT_CA_QC_*` (French package + addendum). Do NOT configure it in production until: (1) French texts pass review, (2) officer designation published (s.3.1), (3) PIA cooperation confirmed (s.17). Until then QC practices get the early-access path — never the English package. |
| Manitoba | PHIA | **Owner-blocked** | Health-information law; DPA agent language applies; counsel spot-check recommended. |
| Saskatchewan | HIPA | **Owner-blocked** | Same posture as Manitoba. |
| Nova Scotia, New Brunswick, PEI, NL, Yukon, NWT, Nunavut | PIPEDA | **Owner-blocked** | Baseline package covers; no province-specific addendum drafted. NB/NS have health-sector statutes of limited private-sector scope — counsel spot-check if a practice there flags it. |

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
