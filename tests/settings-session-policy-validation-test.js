'use strict';
// Settings > Security: extended session-timeout confirmation validation +
// group-divider structure regression suite.
// Verifies: confirmation error appears on unconfirmed extended save, clears
// immediately when the policy stops being extended or the checkbox is
// ticked, acknowledgment resets when the extended configuration changes,
// stored max is ignored while customization is off, messages clear on
// cancel/reopen, and the 4 visual groups (password / 2FA / session timeout /
// sessions) are divider-separated for admin and member roles.
// Run: node tests/settings-session-policy-validation-test.js
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const BASE = process.env.BASE_URL || 'http://localhost/DentaTrak';
const EMAIL = process.env.DENTATRAK_POLICY_ADMIN_EMAIL || 'st-ui-admin@test.local';
const PASSWORD = process.env.DENTATRAK_POLICY_ADMIN_PASSWORD || 'TestPass1!';
const MEMBER_EMAIL = process.env.DENTATRAK_POLICY_MEMBER_EMAIL || 'e2e.settings-member2@dentatrak.com';
const MEMBER_PASSWORD = process.env.DENTATRAK_POLICY_MEMBER_PASSWORD || 'TestPass1!';
const EXE = process.env.DT_CHROME_EXE || 'C:/Users/jason/AppData/Local/ms-playwright/chromium_headless_shell-1248/chrome-headless-shell-win64/chrome-headless-shell.exe';

let pass = 0, fail = 0;
function check(name, cond) {
  if (cond) { pass++; console.log('PASS ' + name); }
  else { fail++; console.log('FAIL ' + name); }
}
async function login(context, email, password) {
  const r = await context.request.post(BASE + '/api/auth-email.php', { data: { action: 'login', email, password } });
  assert.equal((await r.json()).success, true, 'login ' + email);
}
async function getCsrf(context) {
  const r = await context.request.get(BASE + '/main.php');
  const m = (await r.text()).match(/name="csrf-token" content="([^"]+)"/);
  return m ? m[1] : '';
}
async function setPolicy(context, policy) {
  const csrf = await getCsrf(context);
  const r = await context.request.post(BASE + '/api/practice-session-policy.php?action=update', {
    data: policy,
    headers: { 'X-CSRF-Token': csrf }
  });
  return r.json();
}
async function openSecurity(page) {
  await page.evaluate(() => window.openSettingsBillingModal());
  await page.waitForSelector('#settingsBillingModal', { state: 'visible', timeout: 15000 });
  await page.locator('[data-nav-target="security"]').click();
  await page.waitForTimeout(500);
}
const policyErrorShown = page => page.evaluate(() => {
  const el = document.getElementById('practiceSessionPolicyError');
  return el && el.style.display !== 'none' && el.textContent.trim().length > 0;
});
const warningShown = page => page.evaluate(() => {
  const el = document.getElementById('practiceSessionExtendedWarning');
  return el && el.style.display !== 'none';
});
const confirmChecked = page => page.evaluate(() => document.getElementById('practiceSessionExtendedConfirm').checked);
const dividerCount = page => page.evaluate(() =>
  document.querySelector('[data-twisty-id="security"] .settings-twisty-content')
    .querySelectorAll(':scope .settings-divider').length);

