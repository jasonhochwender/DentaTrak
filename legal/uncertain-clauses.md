# Uncertain Clauses and Open Questions

Clauses whose meaning, coverage, or enforceability is genuinely uncertain.
None of the documents in this package are represented as legally approved,
compliant, or guaranteed enforceable — they are counsel-ready drafts.

## Cross-cutting

1. **Enforceability of online acceptance for B2B agreements in CA/MX.**
   The click-through flow records strong evidence (per-document snapshots,
   signer, IP, UA, timestamp) but only counsel can confirm the record is
   adequate under provincial contract law / Mexican law for the intended
   use.
2. **Choice of governing law.** Drafts carry placeholders/options. Picking
   US law for a Canadian customer or Mexican customer is enforceable in
   principle but may be overridden by mandatory local rules (consumer-like
   protections for small businesses, P-39.1, Charter s. 55's successors).
3. **French versions are machine-assisted drafts.** Every `*.fr.md` is
   marked `translation-status: draft`. Charter of the French language
   exposure makes an unreviewed translation worse than no translation —
   a bad French contract of adhesion can create ambiguity arguments
   against the drafter (us). Requires qualified review before QC launch.
4. **The "HIPAA BAA" naming convention.** `agreement_acceptances` stores
   non-US acceptances under generic document ids — good — but the
   `practices.baa_*` column names remain US-flavored. Cosmetic; flagged so
   nobody re-labels a Canadian agreement "BAA" in UI later.

## Canada

5. **PIPEDA vs. provincial health-privacy statutes (PHIPA ON, PHIA MB,
   HIPA SK).** The DPA uses "agent/service provider" language intended to
   satisfy all of them, but PHIPA's agent regime has Ontario-specific
   duties (e.g., custodian must ensure agent compliance). Counsel should
   confirm the single package is adequate or whether ON/MB/SK need their
   own annexes.
6. **Law 25 s.17 PIA:** the addendum commits DentaTrak to "reasonable
   cooperation" with customer PIAs for outside-Québec transfers. Whether
   our cooperation package (verified fact sheet) suffices depends on what
   the customer must assess — open.
7. **Charter s. 55 mechanism.** Implemented as: QC region → French package
   only; express language choice recorded in consent flags. Whether
   showing the contract in a second language after remitting the French
   version satisfies the provision is a counsel question (the implemented
   approach follows the strict reading: French remitted first).
8. **Breach-notification "real risk of significant harm" thresholds** are
   the customer's statutory call; the DPA commits us only to notice +
   cooperation. Contract cannot shift the statutory duty — the clause
   deliberately doesn't.

## Mexico

9. **Exact article numbering / pending Reglamento.** The 2025 LFPDPPP's
   implementing Reglamento was in transition at the research date; where
   the convenio cites obligations they track the law's concepts
   (responsable/encargado, aviso de privacidad, sensitive-data consent,
   ARCO-type rights) rather than article numbers. Counsel must reconcile
   article cites against the consolidated text + published Reglamento
   before publication.
10. **Sensitive-data consent scope.** The signup captures express consent
    from the *practice*; patient-level consent for health data inside
    case records is the practice's (responsable's) obligation — stated in
    the convenio, but its adequacy for how the practice actually collects
    patient consent is a customer/counsel question.
11. **"Encargado" sub-processing chain.** The convenio requires written
    authorization for sub-encargados and lists the verified providers;
    whether listing them in the agreement counts as authorization, or
    whether per-provider consent is needed, is unresolved.
12. **Spanish legal terminology review.** Draft uses standard Mexican
    statutory vocabulary; final review should confirm register
    (e.g., "titular", "tratamiento", "medio electrónico") matches the
    2025 law's definitions.
