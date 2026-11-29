# Source-and-Requirement Matrix

Links the important clauses in the CA/MX document package to the primary
sources relied on. Access dates: 2026-12-05 (all sources). This matrix is
research evidence, not a legal opinion.

## Canada — federal

| Clause / requirement | Document & section | Source (title — authority — URL — provision) |
|---|---|---|
| Organization accountable for personal information under its control, incl. data processed by a third party on its behalf | CA DPA §2 (roles), §8 (audit) | *Personal Information Protection and Electronic Documents Act* (PIPEDA), S.C. 2000, c.5 — Parliament of Canada — https://laws-lois.justice.gc.ca/eng/acts/P-8.6/ — Schedule 1, cl. 4.1.3 |
| Notice/consent for collection, use, disclosure; knowledge and consent | CA privacy notice (all), signup disclosures | PIPEDA, Schedule 1, cl. 4.3 (knowledge and consent), cl. 4.2 (identifying purposes) — same URL |
| Safeguards proportional to sensitivity | CA DPA §4 | PIPEDA, Schedule 1, cl. 4.7 |
| Individual access and challenge | CA DPA §6; privacy notice "Your rights" | PIPEDA, Schedule 1, cl. 4.9–4.10 |
| Mandatory breach notification to individuals + Commissioner + record-keeping (real risk of significant harm) | CA DPA §5 (breach notice to Customer; Customer carries statutory duties) | PIPEDA s.10.1; *Breach of Security Safeguards Regulations*, SOR/2018-64 — https://laws-lois.justice.gc.ca/eng/regulations/SOR-2018-64/ — ss. 2–5 |
| Cross-border transfer transparency (transfer for processing is a "use", not a "disclosure"; accountability remains) | CA DPA §3; privacy notice "Where data is stored" | OPC guidance: *Guidelines for Processing Personal Data Across Borders* — Office of the Privacy Commissioner of Canada — https://www.priv.gc.ca/en/privacy-topics/airports-and-borders/gl_09_01/ |
| Transparency about foreign government-access risk | CA privacy notice (US hosting statement) | OPC across-border guidance, ibid. — only the verified fact (US hosting, GCP us-east1) is stated; no CLOUD Act claim is made |

## Canada — Quebec (Law 25 / P-39.1)

| Clause / requirement | Document & section | Source |
|---|---|---|
| Designate a person responsible for protecting personal information; publish title + contact on website | QC addendum §2; signup officer fields; privacy notice | *Act respecting the protection of personal information in the private sector* (P-39.1, as amended by Law 25, S.Q. 2021, c. 25) — Québec — https://www.legisquebec.gouv.qc.ca/en/document/cs/P-39.1 — s. 3.1 |
| Contract in writing when a mandatary/service provider processes personal information; mandate + confidentiality/security/deletion duties | QC addendum §3; CA DPA §3 | P-39.1 s. 18.3 (and s. 18.3 para. for service enterprises) — same URL |
| Privacy impact assessment before communication OUTSIDE Québec | QC addendum §4 (customer duty + DentaTrak cooperation duty) | P-39.1 s. 17 — same URL |
| Transparency rules for technology functions/privacy settings; published policies in clear language | QC addendum §5; CA privacy notice | P-39.1 s. 3.5, 3.8 — same URL |
| Confidentiality incident duties (prompt notice, risk mitigation, record) | QC addendum §6 | P-39.1 s. 3.5–3.8; *Regulation respecting confidentiality incidents*, S.Q. 2022 — CAI guidance https://www.cai.gouv.qc.ca/ |
| French-first contract of adhesion: parties must be remitted the French version before contracting in another language | FR package `ca-package-fr.php`; QC addendum §1; signup language-choice record | *Charter of the French language*, CQLR c. C-11 — Québec — https://www.legisquebec.gouv.qc.ca/en/document/cs/C-11 — ss. 55, 204.20 (as amended by Bill 96, S.Q. 2022, c. 14) |

## Canada — provincial private-sector health laws (mapping for the launch matrix)

| Province | Statute applying to private dental practices | Source |
|---|---|---|
| BC | *Personal Information Protection Act*, S.B.C. 2003, c. 63 (PIPA) | https://www.bclaws.gov.bc.ca/civix/document/id/complete/statreg/03063_01 — applies to private organizations incl. dental practices; US storage permitted with accountability; no residency mandate |
| Alberta | *Personal Information Protection Act*, S.A. 2003, c. P-6.5 | https://kings-printer.alberta.ca/ (RSA 2000, c. P-7 consolidated) — s. 13.1 breach notice duty |
| Ontario | *Personal Health Information Protection Act, 2004*, S.O. 2004, c. 3, Sch. A (PHIPA) — health information custodians incl. dentists; agents must comply | https://www.ontario.ca/laws/statute/04p03 — s. 17 agents; permits electronic service providers subject to duties |
| Manitoba | *Personal Health Information Act*, C.C.S.M. c. P33.5 | https://web2.gov.mb.ca/laws/statutes/ccsm/p033-5e.php |
| Saskatchewan | *Health Information Protection Act*, S.S. 1999, c. H-0.021 | https://publications.saskatchewan.ca/api/v1/products/70351/formats/78390/download |
| Other provinces/territories | PIPEDA applies (no substantially-similar private-sector statute) | PIPEDA s. 26(2)(b) exemption list — https://laws-lois.justice.gc.ca/eng/acts/P-8.6/ |

## Mexico

| Clause / requirement | Document & section | Source |
|---|---|---|
| Responsable / encargado roles; encargado must process only per responsable instructions | convenio-encargado §§1–3 | *Ley Federal de Protección de Datos Personales en Posesión de los Particulares* (new law, DOF 20-03-2025) — México — https://www.diputados.gob.mx/LeyesBiblio/pdf/LFPDPPP.pdf — arts. 3 (defs), 14–15 |
| Written contract between responsable and encargado covering permitted processing, confidentiality, security, subprocessing, deletion/return | convenio-encargado (all) | LFPDPPP 2025, arts. 14–15 (encargado duties); new *Reglamento* status tracked in the uncertainty list |
| Aviso de privacidad: identity/domicile of responsable, purposes, data categories incl. sensitive, transfers, means to exercise rights, changes procedure | aviso-privacidad (all) | LFPDPPP 2025 — arts. on aviso de privacidad (16–17 area); see uncertainty list for exact article numbering pending consolidated text |
| Express consent for sensitive personal data (health data is sensitive) | signup sensitive-declaration checkbox; aviso-privacidad "datos sensibles" | LFPDPPP 2025 — sensitive-data consent provisions |
| Rights (access, rectification, cancellation, opposition — "ARCO"-type rights) + contact procedure | aviso-privacidad "Derechos" section | LFPDPPP 2025 — rights chapter; procedure implemented via privacy@dentatrak.com |
| Security incident duties: encargado must inform responsable without undue delay so responsable can assess/notify | convenio-encargado §5 | LFPDPPP 2025 — security/incident provisions |
| International transfer: notice + consent rules; transfers between processors need responsable authorization | convenio-encargado §6; aviso-privacidad "transferencias" | LFPDPPP 2025 — transfer chapter |

> **Note on Mexico sources:** the 2025 LFPDPPP replaced the 2010 law (DOF
> 20 March 2025) and was last reformed 14-11-2025. Its implementing
> Reglamento was in draft/transition at the research date — see
> `legal/uncertain-clauses.md` for what is unresolved.
