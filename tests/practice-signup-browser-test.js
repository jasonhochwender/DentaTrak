'use strict';
// Practice signup and sample-data demo in a real browser.
// Every US state is selected on the live form; three are submitted, then
// Canada, Quebec, Mexico and the demo (board, reload, switching).
// Needs a local development site. Fixtures are created through
// api/test-helpers.php and api/auth-email.php and removed at the end.
// Run: BASE_URL=http://localhost/DentaTrak node tests/practice-signup-browser-test.js
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const { chromium } = require('playwright');
const BASE = process.env.BASE_URL || 'http://localhost/DentaTrak';
const PASSWORD = 'Fx!SignupBrowser1';
const run = Date.now();
let passed = 0;
const ok = (name, cond, detail) => { assert.ok(cond, name + (detail === undefined ? '' : ' ' + JSON.stringify(detail))); passed++; console.log('PASS ' + name); };

const php = code => execFileSync('php', ['-r', `chdir(${JSON.stringify(path.join(__dirname, '..')).replace(/\\\\/g, '/')});putenv('EMAIL_OUTBOUND_DISABLED=true');require 'api/appConfig.php';if(($appConfig['current_environment']??'')!=='development')exit(1);${code}`], { encoding: 'utf8' });
const user = n => {
  const email = `signup_browser_${run}_${n}@fixture.invalid`;
  php(`$pdo->prepare("INSERT INTO users (email,password_hash,auth_method,first_name,role,is_active,email_verified,created_at) VALUES (?,?,'email','Fixture','user',1,1,NOW())")->execute(['${email}',password_hash('${PASSWORD}',PASSWORD_DEFAULT)]);`);
  return email;
};
const cleanup = () => php(`$u=$pdo->query("SELECT id FROM users WHERE email LIKE 'signup\\\\_browser\\\\_${run}\\\\_%'")->fetchAll(PDO::FETCH_COLUMN);if($u){$u=implode(',',$u);$p=$pdo->query("SELECT id FROM practices WHERE created_by IN ($u)")->fetchAll(PDO::FETCH_COLUMN);$p=$p?implode(',',$p):'0';foreach(["cases_cache WHERE practice_id IN ($p)","demo_generation_runs WHERE practice_id IN ($p)","agreement_acceptances WHERE practice_id IN ($p)","early_access_requests WHERE user_id IN ($u)","practice_users WHERE practice_id IN ($p)","practices WHERE id IN ($p)","users WHERE id IN ($u)"] as $q){try{$pdo->exec("DELETE FROM $q");}catch(Throwable $e){}}}`);

