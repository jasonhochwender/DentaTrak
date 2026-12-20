# Deferred work items — Phase 1 closure (2026-12-20)

Items explicitly deferred out of the regression-testing phase. Neither test
was weakened or re-baselined: both continue to fail honestly until the
underlying product decision is made. This preserves their value as tripwires.

## D1. Localization completeness (locale-parity-test)

**State**: test FAILS — correctly. 185 keys in `locales/en-US.json` have no
translation in each of the 10 non-English locales (~1,850 missing translations
in total, concentrated in recently shipped feature areas).

**Why deferred**: translation requires either professional translation budget
or a product decision to re-scope the supported locale set. Neither is a
testing-infrastructure decision.

**Options**:
1. Commission translation of the missing keys (recommended for launch-critical
   locales; the test output enumerates exactly which keys per locale).
2. Re-scope: formally reduce the supported locale list and delete the orphaned
   locale files (product decision — affects marketing claims).
3. Machine-translate with human review (cheapest, quality risk for
   dental-clinical vocabulary).

**Do NOT**: delete or weaken locale-parity-test. It is the accurate measure of
the gap and must keep failing until the gap is actually closed.

## D2. Analytics design-language consistency (analytics-design-language-test)

**State**: test FAILS — ambiguous intent. The test asserts the pre-redesign
unified design language and section ordering of the analytics surface. The
lab-insights redesign (lir-* design language) deliberately diverged from it.

**Why deferred**: this is a product/design ownership question, not a test defect:
either the redesign should be extended to re-unify the analytics surface (app
work), or the design contract itself changed and the test should be rewritten
to the new contract *with the intent documented* (test work). Choosing requires
the design owner's input.

**Options**:
1. Re-unify: extend the lir-* design language across analytics (app change;
   test then passes unchanged — it encodes the original unified contract).
2. Re-baseline: declare the divergence intentional and rewrite the test to the
   new two-language contract, with the decision recorded in the test header.

**Do NOT**: silence the test. It currently marks an unresolved design-fork;
whichever resolution is chosen, the test should end up passing for the right
reason.

## Tracking

Both items are excluded from the critical deployment gate (they test neither
security nor customer-critical workflows) but remain in the fast lane where
they fail loudly and visibly. Revisit at the next product-planning pass.
