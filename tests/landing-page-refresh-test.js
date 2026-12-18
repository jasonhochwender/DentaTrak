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
    const pick = sel => { const el = document.querySelector(sel); return el ? el.compareDocumentPosition : null; };
    const els = {
      insights: [...document.querySelectorAll('section h2')].find(h => /insights/i.test(h.textContent))?.closest('section'),
      pms: [...document.querySelectorAll('section h2')].find(h => /practice software and digital scanners/i.test(h.textContent))?.closest('section'),
      langs: document.querySelector('section.langs'),
      compare: document.getElementById('already-tracking'),
      planFeatures: document.querySelector('.plan-features'),
      pricing: document.getElementById('pricing'),
      finalCta: document.querySelector('.final-cta'),
    };
    const pos = {};
    for (const [k, el] of Object.entries(els)) {
      pos[k] = el ? [...document.querySelectorAll('section')].indexOf(el.closest('section')) : -1;
    }
    return pos;
  });
  console.log('section order:', JSON.stringify(orderIdx));
  // insights/pms sections are flag-gated (LANDING_SHOW_INSIGHTS / _PMS) and
  // may be absent; only assert their relative order when both render.
  ok('insights before integrations (when shown)', orderIdx.insights === -1 || orderIdx.pms === -1 || orderIdx.insights < orderIdx.pms, JSON.stringify(orderIdx));
  ok('integrations before languages (when shown)', orderIdx.pms === -1 || orderIdx.pms < orderIdx.langs, JSON.stringify(orderIdx));
  ok('languages immediately before plan-features', orderIdx.langs > -1 && orderIdx.planFeatures === orderIdx.langs + 1, JSON.stringify(orderIdx));
  ok('plan-features immediately before pricing', orderIdx.planFeatures > -1 && orderIdx.pricing === orderIdx.planFeatures + 1, JSON.stringify(orderIdx));
  ok('comparison immediately before final CTA', orderIdx.compare > -1 && orderIdx.finalCta === orderIdx.compare + 1, JSON.stringify(orderIdx));

  const heroState = await page.evaluate(() => {
    const img = document.querySelector('.product-screenshot img');
    const cta = document.querySelector('.hero a.btn-primary');
    const terms = document.querySelector('.hero-trial-terms');
    const imgRect = img ? img.getBoundingClientRect() : null;
    return {
      imgFound: !!img,
      imgLoaded: !!(img && img.complete && img.naturalWidth >= 1000),
      imgVisible: !!(imgRect && imgRect.width > 500 && imgRect.height > 250),
      src: img ? (img.currentSrc || img.src) : '',
      alt: img ? img.alt : '',
      ctaHref: cta ? cta.href : '',
      ctaText: cta ? cta.textContent.trim() : '',
      terms: terms ? terms.textContent.trim() : '',
    };
  });
  ok('authentic product screenshot present', heroState.imgFound && heroState.src.includes('dentatrak-case-board.webp'), heroState.src);
  ok('product screenshot loads visibly', heroState.imgLoaded && heroState.imgVisible, JSON.stringify(heroState));
  ok('product screenshot has descriptive alt text', /case board|workflow/i.test(heroState.alt), heroState.alt);
  ok('hero CTA is 90-day trial', /90-day/i.test(heroState.ctaText), heroState.ctaText);
  ok('hero CTA uses signup intent', /[?&]signup=1/.test(heroState.ctaHref), heroState.ctaHref);
  ok('hero trial terms visible', /no credit card|90-day/i.test(heroState.terms), heroState.terms);

  // --- Checkmarks visible without depending on reveal animation ---
  const ck = await page.evaluate(() => {
    const paths = [...document.querySelectorAll('.cmp-ck-path')];
    return paths.map(p => {
      const cs = getComputedStyle(p);
      const r = p.getBoundingClientRect();
      return { dash: cs.strokeDashoffset, stroke: cs.stroke, w: r.width, h: r.height };
    });
  });
  const ckVisible = ck.filter(c => parseFloat(c.dash) === 0 && c.stroke !== 'none' && c.w > 2 && c.h > 2);
  ok('all comparison checkmarks drawn & visible', ck.length === 6 && ckVisible.length === 6, JSON.stringify(ck.slice(0, 2)) + ` total=${ck.length} vis=${ckVisible.length}`);

  // --- Integrations copy ---
  const pmsText = await page.evaluate(() => {
    const s = document.querySelector('section.pms');
    return s ? s.textContent : '';
  });
  ok('integrations heading updated', /Scanner import is in development/i.test(pmsText));
  ok('scanner platforms named as roadmap', /Primescan \/ DS Core/i.test(pmsText) && /Medit Link/i.test(pmsText));
  ok('Open Dental mentioned', /Open Dental/i.test(pmsText));
  ok('no TRIOS/SHINING claims', !/TRIOS|SHINING 3D/i.test(pmsText));
  ok('scanner availability qualified as in development', /in development/i.test(pmsText));

  // --- Languages flags ---
  const langInfo = await page.evaluate(() => {
    const s = [...document.querySelectorAll('section')].find(x => /speaks your team/i.test(x.textContent));
    if (!s) return null;
    const flags = s.querySelectorAll('.lang-flag, [class*="flag"], .lang-item svg, .lang-item img');
    const items = s.querySelectorAll('.lang-item, .lang-chip, li');
    return { flags: flags.length, items: items.length };
  });
  console.log('languages:', JSON.stringify(langInfo));
  ok('language flag indicators present', langInfo && langInfo.flags >= 8, JSON.stringify(langInfo));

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
    const hasFlags = await page.evaluate(() => document.querySelectorAll('.lang-flag, [class*="flag"]').length);
    ok(`${loc}: page renders + flags`, txt.length > 5000 && hasFlags >= 8, `len=${txt.length} flags=${hasFlags}`);
    // no raw translation keys visible
    ok(`${loc}: no raw marketing.* keys`, !/marketing\.(pms|insights_section|plan_features|languages)\./.test(txt));
  }

  ok('no JS errors overall', jsErrors.length === 0, jsErrors.slice(0, 5).join('; '));
  await browser.close();
  console.log(`\n${pass} passed, ${fail} failed`);
  process.exit(fail ? 1 : 0);
})();
