// Regression: pending-policy/personal-timeout synchronization + the
// silent-save defect (stale status responses reverting pending edits so a
// doomed save produced no feedback). Browser-driven against the dev server.
//
// Covers:
//  - A status fetch resolving after a pending edit keeps the edit (no
//    silent revert), so dirty detection and the extended-confirm
//    pre-check still work.
//  - Personal select options/labels/visibility track PENDING policy edits
//    (default label, max cap, customize toggle, over-max preference flag).
//  - The proposed-effective line distinguishes saved vs pending outcome.
//  - Save with an unacknowledged extended policy shows a VISIBLE error,
//    highlights the checkbox row, fires no network writes, keeps the
//    modal open and the button usable.
//  - Cancel restores values, options and labels.
//  - After saving, controls reflect the authoritative server state.
const assert = require('assert');
const { chromium } = require('playwright');

const BASE = process.env.BASE_URL || 'http://localhost:8101';
const EMAIL = process.env.DENTATRAK_POLICY_ADMIN_EMAIL || process.env.DENTATRAK_TEST_EMAIL || 'e2e.test@dentatrak.com';
const PASSWORD = process.env.DENTATRAK_POLICY_ADMIN_PASSWORD || process.env.DENTATRAK_TEST_PASSWORD || 'TestPass1!';
const EXE = process.env.DT_CHROME_EXE || 'C:/Users/jason/AppData/Local/ms-playwright/chromium_headless_shell-1248/chrome-headless-shell-win64/chrome-headless-shell.exe';

let pass = 0, fail = 0;
function check(name, cond) {
  if (cond) { pass++; console.log('PASS ' + name); }
  else { fail++; console.log('FAIL ' + name); }
}
async function login(context) {
  const r = await context.request.post(BASE + '/api/auth-email.php', { data: { action: 'login', email: EMAIL, password: PASSWORD } });
  assert.equal((await r.json()).success, true, 'login');
}
async function getCsrf(context) {
  const r = await context.request.get(BASE + '/main.php');
  const m = (await r.text()).match(/name="csrf-token" content="([^"]+)"/);
  return m ? m[1] : '';
}
async function setPolicy(context, policy) {
  const csrf = await getCsrf(context);
  const r = await context.request.post(BASE + '/api/practice-session-policy.php?action=update', {
    data: policy, headers: { 'X-CSRF-Token': csrf }
  });
  return r.json();
}
async function setPref(context, timeout) {
  const csrf = await getCsrf(context);
  const r = await context.request.post(BASE + '/api/user-session-timeout.php', {
    data: { preference: timeout }, headers: { 'X-CSRF-Token': csrf }
  });
  return r.json();
}
async function openSecurity(page) {
  await page.evaluate(() => window.openSettingsBillingModal());
  await page.waitForSelector('#settingsBillingModal', { state: 'visible', timeout: 15000 });
  await page.locator('[data-nav-target="security"]').click();
  await page.waitForSelector('#practiceSessionMax:not([disabled])', { timeout: 15000 });
  await page.waitForTimeout(300);
}
const policyErrorVisible = page => page.evaluate(() => {
  const el = document.getElementById('practiceSessionPolicyError');
  return !!el && el.offsetParent !== null && el.textContent.trim().length > 0;
});
const personalOptions = page => page.evaluate(() =>
  [...document.getElementById('userSessionTimeout').options].map(o => ({ v: o.value, t: o.textContent })));
const proposedShown = page => page.evaluate(() => {
  const el = document.getElementById('sessionTimeoutProposed');
  return !!el && el.offsetParent !== null ? el.textContent : null;
});
const limitedShown = page => page.evaluate(() => {
  const el = document.getElementById('sessionTimeoutLimitedNote');
  return !!el && el.offsetParent !== null;
});
const confirmRowHighlighted = page => page.evaluate(() =>
  document.getElementById('practiceSessionExtendedWarning').classList.contains('confirm-required'));

