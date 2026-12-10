/**
 * Seasonal auth-page decorations - procedural & inline-SVG enhancements.
 *
 * Emitted when a seasonal theme with SVG/animated layers renders (see
 * partials/auth-background.php). Purely cosmetic and failure-safe:
 *
 *  1. Inline SVG hydration: upgrades local .svg seasonal-deco <img> elements
 *     to inline <svg> with scoped IDs so individual Christmas wreath bulbs
 *     receive randomized, asynchronous twinkle timings and pause cleanly when
 *     the browser tab is hidden.
 *  2. Snowfall layer: fetches the snowflake crystal SVGs once, clones them
 *     inline in white and soft icy-blue, and randomizes size, opacity, start
 *     position, rotation, calm fall speed, horizontal drift and delay.
 *  3. Flyby scheduler: decorations with .seasonal-deco--flyby cross slowly
 *     from beyond bottom-left to beyond upper-right (~27-30s) behind the
 *     login card, reset off-screen with no jump, and wait a randomized pause
 *     targeting one crossing every ~60-90s.
 *  4. Visibility pause & prefers-reduced-motion compliance.
 */
(function () {
  'use strict';

  var root = document.querySelector('.login-bg-seasonal');
  if (!root) return;

  var reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

  function rand(min, max) { return min + Math.random() * (max - min); }
  function pick(list) { return list[(Math.random() * list.length) | 0]; }

  /* ---------------- Inline SVG Hydration & Wreath Lights ---------------- */

  var svgTextCache = Object.create(null);

  function fetchSvgText(url) {
    if (!svgTextCache[url]) {
      svgTextCache[url] = fetch(url)
        .then(function (r) { return r.ok ? r.text() : ''; })
        .catch(function () { return ''; });
    }
    return svgTextCache[url];
  }

  function scopeSvgIds(svgMarkup, prefix) {
    var ids = [];
    svgMarkup.replace(/\bid="([^"]+)"/g, function (_, id) {
      ids.push(id);
      return _;
    });
    var out = svgMarkup;
    for (var i = 0; i < ids.length; i++) {
      var id = ids[i];
      var escaped = id.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
      out = out
        .replace(new RegExp('\\bid="' + escaped + '"', 'g'), 'id="' + prefix + id + '"')
        .replace(new RegExp('url\\(#' + escaped + '\\)', 'g'), 'url(#' + prefix + id + ')')
        .replace(new RegExp('href="#' + escaped + '"', 'g'), 'href="#' + prefix + id + '"');
    }
    return out;
  }

  function randomizeWreathLights(svgEl) {
    var bulbs = svgEl.querySelectorAll('.wreath-light');
    for (var i = 0; i < bulbs.length; i++) {
      var dur = rand(2.0, 4.9);
      var del = -rand(0, dur * 1.4);
      bulbs[i].style.setProperty('--d', dur.toFixed(2) + 's');
      bulbs[i].style.setProperty('--t', del.toFixed(2) + 's');
    }
  }

  function hydrateSvgDecorations() {
    var imgs = root.querySelectorAll('img.seasonal-deco');
    var parser = typeof DOMParser !== 'undefined' ? new DOMParser() : null;
    if (!parser) return Promise.resolve();

    var tasks = [];
    imgs.forEach(function (img, idx) {
      var src = img.getAttribute('src') || '';
      if (src.indexOf('.svg') === -1) return;
      tasks.push(fetchSvgText(src).then(function (raw) {
        if (!raw || raw.indexOf('<svg') === -1) return;
        var scoped = scopeSvgIds(raw, 'sdi' + idx + '_');
        var doc = parser.parseFromString(scoped, 'image/svg+xml');
        var svg = doc.querySelector('svg');
        if (!svg || doc.querySelector('parsererror')) return;
        // Strip any width/height attributes so CSS width + height:auto govern sizing
        svg.removeAttribute('width');
        svg.removeAttribute('height');
        svg.setAttribute('class', img.className);
        svg.setAttribute('style', img.getAttribute('style') || '');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        randomizeWreathLights(svg);
        if (img.parentNode) img.parentNode.replaceChild(svg, img);
      }));
    });
    return Promise.all(tasks);
  }

  /* ---------------- Snowfall ---------------- */

  function snowflakeCount() {
    var w = window.innerWidth;
    if (w >= 1100) return Math.round(rand(38, 48));   // desktop: 35-50 target
    if (w >= 700) return Math.round(rand(22, 30));    // tablet
    return Math.round(rand(13, 18));                  // mobile
  }

  function buildSnow(container) {
    if (reducedMotion.matches) return;
    var cfg;
    try { cfg = JSON.parse(container.getAttribute('data-snow') || '{}'); }
    catch (e) { return; }
    var urls = (cfg.assets || []).filter(function (u) { return typeof u === 'string' && u; });
    if (!urls.length) return;
    var colors = (cfg.colors && cfg.colors.length)
      ? cfg.colors
      : ['#ffffff', '#93c5fd', '#7dd3fc', '#60a5fa'];

    Promise.all(urls.map(fetchSvgText)).then(function (texts) {
      var designs = texts.filter(function (t) { return t && t.indexOf('<svg') !== -1; });
      if (!designs.length || reducedMotion.matches) return;

      var maxAllowed = Math.round((cfg.count || 42) * 1.2);
      var count = Math.min(snowflakeCount(), maxAllowed);
      var frag = document.createDocumentFragment();

      for (var i = 0; i < count; i++) {
        // Keep most snowflakes relatively small and subtle, while large enough
        // for crystal branches to read cleanly on the winter background.
        var size = Math.random() < 0.74 ? rand(17, 26) : rand(26, 35);
        var color = pick(colors);
        var isWhite = color.toLowerCase() === '#ffffff';
        var opacity = isWhite ? rand(0.68, 0.94) : rand(0.46, 0.80);
        var fallDur = rand(28, 50);

        var flake = document.createElement('span');
        flake.className = 'snowflake';
        flake.style.left = rand(0.5, 99.5).toFixed(2) + '%';
        flake.style.color = color;
        flake.style.setProperty('--s', size.toFixed(1) + 'px');
        flake.style.setProperty('--op', opacity.toFixed(2));
        flake.style.setProperty('--fd', fallDur.toFixed(2) + 's');
        flake.style.setProperty('--fdel', (-rand(0, fallDur)).toFixed(2) + 's');

        var sway = document.createElement('span');
        sway.className = 'snowflake-in';
        sway.style.setProperty('--sw', rand(14, 38).toFixed(0) + 'px');
        sway.style.setProperty('--sd', rand(7.5, 14.5).toFixed(2) + 's');
        sway.style.setProperty('--sdel', (-rand(0, 14)).toFixed(2) + 's');
        sway.style.setProperty('--sr', rand(28, 64).toFixed(1) + 's');
        sway.style.setProperty('--sdir', Math.random() < 0.5 ? 'normal' : 'reverse');
        sway.innerHTML = pick(designs);

        flake.appendChild(sway);
        frag.appendChild(flake);
      }
      container.appendChild(frag);
    }).catch(function () { /* degrade silently */ });
  }

  /* ---------------- Flyby Scheduler ---------------- */

  function initFlybys() {
    root.querySelectorAll('.seasonal-deco--flyby').forEach(function (flyer) {
      var timer = null;

      function schedule(delayMs) {
        if (timer) clearTimeout(timer);
        timer = setTimeout(cross, delayMs);
      }

      function cross() {
        timer = null;
        if (reducedMotion.matches || document.hidden || window.innerWidth <= 700) {
          schedule(20000 + Math.random() * 20000);
          return;
        }
        // ~27-30s calm diagonal crossing (within ~20-30s spec), followed by a
        // randomized 36-58s pause -> one crossing every ~63-88s.
        var dur = rand(27, 30);
        flyer.style.setProperty('--fdur', dur.toFixed(2) + 's');
        flyer.classList.add('is-crossing');
        var onEnd = function (ev) {
          if (ev.target !== flyer) return;
          flyer.removeEventListener('animationend', onEnd);
          flyer.classList.remove('is-crossing');       // already off-screen -> no jump
          schedule(rand(36, 58) * 1000);
        };
        flyer.addEventListener('animationend', onEnd);
      }

      schedule(rand(4.5, 10.5) * 1000);
    });
  }

  /* ---------------- Visibility & Reduced-Motion Guards ---------------- */

  function syncPauseState() {
    root.classList.toggle('seasonal-paused', document.hidden);
  }
  document.addEventListener('visibilitychange', syncPauseState);
  syncPauseState();

  var snow = root.querySelector('.seasonal-snow');
  if (snow) buildSnow(snow);

  hydrateSvgDecorations().then(initFlybys);
})();
