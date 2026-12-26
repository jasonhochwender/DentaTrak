'use strict';
// Runs the real region-change handler from baa-acceptance.php against stubs.
// Regression: picking a US state (or a Mexican one) switched the form to
// Canada, hid the governing agreement and made signup impossible.
// No browser or database. Run: node tests/signup-region-test.js
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const page = fs.readFileSync(path.join(__dirname, '../baa-acceptance.php'), 'utf8').replace(/\r\n/g, '\n');
const start = page.indexOf("regionSelect.addEventListener('change'");
const end = page.indexOf('\n            });', start);
assert.ok(start > 0 && end > start, 'region handler found');
const source = page.slice(start, end) + '\n            });';

function change(country, region) {
  const calls = [];
  let handler = null;
  const regionSelect = { value: region, addEventListener: (type, fn) => { if (type === 'change') handler = fn; } };
  const window = { location: { search: '?new=1' } };
  new Function('regionSelect', 'countrySelect', 'applyCountry', 'window', 'URLSearchParams', source)(
    regionSelect, { value: country }, (...args) => calls.push(args), window, URLSearchParams);
  handler.call(regionSelect);
  return { calls, region: regionSelect.value, search: window.location.search };
}

for (const [country, region] of [['US', 'GA'], ['US', 'TX'], ['US', 'CA'], ['US', 'AL'], ['MX', 'JAL']]) {
  const r = change(country, region);
  assert.deepEqual(r.calls, [], `${country}/${region} must not re-render the form`);
  assert.equal(r.region, region, `${country}/${region} stays selected`);
  assert.equal(r.search, '?new=1', `${country}/${region} must not reload`);
  console.log(`PASS ${country}/${region} leaves the form alone`);
}
for (const region of ['ON', 'QC']) {
  const r = change('CA', region);
  const q = new URLSearchParams(r.search);
  assert.deepEqual([q.get('country'), q.get('region'), q.get('new')], ['CA', region, '1']);
  console.log(`PASS CA/${region} reloads for its own agreement`);
}
console.log('7 passed');