(async () => {
  const browser = await chromium.launch({ executablePath: EXE });
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const page = await context.newPage();
  const writes = [];
  try {
    await login(context);
    // Baseline: default 4h, customize on, max 4h; personal pref 4h.
    let r = await setPolicy(context, { default: 14400, customize: true, max: 14400, confirmed_extended: false });
    assert.equal(r.success, true, 'baseline policy');
    r = await setPref(context, 14400);
    assert.equal(r.success, true, 'baseline pref');

    page.on('request', req => {
      const m = req.method();
      if (m !== 'GET' && /session-policy|user-session-timeout|save-settings/.test(req.url())) {
        writes.push(req.url().split('/').pop());
      }
    });

    await page.goto(BASE + '/main.php', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#kanbanBoard.loaded', { state: 'attached', timeout: 30000 });
    await openSecurity(page);

    // ---------- A. Stale status response keeps a pending edit ----------
    // Fire a status load, then change max while it is still in flight.
    await page.evaluate(() => window.practiceSessionPolicyLoad());
    await page.selectOption('#practiceSessionMax', '43200');
    await page.waitForTimeout(700); // let the fetch resolve
    check('pending max survives late status response', await page.evaluate(() =>
      document.getElementById('practiceSessionMax').value === '43200'));
    check('dirty detection still fires after late response', await page.evaluate(() =>
      window.practiceSessionPolicyDirty()));
    // Revert the edit so later steps start clean.
    await page.selectOption('#practiceSessionMax', '14400');
    await page.waitForTimeout(300);

    // ---------- B. Pending-policy sync of the personal select ----------
    // Follow the practice default so the proposed-effective line exercises
    // the pending default (a fixed pref would mask it).
    await page.selectOption('#userSessionTimeout', 'practice_default');
    await page.waitForTimeout(150);
    // Lowering the pending default updates the "practice default" label.
    await page.selectOption('#practiceSessionDefault', '7200');
    await page.waitForTimeout(200);
    const optsAfterDefault = await personalOptions(page);
    check('personal default label tracks pending default', optsAfterDefault[0].t.includes('2 hours'));
    check('proposed line reflects pending default', (await proposedShown(page)) === 'Proposed after saving: 2 hours');
    // Back to the stored pref for the over-max step.
    await page.selectOption('#userSessionTimeout', '14400');
    await page.waitForTimeout(150);

    // Lowering the pending max below the stored pref caps the offered list
    // and flags + explains the over-max preference.
    await page.selectOption('#practiceSessionMax', '7200');
    await page.waitForTimeout(200);
    const optsAfterMax = await personalOptions(page);
    const offered = optsAfterMax.filter(o => o.v !== 'practice_default' && !o.t.includes('over the proposed'));
    check('personal options capped at pending max', offered.every(o => parseInt(o.v, 10) <= 7200));
    const flagged = optsAfterMax.find(o => o.v === '14400');
    check('over-max preference kept but flagged', !!flagged && flagged.t.includes('over the proposed'));
    check('limited note visible', await limitedShown(page));
    check('proposed line shows clamped value', (await proposedShown(page)) === 'Proposed after saving: 2 hours');

    // Toggling customization off hides the select immediately.
    await page.locator('#practiceSessionCustomize').click();
    await page.waitForTimeout(200);
    check('personal select hidden when customize off (pending)', await page.evaluate(() =>
      document.getElementById('userSessionTimeoutField').style.display === 'none'));
    check('locked note shown when customize off (pending)', await page.evaluate(() =>
      document.getElementById('sessionTimeoutLocked').style.display !== 'none'));
    await page.locator('#practiceSessionCustomize').click(); // re-enable
    await page.waitForTimeout(200);
    check('personal select restored on re-enable (pending)', await page.evaluate(() =>
      document.getElementById('userSessionTimeoutField').style.display !== 'none'));

    // ---------- C. Save blocked + VISIBLE error ----------
    await page.selectOption('#practiceSessionMax', '43200'); // extended
    await page.waitForTimeout(250);
    check('warning displayed', await page.evaluate(() =>
      document.getElementById('practiceSessionExtendedWarning').style.display !== 'none'));
    check('confirm unchecked', await page.evaluate(() =>
      !document.getElementById('practiceSessionExtendedConfirm').checked));
    const writesBefore = writes.length;
    await page.locator('#saveSettings').click();
    await page.waitForTimeout(800);
    check('save blocked - error visible (not just styled)', await policyErrorVisible(page));
    check('error is the confirmation requirement', await page.evaluate(() =>
      document.getElementById('practiceSessionPolicyError').textContent.includes('confirm')));
    check('confirmation row highlighted', await confirmRowHighlighted(page));
    check('modal stays open', await page.evaluate(() =>
      getComputedStyle(document.getElementById('settingsBillingModal')).display !== 'none'));
    check('no network writes fired', writes.length === writesBefore);
    check('save button usable after failure', await page.evaluate(() =>
      !document.getElementById('saveSettings').disabled));

    // Checking the box clears the error + highlight immediately.
    await page.locator('#practiceSessionExtendedConfirm').click();
    await page.waitForTimeout(200);
    check('error clears on confirm check', !(await policyErrorVisible(page)));
    check('highlight clears on confirm check', !(await confirmRowHighlighted(page)));
    await page.locator('#practiceSessionExtendedConfirm').click(); // uncheck again for cancel test

    // ---------- D. Cancel restores everything ----------
    await page.keyboard.press('Escape');
    await page.waitForTimeout(400);
    // discard dialog if present
    const discardBtn = page.locator('#settings-close-btn').first();
    if (await discardBtn.count() && await discardBtn.isVisible().catch(() => false)) {
      await discardBtn.click();
      await page.waitForTimeout(400);
    }
    await openSecurity(page);
    check('max restored to baseline after cancel', await page.evaluate(() =>
      document.getElementById('practiceSessionMax').value === '14400'));
    check('default restored to baseline after cancel', await page.evaluate(() =>
      document.getElementById('practiceSessionDefault').value === '14400'));
    const optsAfterCancel = await personalOptions(page);
    check('personal options restored after cancel',
      optsAfterCancel[0].t.includes('4 hours') && optsAfterCancel.every(o => !o.t.includes('over the proposed')));
    check('limited note cleared after cancel', !(await limitedShown(page)));
    check('proposed line cleared after cancel', (await proposedShown(page)) === null);

    // ---------- E. Extended save succeeds with confirmation ----------
    await page.selectOption('#practiceSessionMax', '43200');
    await page.waitForTimeout(200);
    await page.locator('#practiceSessionExtendedConfirm').click();
    await page.locator('#saveSettings').click();
    await page.waitForTimeout(1500);
    const status = await context.request.get(BASE + '/api/practice-session-policy.php?action=status');
    const sd = await status.json();
    check('policy persisted (max 12h)', sd.success && String(sd.max) === '43200');
    await openSecurity(page);
    check('post-save max reflects server', await page.evaluate(() =>
      document.getElementById('practiceSessionMax').value === '43200'));
    const optsAfterSave = await personalOptions(page);
    check('personal options reflect saved max', optsAfterSave.some(o => o.v === '43200'));

    // ---------- F. Simultaneous policy + personal change, one save ----------
    await page.evaluate(() => window.openSettingsBillingModal());
    await page.waitForSelector('#settingsBillingModal', { state: 'visible', timeout: 15000 });
    await page.locator('[data-nav-target="security"]').click();
    await page.waitForSelector('#practiceSessionMax:not([disabled])', { timeout: 15000 });
    // policy: default 2h, max 2h (non-extended); personal: 2h
    await page.selectOption('#practiceSessionDefault', '7200');
    await page.waitForTimeout(150);
    await page.selectOption('#practiceSessionMax', '7200');
    await page.waitForTimeout(150);
    await page.selectOption('#userSessionTimeout', '7200');
    await page.waitForTimeout(150);
    await page.locator('#saveSettings').click();
    await page.waitForTimeout(1800);
    const sd2 = await (await context.request.get(BASE + '/api/practice-session-policy.php?action=status')).json();
    check('combined save: policy persisted', sd2.success && sd2.default === 7200 && sd2.max === 7200);
    const us2 = await (await context.request.get(BASE + '/api/user-session-timeout.php')).json();
    check('combined save: pref persisted', us2.success && us2.preference === 7200);
    check('server effective <= saved max (enforcement)', us2.effective <= sd2.max);

    // ---------- G. Disable -> save -> reopen -> re-enable restores max ----------
    await page.evaluate(() => window.openSettingsBillingModal());
    await page.waitForSelector('#settingsBillingModal', { state: 'visible', timeout: 15000 });
    await page.locator('[data-nav-target="security"]').click();
    await page.waitForSelector('#practiceSessionMax:not([disabled])', { timeout: 15000 });
    await page.locator('#practiceSessionCustomize').click(); // disable
    await page.waitForTimeout(200);
    await page.locator('#saveSettings').click();
    await page.waitForTimeout(1800);
    const sd3 = await (await context.request.get(BASE + '/api/practice-session-policy.php?action=status')).json();
    check('disable save: customize off persisted', sd3.success && sd3.customize === false);
    check('disable save: stored max preserved (7200)', sd3.max === 7200);
    await page.evaluate(() => window.openSettingsBillingModal());
    await page.waitForSelector('#settingsBillingModal', { state: 'visible', timeout: 15000 });
    await page.locator('[data-nav-target="security"]').click();
    await page.waitForSelector('#practiceSessionDefault:not([disabled])', { timeout: 15000 });
    check('max field hidden while disabled', await page.evaluate(() =>
      document.getElementById('practiceSessionMaxField').style.display === 'none'));
    check('personal select hidden while disabled (saved)', await page.evaluate(() =>
      getComputedStyle(document.getElementById('userSessionTimeoutField')).display === 'none'));
    await page.locator('#practiceSessionCustomize').click(); // re-enable
    await page.waitForTimeout(250);
    check('re-enable restores stored max', await page.evaluate(() =>
      document.getElementById('practiceSessionMax').value === '7200'));
    check('max field + personal select visible again', await page.evaluate(() =>
      document.getElementById('practiceSessionMaxField').style.display !== 'none' &&
      getComputedStyle(document.getElementById('userSessionTimeoutField')).display !== 'none'));

    // ---------- H. Unrelated settings still save normally ----------
    await page.evaluate(() => window.openSettingsBillingModal());
    await page.waitForSelector('#settingsBillingModal', { state: 'visible', timeout: 15000 });
    await page.locator('[data-nav-target="display"]').click();
    await page.waitForTimeout(300);
    const themeSel = page.locator('#theme');
    if (await themeSel.count()) {
      const before = await themeSel.inputValue();
      const target = before === 'light' ? 'dark' : 'light';
      await themeSel.selectOption(target);
      await page.locator('#saveSettings').click();
      await page.waitForTimeout(1800);
      const g = await (await context.request.get(BASE + '/api/get-settings.php')).json();
      check('unrelated setting (theme) saved alongside session controls', !!g.success);
      await page.evaluate(() => window.openSettingsBillingModal());
      await page.waitForSelector('#settingsBillingModal', { state: 'visible', timeout: 15000 });
      await page.waitForTimeout(300);
      check('theme persisted', await page.evaluate((v) => document.getElementById('theme').value === v, target));
      await themeSel.selectOption(before); // restore for cleanliness (unsaved)
      await page.locator('#saveSettings').click();
      await page.waitForTimeout(1500);
    }

    // ---------- I. Dark mode renders annotations ----------
    await page.evaluate(() => { document.documentElement.setAttribute('data-theme', 'dark'); });
    await page.evaluate(() => window.openSettingsBillingModal());
    await page.waitForSelector('#settingsBillingModal', { state: 'visible', timeout: 15000 });
    await page.locator('[data-nav-target="security"]').click();
    await page.waitForSelector('#practiceSessionMax:not([disabled])', { timeout: 15000 });
    await page.selectOption('#practiceSessionMax', '43200');
    await page.waitForTimeout(250);
    await page.locator('#saveSettings').click();
    await page.waitForTimeout(700);
    check('dark mode: error visible', await policyErrorVisible(page));
    check('dark mode: confirm row highlighted', await confirmRowHighlighted(page));
    await page.screenshot({ path: 'C:/Users/jason/AppData/Local/Temp/dt-sync-shots/save-blocked-dark2.png' });
    await page.keyboard.press('Escape');
    await page.waitForTimeout(400);
    const db2 = page.locator('#settings-close-btn').first();
    if (await db2.count() && await db2.isVisible().catch(() => false)) { await db2.click(); await page.waitForTimeout(400); }
    await page.evaluate(() => { document.documentElement.setAttribute('data-theme', 'light'); });

    // ---------- Restore fixture (pref first - rejected once customize off) ----------
    r = await setPolicy(context, { default: 14400, customize: true, max: 14400, confirmed_extended: false });
    assert.equal(r.success, true, 'restore policy (customize on)');
    r = await setPref(context, 14400);
    assert.equal(r.success, true, 'restore pref');
    r = await setPolicy(context, { default: 3600, customize: false, max: null });
    assert.equal(r.success, true, 'restore policy (customize off)');
  } finally {
    await browser.close();
  }
  console.log('=== ' + pass + ' passed, ' + fail + ' failed ===');
  process.exit(fail ? 1 : 0);
})().catch(e => { console.error('FATAL', e); process.exit(1); });
