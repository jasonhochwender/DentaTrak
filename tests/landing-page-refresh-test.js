// Landing page refresh verification — local dev.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const BASE = (process.env.BASE_URL || 'http://localhost/DentaTrak').replace(/\/+$/, '');
const SHOTS = process.env.SHOT_DIR || path.join(process.env.TEMP || '/tmp', 'lp-shots');
fs.mkdirSync(SHOTS, { recursive: true });

let pass = 0, fail = 0;
const ok = (name, cond, extra = '') => {
  if (cond) { pass++; console.log('PASS', name); }
  else { fail++; console.log('FAIL', name, extra); }
};

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  const jsErrors = [];
  page.on('pageerror', e => jsErrors.push('pageerror: ' + e.message));
  page.on('console', m => {
    if (m.type() === 'error' && !/status of 401 \(Unauthorized\)/.test(m.text())) jsErrors.push('console: ' + m.text());
  });

  const resp = await page.goto(BASE + '/', { waitUntil: 'networkidle' });
  ok('page loads 200', resp && resp.status() === 200);

  // --- Section order (DOM position of the actual sections) ---
  const orderIdx = await page.evaluate(() => {
    const els = {
      problem: document.getElementById('problem'),
      howItWorks: document.getElementById('how-it-works'),
      founder: document.querySelector('section.founder'),
      capabilities: document.querySelector('section.capabilities'),
      planFeatures: document.querySelector('.plan-features'),
      pricing: document.getElementById('pricing'),
      finalCta: document.querySelector('.final-cta'),
    };
    const pos = {};
    for (const [k, el] of Object.entries(els)) {
      pos[k] = el ? [...document.querySelectorAll('section')].indexOf(el.closest('section')) : -1;
    }
    pos.removedPresent = !!(document.querySelector('section.pms') || document.querySelector('section.langs')
      || document.getElementById('already-tracking') || document.getElementById('security')
      || document.querySelector('section.mobile-dark'));
    return pos;
  });
  console.log('section order:', JSON.stringify(orderIdx));
  ok('removed standalone sections absent', orderIdx.removedPresent === false, JSON.stringify(orderIdx));
  ok('problem before how-it-works', orderIdx.problem > -1 && orderIdx.problem < orderIdx.howItWorks, JSON.stringify(orderIdx));
  ok('how-it-works before founder', orderIdx.howItWorks > -1 && orderIdx.howItWorks < orderIdx.founder, JSON.stringify(orderIdx));
  ok('founder before capabilities', orderIdx.founder > -1 && orderIdx.capabilities > -1 && orderIdx.founder < orderIdx.capabilities, JSON.stringify(orderIdx));
  ok('capabilities immediately before plan-features', orderIdx.capabilities > -1 && orderIdx.planFeatures === orderIdx.capabilities + 1, JSON.stringify(orderIdx));
  ok('plan-features immediately before pricing', orderIdx.planFeatures > -1 && orderIdx.pricing === orderIdx.planFeatures + 1, JSON.stringify(orderIdx));
  ok('pricing before final CTA', orderIdx.pricing > -1 && orderIdx.pricing < orderIdx.finalCta, JSON.stringify(orderIdx));

  const heroState = await page.evaluate(() => {
    const preview = document.querySelector('.hero .product-preview');
    const shotImg = document.querySelector('.hero img[src*="case-board"]');
    const cards = document.querySelectorAll('#demo-cases .case-card');
    const boardView = document.getElementById('demo-board-view');
    const boardRect = boardView ? boardView.getBoundingClientRect() : null;
    const previewRect = preview ? preview.getBoundingClientRect() : null;
    const cta = document.querySelector('.hero a.btn-primary');
    const terms = document.querySelector('.hero-trial-terms');
    return {
      previewFound: !!preview,
      isScreenshot: !!(preview && preview.classList.contains('product-screenshot')),
      shotImgFound: !!shotImg,
      cardCount: cards.length,
      boardVisible: !!(boardRect && boardRect.width > 500 && boardRect.height > 250),
      previewVisible: !!(previewRect && previewRect.width > 500 && previewRect.height > 250),
      ctaHref: cta ? cta.href : '',
      ctaText: cta ? cta.textContent.trim() : '',
      terms: terms ? terms.textContent.trim() : '',
    };
  });
  ok('simulated product mockup restored in hero', heroState.previewFound && !heroState.isScreenshot && heroState.previewVisible, JSON.stringify(heroState));
  ok('case-board screenshot removed from hero', !heroState.shotImgFound);
  ok('mockup board renders case cards', heroState.cardCount >= 8 && heroState.boardVisible, 'cards=' + heroState.cardCount);

  // --- Mockup interactions: Cases/Insights tabs + board/list toggle ---
  const mockupUx = await page.evaluate(async () => {
    const wait = ms => new Promise(r => setTimeout(r, ms));
    const insightsTab = document.getElementById('demo-tab-insights');
    const insightsView = document.getElementById('demo-insights');
    const casesTab = document.getElementById('demo-tab-cases');
    const casesView = document.getElementById('demo-cases');
    if (!insightsTab || !insightsView || !casesTab || !casesView) return { found: false };
    insightsTab.click();
    await wait(650);
    const insightsActive = insightsView.classList.contains('active') && insightsTab.getAttribute('aria-selected') === 'true';
    const insightsVisible = insightsView.getBoundingClientRect().height > 200;
    const metric = document.querySelector('#di-metrics .di-metric-value');
    const metricValue = metric ? parseInt(metric.textContent, 10) : -1;
    casesTab.click();
    await wait(500);
    const casesBack = casesView.classList.contains('active');
    const listBtn = document.getElementById('demo-view-list');
    const boardBtn = document.getElementById('demo-view-board');
    const listView = document.getElementById('demo-list-view');
    const boardViewEl = document.getElementById('demo-board-view');
    let listWorks = false;
    if (listBtn && boardBtn && listView && boardViewEl) {
      listBtn.click();
      await wait(300);
      listWorks = !listView.hidden && boardViewEl.hidden;
      boardBtn.click();
      await wait(300);
    }
    return { found: true, insightsActive, insightsVisible, metricValue, casesBack, listWorks, boardBack: !boardViewEl.hidden };
  });
  ok('insights tab switches views', mockupUx.found && mockupUx.insightsActive && mockupUx.insightsVisible && mockupUx.casesBack, JSON.stringify(mockupUx));
  ok('insights metrics populate', mockupUx.metricValue > 0, 'metric=' + mockupUx.metricValue);
  ok('board/list toggle works', mockupUx.listWorks && mockupUx.boardBack, JSON.stringify(mockupUx));
  ok('hero CTA is 90-day trial', /90-day/i.test(heroState.ctaText), heroState.ctaText);
  ok('hero CTA uses signup intent', /[?&]signup=1/.test(heroState.ctaHref), heroState.ctaHref);
  ok('hero trial terms visible', /no credit card|90-day/i.test(heroState.terms), heroState.terms);

  // --- Consolidated capabilities section ---
  const capInfo = await page.evaluate(() => {
    const s = document.querySelector('section.capabilities');
    if (!s) return null;
    return {
      text: s.textContent,
      items: s.querySelectorAll('.cap-item').length,
      icons: s.querySelectorAll('.cap-icon svg').length,
      secLink: s.querySelector('a.cap-link') ? s.querySelector('a.cap-link').href : '',
      heading: s.querySelector('h2') ? s.querySelector('h2').textContent.trim() : '',
    };
  });
  ok('capabilities section renders four blocks', capInfo && capInfo.items === 4, JSON.stringify(capInfo && { items: capInfo.items }));
  ok('capabilities heading correct', capInfo && /Designed for your dental practice/i.test(capInfo.heading), capInfo && capInfo.heading);
  ok('capabilities blocks have icons', capInfo && capInfo.icons === 4, 'icons=' + (capInfo && capInfo.icons));
  ok('capabilities names Open Dental integration', capInfo && /Open Dental/i.test(capInfo.text));
  ok('scanner availability qualified as in development', capInfo && /in development/i.test(capInfo.text));
  ok('security link points to security page', capInfo && /\/security|hipaa/i.test(capInfo.secLink), capInfo && capInfo.secLink);
  ok('multilingual support copy present', capInfo && /preferred language/i.test(capInfo.text));
  ok('flexible access copy present', capInfo && /computer, tablet, or phone/i.test(capInfo.text));

  // --- Demo differentiators in the product demonstration ---
  const dpInfo = await page.evaluate(() => {
    const strip = document.querySelector('.demo-points');
    if (!strip) return null;
    const items = [...strip.querySelectorAll('.dp-item')].map(i => i.textContent);
    return { count: items.length, text: strip.textContent, items };
  });
  ok('demo-points strip renders four differentiators', dpInfo && dpInfo.count === 4, 'count=' + (dpInfo && dpInfo.count));
  ok('demo-points covers appointment risk', dpInfo && /appointment.risk/i.test(dpInfo.text));
  ok('demo-points covers lab acknowledgement/handoff', dpInfo && /acknowledged|handoff/i.test(dpInfo.text));
  ok('demo-points covers case history', dpInfo && /status changes|whole case/i.test(dpInfo.text));
  ok('demo-points lab comparison plan-qualified', dpInfo && /Control and Scale/i.test(dpInfo.text));

  // --- Plan features before pricing ---
  const pfBeforePricing = await page.evaluate(() => {
    const secs = [...document.querySelectorAll('section')];
    const pf = secs.findIndex(s => /Plan features|Compare plans/i.test(s.textContent) && s.querySelector('.plan-compare, table'));
    const pr = secs.findIndex(s => s.id === 'pricing' || /Choose your plan|Simple pricing/i.test(s.textContent));
    return { pf, pr };
  });
  ok('plan-features section exists before pricing', pfBeforePricing.pf > -1 && pfBeforePricing.pf < pfBeforePricing.pr, JSON.stringify(pfBeforePricing));

  // --- No Recommendations in marketing feature lists ---
  const mktText = await page.evaluate(() => {
    const pf = document.querySelector('.plan-features, section:has(.plan-compare)');
    const pricing = document.getElementById('pricing');
    return { pf: pf ? pf.textContent : '', pricing: pricing ? pricing.textContent : '' };
  });
  ok('no Recommendations row in plan comparison', !/Recommendations/i.test(mktText.pf));
  ok('no Recommendations in pricing card list', !/Recommendations/i.test(mktText.pricing));
  ok('scanner pricing qualified as in development', /scan import \(in development\)/i.test(mktText.pricing));
  ok('scanner comparison qualified as in development', /Scanner integrations[\s\S]*In development/i.test(mktText.pf));

  // --- Insights preview content ---
  const insSection = await page.evaluate(() => {
    const s = [...document.querySelectorAll('section')].find(x => /Practice and Lab Insights|Insights that/.test(x.textContent) && x.querySelector('h2'));
    return s ? s.textContent.slice(0, 2000) : '';
  });
  ok('insights copy mentions lab comparisons/trends when shown', insSection === '' || /lab|trend|turnaround/i.test(insSection));

  await page.goto(BASE + '/login.php?signup=1', { waitUntil: 'networkidle' });
  const signupEntry = await page.evaluate(() => ({
    heading: document.querySelector('.login-card-header h2')?.textContent.trim() || '',
    emailVisible: getComputedStyle(document.getElementById('emailEntryForm')).display !== 'none',
    toggleVisible: getComputedStyle(document.querySelector('.email-signin-toggle')).display !== 'none',
    disclaimer: document.querySelector('.login-disclaimer')?.textContent.trim() || '',
  }));
  ok('signup mode uses trial registration heading', /90-day free trial/i.test(signupEntry.heading), signupEntry.heading);
  ok('signup mode shows email registration entry', signupEntry.emailVisible && !signupEntry.toggleVisible, JSON.stringify(signupEntry));
  ok('signup mode uses account-creation disclaimer', /creating an account/i.test(signupEntry.disclaimer), signupEntry.disclaimer);
  await page.goto(BASE + '/login.php', { waitUntil: 'networkidle' });
  const normalEntry = await page.evaluate(() => ({
    heading: document.querySelector('.login-card-header h2')?.textContent.trim() || '',
    emailVisible: getComputedStyle(document.getElementById('emailEntryForm')).display !== 'none',
    toggleVisible: getComputedStyle(document.querySelector('.email-signin-toggle')).display !== 'none',
  }));
  ok('generic login mode preserved', normalEntry.heading === 'Welcome to DentaTrak' && !normalEntry.emailVisible && normalEntry.toggleVisible, JSON.stringify(normalEntry));
  await page.goto(BASE + '/', { waitUntil: 'networkidle' });

  // --- No JS errors so far ---
  ok('no JS errors on desktop', jsErrors.length === 0, jsErrors.slice(0, 3).join('; '));

  await page.screenshot({ path: path.join(SHOTS, 'desktop-top.png'), fullPage: false });
  await page.evaluate(() => document.querySelector('.plan-features')?.scrollIntoView());
  await page.waitForTimeout(600);
  await page.screenshot({ path: path.join(SHOTS, 'plan-features.png') });

  // --- Responsive widths ---
  for (const w of [320, 390, 768]) {
    await page.setViewportSize({ width: w, height: 844 });
    await page.goto(BASE + '/', { waitUntil: 'networkidle' });
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    ok(`no horizontal overflow at ${w}px`, overflow <= 1, `overflow=${overflow}px`);
    // check comparison table scrolls intentionally
    const scrollable = await page.evaluate(() => {
      const sc = document.querySelector('.plan-compare-scroll');
      return sc ? sc.scrollWidth > sc.clientWidth || getComputedStyle(sc).overflowX === 'auto' : false;
    });
    if (w <= 768) ok(`plan table scrollable at ${w}px`, scrollable);
  }
  await page.setViewportSize({ width: 390, height: 844 });
  await page.evaluate(() => document.querySelector('.comparison, section:has(table)')?.scrollIntoView());
  await page.waitForTimeout(400);
  await page.screenshot({ path: path.join(SHOTS, 'mobile-comparison.png') });
  await page.evaluate(() => window.scrollTo(0, 0));

  // --- Locales ---
  const locales = ['de-DE', 'es-ES', 'fr-FR', 'fr-CA', 'it-IT', 'ko-KR', 'pt-BR', 'ru-RU'];
  for (const loc of locales) {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(BASE + '/?lang=' + loc, { waitUntil: 'networkidle' });
    const txt = await page.evaluate(() => document.body.textContent);
    ok(`${loc}: page renders`, txt.length > 4000, `len=${txt.length}`);
    // no raw translation keys visible
    ok(`${loc}: no raw marketing.* keys`, !/marketing\.(capabilities|demo_points|insights_section|plan_features)\./.test(txt));
  }

  ok('no JS errors overall', jsErrors.length === 0, jsErrors.slice(0, 5).join('; '));
  await browser.close();
  console.log(`\n${pass} passed, ${fail} failed`);
  process.exit(fail ? 1 : 0);
})();
