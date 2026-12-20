// Marketing Outreach admin page - navigation regression test (local dev).
// Verifies the page renders without fatal errors, all six tabs switch and
// load their data through api/marketing-admin.php, and API failures surface
// a visible error. Run: node tests/marketing-outreach-tabs-e2e-test.js
'use strict';
const { chromium } = require('playwright');
const BASE = process.env.BASE_URL || 'http://localhost/DentaTrak';
const EMAIL = process.env.DENTATRAK_TEST_EMAIL || 'e2e_test_browser2@dentatrak.com';
const PASSWORD = process.env.DENTATRAK_TEST_PASSWORD || 'TestPass123!';

const results = [];
function check(name, cond, extra) {
  results.push({ name, pass: !!cond });
  console.log((cond ? 'PASS' : 'FAIL') + '  ' + name + (extra ? '  [' + extra + ']' : ''));
}

const TAB_API = {
  // Overview calls 'dashboard' when CRM reads are on, 'overview' otherwise.
  overview: ['overview', 'dashboard'],
  prospects: 'prospects',
  campaigns: 'campaigns',
  followups: 'followups',
  replies: 'replies',
  templates: 'templates',
  history: 'history',
};

async function callHelper(page, action, extra = {}) {
  return page.evaluate(async ({ url, payload }) => {
    const r = await fetch(url, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    });
    const text = await r.text();
    try { return { status: r.status, body: JSON.parse(text) }; }
    catch (e) { return { status: r.status, raw: text }; }
  }, { url: `${BASE}/api/test-helpers.php`, payload: { action, ...extra } });
}

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
  const login = await ctx.request.post(`${BASE}/api/auth-email.php`, {
    data: { action: 'login', email: EMAIL, password: PASSWORD },
  });
  check('login', login.ok());
  const page = await ctx.newPage();
  const pageErrors = [];
  page.on('pageerror', e => pageErrors.push(e.message));

  // Enable the admin flag for this session (dev/test session override only).
  await page.goto(BASE + '/main.php', { waitUntil: 'domcontentloaded' });
  const flag = await callHelper(page, 'set_session_flag', { flag: 'MARKETING_OUTREACH', value: true });
  check('MARKETING_OUTREACH session flag set', !!(flag.body && flag.body.success), JSON.stringify(flag.body || flag.raw).slice(0, 120));
  await callHelper(page, 'set_session_flag', { flag: 'MARKETING_CRM_READS', value: true }).catch(() => {});

  // Track API calls per action.
  const apiCalls = [];
  page.on('request', r => {
    const u = r.url();
    if (u.includes('marketing-admin.php')) {
      const m = u.match(/action=([a-z_]+)/);
      apiCalls.push(m ? m[1] : u);
    }
  });

  const resp = await page.goto(BASE + '/marketing-outreach.php', { waitUntil: 'domcontentloaded' });
  check('page returns 200 (no fatal/redirect)', resp && resp.status() === 200, resp && resp.status());
  await page.waitForTimeout(1500);

  // Extract inline scripts and syntax-check them.
  const scripts = await page.evaluate(() =>
    Array.from(document.querySelectorAll('script:not([src])')).map(s => s.textContent));
  let syntaxOk = true, syntaxErr = '';
  for (const code of scripts) {
    try { new Function(code); } catch (e) { syntaxOk = false; syntaxErr = e.message; break; }
  }
  check('inline scripts parse without syntax errors', syntaxOk, syntaxErr);
  check('no uncaught page errors during load', pageErrors.length === 0, pageErrors.slice(0, 2).join(' | '));

  // Overview auto-loads on init (dashboard when CRM reads are enabled).
  await page.waitForFunction(() => document.querySelectorAll('#moDashKpis .pa-metric').length > 0, { timeout: 10000 }).catch(() => {});
  check('overview loaded data via API', apiCalls.includes('overview') || apiCalls.includes('dashboard'), apiCalls.join(','));

  // Each tab: click, pane visible, API action fired.
  for (const tab of Object.keys(TAB_API)) {
    apiCalls.length = 0;
    await page.click(`.mo-tab[data-tab="${tab}"]`);
    await page.waitForTimeout(900);
    const paneVisible = await page.evaluate(name => {
      const p = document.getElementById('moTab-' + name);
      return !!p && !p.classList.contains('mo-hidden');
    }, tab);
    const active = await page.evaluate(name => {
      const b = document.querySelector(`.mo-tab[data-tab="${name}"]`);
      return b && b.classList.contains('is-active');
    }, tab);
    check(`tab ${tab}: pane visible + active`, paneVisible && active);
    const expected = Array.isArray(TAB_API[tab]) ? TAB_API[tab] : [TAB_API[tab]];
    check(`tab ${tab}: API action '${expected.join("/")}' requested`, expected.some(a => apiCalls.includes(a)), apiCalls.join(','));
  }

  // Replies row actions: fabricate one ordinary new reply and verify the
  // action controls form a stable non-overlapping 2x2 grid at common widths.
  const replyFixture = {
    success: true,
    sync: { initialized: true, last_success: '2026-01-01 00:00:00', last_error: null },
    replies: [{
      id: 912001,
      gmail_internal_date: '2026-01-01 12:00:00',
      contact_name: 'Layout Fixture',
      org_name: 'Fixture Dental',
      from_name: 'Layout Fixture',
      from_email: 'fixture@example.com',
      subject: 'Re: Campaign',
      snippet: 'Reply snippet',
      classification: 'human',
      review_status: 'new',
      reviewed_by: null,
      campaign_name: 'Fixture Campaign',
      contact_id: 123,
      gmail_url: 'https://mail.google.com/mail/u/0/#inbox/fixture',
      suppressed_email: null,
      ambiguous: 0,
      matched_via: 'contact_email',
    }],
  };
  await page.route('**/api/marketing-admin.php?action=replies*', r => r.fulfill({
    status: 200, contentType: 'application/json', body: JSON.stringify(replyFixture),
  }));
  await page.click('.mo-tab[data-tab="replies"]');
  await page.waitForSelector('.mo-reply-actions .mo-btn', { timeout: 8000 });
  async function measureReplyActions(width) {
    await page.setViewportSize({ width, height: 900 });
    await page.waitForTimeout(150);
    return page.evaluate(() => {
      const host = document.querySelector('.mo-reply-actions');
      if (!host) return { missing: true };
      const items = Array.from(host.children).filter(el => el.classList && el.classList.contains('mo-btn'));
      const boxes = items.map(el => {
        const r = el.getBoundingClientRect();
        return { text: el.textContent.trim(), x: r.x, y: r.y, width: r.width, height: r.height, right: r.right, bottom: r.bottom };
      });
      const cs = getComputedStyle(host);
      const td = host.closest('td');
      const table = host.closest('table');
      const overlaps = [];
      for (let i = 0; i < boxes.length; i++) for (let j = i + 1; j < boxes.length; j++) {
        const a = boxes[i], b = boxes[j];
        if (a.x < b.right && b.x < a.right && a.y < b.bottom && b.y < a.bottom) overlaps.push([a.text, b.text]);
      }
      return {
        missing: false,
        display: cs.display,
        columns: cs.gridTemplateColumns.split(' ').filter(Boolean).length,
        gap: parseFloat(cs.columnGap),
        count: boxes.length,
        texts: boxes.map(b => b.text),
        widths: boxes.map(b => b.width),
        cellWidth: td ? td.getBoundingClientRect().width : 0,
        tableOverflow: table ? table.scrollWidth - table.clientWidth : 0,
        overlaps,
        positionsOk: boxes.length >= 4 &&
          Math.abs(boxes[0].x - boxes[2].x) < 1 &&
          Math.abs(boxes[1].x - boxes[3].x) < 1 &&
          Math.abs(boxes[0].y - boxes[1].y) < 1 &&
          Math.abs(boxes[2].y - boxes[3].y) < 1 &&
          boxes[1].x > boxes[0].x && boxes[2].y > boxes[0].y,
      };
    });
  }
  for (const width of [1440, 1024, 768, 640]) {
    const m = await measureReplyActions(width);
    const widthsConsistent = m.widths && m.widths.length >= 4 && Math.max(...m.widths) - Math.min(...m.widths) < 1;
    check(`reply actions 2x2 grid at ${width}px`, !m.missing && m.display === 'grid' && m.columns === 2 &&
      m.count === 4 && m.positionsOk && widthsConsistent && m.gap >= 5 && m.cellWidth >= 218 &&
      m.overlaps.length === 0, JSON.stringify(m).slice(0, 300));
    check(`reply actions expected controls at ${width}px`, m.texts && m.texts.join('|') === 'Prospect|Gmail|Mark reviewed|Dismiss', (m.texts || []).join('|'));
  }
  await page.unroute('**/api/marketing-admin.php?action=replies*');
  await page.setViewportSize({ width: 1440, height: 900 });

  // API failure surfaces a visible error.
  await page.route('**/api/marketing-admin.php*', r => r.fulfill({
    status: 500, contentType: 'application/json',
    body: JSON.stringify({ success: false, error: 'simulated failure' }),
  }));
  apiCalls.length = 0;
  await page.click('.mo-tab[data-tab="prospects"]');
  await page.waitForTimeout(1200);
  const errShown = await page.evaluate(() => {
    const e = document.getElementById('moGlobalError');
    return !!e && !e.classList.contains('mo-hidden') && e.textContent.trim().length > 0;
  });
  check('API failure shows visible error message', errShown);
  await page.unroute('**/api/marketing-admin.php*');

  // Sending safeguards still displayed as disabled.
  const banner = await page.evaluate(() => {
    const b = document.getElementById('moSendingBanner');
    return b ? b.textContent.trim() : '';
  });
  check('sending banner present', banner.length > 0, banner.slice(0, 80));

  await callHelper(page, 'set_session_flag', { flag: 'MARKETING_OUTREACH', value: false }).catch(() => {});
  await callHelper(page, 'set_session_flag', { flag: 'MARKETING_CRM_READS', value: false }).catch(() => {});
  await browser.close();
  const failed = results.filter(r => !r.pass);
  console.log(`\n${results.length - failed.length} passed, ${failed.length} failed`);
  process.exit(failed.length ? 1 : 0);
})();