(async () => {
  const browser = await chromium.launch();
  try {
    let n = 0;
    const open = async () => {
      const context = await browser.newContext({ viewport: { width: 1280, height: 900 } });
      const login = await context.request.post(BASE + '/api/auth-email.php', { data: { action: 'login', email: user(++n), password: PASSWORD } });
      assert.equal((await login.json()).success, true);
      const page = await context.newPage();
      page.on('pageerror', e => assert.fail(e.message));
      await page.goto(BASE + '/baa-acceptance.php');
      await page.waitForFunction(() => document.getElementById('practiceRegion').options.length > 0);
      return page;
    };
    const fill = async (page, postal) => {
      await page.selectOption('#organizationType', 'dental_practice');
      for (const [id, v] of [['legalName', 'DentaTrakTest Signup'], ['practiceAddress', '1 Test Street'], ['practicePostal', postal], ['signerName', 'Test Signer'], ['signerTitle', 'Owner']]) await page.fill('#' + id, v);
    };
    const state = page => page.evaluate(() => ({
      country: document.getElementById('practiceCountry').value, region: document.getElementById('practiceRegion').value,
      count: document.getElementById('practiceRegion').options.length, us: document.getElementById('usAgreementSection').offsetParent !== null,
      own: document.getElementById('customAgreementSection').offsetParent !== null, ownText: document.getElementById('customAgreementBody').textContent.trim().length,
      name: document.getElementById('legalName').value, ready: !document.getElementById('acceptBtn').disabled,
    }));

    let page = await open();
    await fill(page, '30301');
    await page.check('#authorizedToBind');
    const states = await page.$$eval('#practiceRegion option', o => o.map(x => x.value));
    ok('all US states are offered', states.length >= 51, states.length);
    for (const code of [...states.slice(1), states[0]]) {
      await page.selectOption('#practiceRegion', code);
      const s = await state(page);
      assert.deepEqual(s, { country: 'US', region: code, count: states.length, us: true, own: false, ownText: 0, name: 'DentaTrakTest Signup', ready: true }, code);
    }
    ok(`choosing each of ${states.length} states keeps the US agreement and the form`, true);

    for (const code of ['GA', 'TX', 'CA']) {
      page = await open();
      await fill(page, '30301');
      await page.selectOption('#practiceRegion', code);
      await page.check('#authorizedToBind');
      const [response] = await Promise.all([page.waitForResponse(r => r.url().includes('accept-baa.php')), page.click('#acceptBtn')]);
      const body = await response.json();
      await page.waitForURL('**/main.php', { timeout: 30000 });
      ok(`US/${code} signs up and reaches the board`, body.success === true, body);
    }

    for (const [country, region, postal] of [['CA', 'ON', 'M5V 3L9'], ['MX', 'JAL', '44100']]) {
      page = await open();
      await Promise.all([page.waitForNavigation(), page.selectOption('#practiceCountry', country)]);
      await page.waitForFunction(() => document.getElementById('practiceRegion').options.length > 0);
      if (country === 'CA') await Promise.all([page.waitForNavigation(), page.selectOption('#practiceRegion', region)]);
      else await page.selectOption('#practiceRegion', region);
      await page.waitForFunction(r => document.getElementById('practiceRegion').value === r, region);
      await fill(page, postal);
      await page.check('#authorizedToBind');
      const s = await state(page);
      ok(`${country}/${region} shows its own agreement`, s.country === country && s.own && s.ownText > 1000 && !s.us, s);
      ok(`${country} waits for consent`, !s.ready);
      await page.check('#privacyAck');
      if (country === 'MX') await page.check('#sensitiveConsent');
      const [response] = await Promise.all([page.waitForResponse(r => r.url().includes('accept-baa.php')), page.click('#acceptBtn')]);
      const body = await response.json();
      await page.waitForURL('**/main.php', { timeout: 30000 });
      ok(`${country}/${region} signs up`, body.success === true, body);
    }

    page = await open();
    await Promise.all([page.waitForNavigation(), page.selectOption('#practiceCountry', 'CA')]);
    await page.waitForFunction(() => document.getElementById('practiceRegion').options.length > 0);
    await Promise.all([page.waitForNavigation(), page.selectOption('#practiceRegion', 'QC')]);
    await page.waitForSelector('#demoBtn', { state: 'visible' });
    ok('Quebec offers early access, not an agreement', await page.isHidden('#acceptBtn'));

    page = await open();
    await page.selectOption('#practiceCountry', 'FR');
    await fill(page, '75001');
    await page.fill('#practiceRegionText', 'Paris');
    await page.click('#demoBtn');
    await page.waitForURL('**/main.php', { timeout: 30000 });
    const cards = async p => { await p.waitForFunction(() => document.querySelectorAll('.kanban-card').length > 0, null, { timeout: 30000 }); return p.locator('.kanban-card').count(); };
    ok('demo board shows its 8 sample cases', await cards(page) === 8);
    await page.reload();
    ok('and still does after a reload', await cards(page) === 8);
    const second = user(++n);
    php(`$d=$pdo->query("SELECT id FROM practices WHERE is_demo=1 AND created_by=(SELECT id FROM users WHERE email='signup_browser_${run}_${n - 1}@fixture.invalid')")->fetchColumn();$o=$pdo->query("SELECT id FROM users WHERE email='${second}'")->fetchColumn();$pdo->prepare("INSERT INTO practices (practice_id,practice_name,legal_name,display_name,baa_accepted,created_by,country_code) VALUES (UUID(),'DentaTrakTest Real','DentaTrakTest Real','DentaTrakTest Real',1,?,'US')")->execute([$o]);$r=$pdo->lastInsertId();$me=$pdo->query("SELECT created_by FROM practices WHERE id=$d")->fetchColumn();$pdo->prepare("INSERT INTO practice_users (practice_id,user_id,role,is_owner) VALUES (?,?,'user',0)")->execute([$r,$me]);`);
    await page.goto(BASE + '/practice-setup.php');
    ok('Choose a Practice lists the demo and the real practice', await page.locator('.practice-row').count() === 2, page.url());
    await Promise.all([page.waitForURL('**/main.php'), page.locator('.practice-row', { hasText: 'DentaTrakTest Real' }).click()]);
    await page.waitForTimeout(2500);
    ok('the real practice shows no sample cases', await page.locator('.kanban-card').count() === 0);
    await page.goto(BASE + '/practice-setup.php');
    await Promise.all([page.waitForURL('**/main.php'), page.locator('.practice-row', { hasText: 'DentaTrakTest Signup' }).click()]);
    ok('switching back shows the 8 sample cases again', await cards(page) === 8);
    console.log(passed + ' passed');
  } finally {
    await browser.close();
    cleanup();
  }
})().catch(e => { console.error('FAIL', e.message); process.exit(1); });