(async () => {
  const browser = await chromium.launch({ executablePath: EXE });

  // ---------------- Admin: validation behavior ----------------
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const page = await context.newPage();
  try {
    await login(context, EMAIL, PASSWORD);
    // Baseline: non-extended policy so the tests control the warning state.
    const base = await setPolicy(context, { default: 3600, customize: true, max: 14400, confirmed_extended: false });
    assert.equal(base.success, true, 'baseline policy save');
    await page.goto(BASE + '/main.php', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#kanbanBoard.loaded', { state: 'attached', timeout: 30000 });
    await openSecurity(page);
    // Policy controls are server-rendered disabled until the status fetch
    // finishes - editing before it resolves would be overwritten.
    await page.waitForSelector('#practiceSessionDefault:not([disabled])', { timeout: 15000 });
    await page.waitForSelector('#practiceSessionCustomize:not([disabled])', { timeout: 15000 });

    // --- Structure: 4 groups => 3 dividers (admin) ---
    check('admin security panel has 3 group dividers', await dividerCount(page) === 3);
    // 2FA group: personal + practice sections adjacent (no divider between)
    check('no divider inside 2FA group', await page.evaluate(() => {
      const pr = document.querySelector('.practice-2fa-section');
      const prev = pr && pr.previousElementSibling;
      return prev && !prev.classList.contains('settings-divider');
    }));
    // Session group: practice policy + personal pref adjacent
    check('no divider inside session-timeout group', await page.evaluate(() => {
      const pref = document.getElementById('userSessionTimeoutField') || document.getElementById('sessionTimeoutLocked');
      const section = pref && pref.closest('.security-section');
      const prev = section && section.previousElementSibling;
      return prev && !prev.classList.contains('settings-divider');
    }));

    // --- Trigger extended-confirm error ---
    // Default options are clamped to <= max while customization is on, so
    // the max must be raised before an extended default can be selected.
    await page.selectOption('#practiceSessionMax', '43200');
    await page.selectOption('#practiceSessionDefault', '28800');
    check('extended warning shows for 8h default', await warningShown(page));
    await page.locator('#saveSettings').click();
    await page.waitForTimeout(600);
    check('confirmation error shown on unconfirmed extended save', await policyErrorShown(page));

    // --- Clearing: policy no longer extended ---
    await page.selectOption('#practiceSessionDefault', '3600');
    await page.waitForTimeout(200);
    check('error clears when policy no longer extended', !(await policyErrorShown(page)));
    // Still extended via max=43200 - drop the ceiling too so the
    // confirmation requirement is genuinely gone.
    await page.selectOption('#practiceSessionMax', '14400');
    await page.waitForTimeout(200);
    check('warning hides when policy no longer extended', !(await warningShown(page)));

    // --- Clearing: checkbox checked ---
    await page.selectOption('#practiceSessionMax', '43200');
    await page.selectOption('#practiceSessionDefault', '28800');
    await page.locator('#saveSettings').click();
    await page.waitForTimeout(600);
    check('confirmation error re-shown', await policyErrorShown(page));
    await page.locator('#practiceSessionExtendedConfirm').check();
    await page.waitForTimeout(200);
    check('error clears when confirmation checked', !(await policyErrorShown(page)));

    // --- Reset: changed extended config needs new acknowledgment ---
    await page.selectOption('#practiceSessionMax', '28800');
    await page.waitForTimeout(200);
    check('confirmation resets when extended config changes', !(await confirmChecked(page)));
    await page.locator('#saveSettings').click();
    await page.waitForTimeout(600);
    check('save re-blocked without fresh acknowledgment', await policyErrorShown(page));
    check('settings modal stays open on validation block',
      await page.evaluate(() => document.getElementById('settingsBillingModal').style.display === 'block'));

    // --- Customize off ignores the stored/selected maximum ---
    // Back to non-extended default, keep extended max selected
    await page.selectOption('#practiceSessionDefault', '3600');
    await page.locator('#practiceSessionExtendedConfirm').check().catch(() => {});
    await page.locator('#practiceSessionCustomize').uncheck();
    await page.waitForTimeout(200);
    check('warning hides when customize off ignores extended max', !(await warningShown(page)));
    check('confirm unchecked when customize off', !(await confirmChecked(page)));
    await page.locator('#saveSettings').click();
    await page.waitForTimeout(2500);
    check('customize-off extended-max saves without confirmation', !(await policyErrorShown(page)));
    check('modal closed after successful save',
      await page.evaluate(() => document.getElementById('settingsBillingModal').style.display !== 'block'));

    // --- Cancel clears stale messages; reopen shows clean slate ---
    await openSecurity(page);
    await page.waitForSelector('#practiceSessionDefault:not([disabled])', { timeout: 15000 });
    await page.selectOption('#practiceSessionDefault', '28800');
    await page.locator('#saveSettings').click();
    await page.waitForTimeout(600);
    check('error present before cancel', await policyErrorShown(page));
    await page.locator('#settingsCancel').click();
    await page.waitForTimeout(400);
    // Unsaved-changes dialog: choose "Close Without Saving"
    await page.locator('#settings-close-btn').click();
    await page.waitForTimeout(1200);
    check('modal closed after discard', await page.evaluate(() =>
      document.getElementById('settingsBillingModal').style.display !== 'block'));
    await openSecurity(page);
    await page.waitForSelector('#practiceSessionDefault:not([disabled])', { timeout: 15000 });
    check('error cleared after cancel + reopen', !(await policyErrorShown(page)));
    check('warning cleared after cancel + reopen', !(await warningShown(page)));
    check('policy reverted to server truth after discard', await page.evaluate(() =>
      document.getElementById('practiceSessionDefault').value === '3600'));
  } finally {
    // Restore the fixture's pre-test policy (extended - needs the
    // confirmation flag to be accepted by the server).
    await setPolicy(context, { default: 7200, customize: true, max: 28800, confirmed_extended: true }).catch(() => {});
    await context.close();
  }

  // ---------------- Member: structure ----------------
  const mctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const mpage = await mctx.newPage();
  try {
    await login(mctx, MEMBER_EMAIL, MEMBER_PASSWORD);
    // Member lands on the practice chooser - pick the member practice.
    const csrf = await getCsrf(mctx);
    await mctx.request.post(BASE + '/api/select-practice.php', {
      data: { practice_id: 1610 }, headers: { 'X-CSRF-Token': csrf }
    }).catch(() => {});
    await mpage.goto(BASE + '/main.php', { waitUntil: 'domcontentloaded' });
    await mpage.waitForSelector('#kanbanBoard.loaded', { state: 'attached', timeout: 30000 }).catch(() => {});
    await openSecurity(mpage);
    await mpage.waitForTimeout(400);
    check('member security panel has 3 group dividers', await dividerCount(mpage) === 3);
    check('member sees no orphaned divider after hidden admin sections', await mpage.evaluate(() => {
      // Every divider must sit between two rendered security sections.
      const dividers = document.querySelectorAll('[data-twisty-id="security"] .settings-divider');
      return Array.from(dividers).every(d => {
        const prev = d.previousElementSibling, next = d.nextElementSibling;
        const vis = el => el && el.classList.contains('security-section');
        return vis(prev) && vis(next);
      });
    }));
    check('member has no admin policy controls', await mpage.evaluate(() =>
      !document.getElementById('practiceSessionCustomize')));
  } finally {
    await mctx.close();
  }

  await browser.close();
  console.log(`\n${pass} passed, ${fail} failed`);
  process.exit(fail ? 1 : 0);
})();
