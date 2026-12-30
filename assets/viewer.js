/*
 * RARL slide viewer. Fetches scrambled pages from slide.php and paints them on
 * <canvas>: no file, no image element, no selectable text. Landscape talks show
 * one slide at a time; portrait documents scroll.
 */
(function () {
  'use strict';

  function Viewer(root) {
    var cfg = JSON.parse(root.dataset.viewer), key = Uint8Array.from(atob(cfg.key), function (c) { return c.charCodeAt(0); });
    root.removeAttribute('data-viewer');
    var $ = function (s) { return root.querySelector(s); };
    var stage = $('.sv-stage'), pages = $('.sv-pages'), msg = $('.sv-msg'), grid = $('.sv-grid'), seek = $('.sv-seek'), count = $('.sv-count');
    var scroll = cfg.h > cfg.w, cur = 0, cache = new Map(), wanted = 0, note;
    root.classList.toggle('sv-scroll', scroll);

    // One page as an ImageBitmap; a failed request is retried once, then reported.
    function load(n, small, retry) {
      return fetch(cfg.src + '&p=' + n + (small ? '&s=1' : ''), {headers: {'X-RARL-Viewer': '1'}, credentials: 'same-origin', cache: 'no-store'})
        .then(function (r) {
          if (r.status === 403) { var e = new Error('expired'); e.expired = true; throw e; }
          if (!r.ok) throw new Error('HTTP ' + r.status);
          return r.arrayBuffer();
        })
        .then(function (buf) {
          var b = new Uint8Array(buf);
          for (var i = 0; i < b.length; i++) b[i] ^= key[i & 31];
          return createImageBitmap(new Blob([b], {type: 'image/jpeg'}));
        })
        .catch(function (e) {
          if (e.expired || retry) throw e;
          return new Promise(function (ok) { setTimeout(ok, 700); }).then(function () { return load(n, small, true); });
        });
    }
    function paint(canvas, bmp) { canvas.width = bmp.width; canvas.height = bmp.height; canvas.getContext('2d').drawImage(bmp, 0, 0); }
    function fail(e) {
      msg.textContent = e.expired ? 'This page has been open for a while. Reload it to keep reading.' : 'This ' + cfg.unit.toLowerCase() + ' could not be loaded. Check your connection and try again.';
    }
    // Slides are kept for a few steps either way, so going back and forth is instant.
    function get(n) {
      if (!cache.has(n)) {
        var p = load(n); cache.set(n, p);
        p.catch(function () { cache.delete(n); });
        cache.forEach(function (v, k) { if (Math.abs(k - n) > 4) { cache.delete(k); v.then(function (b) { b.close(); }, function () {}); } });
      }
      return cache.get(n);
    }

    // Where this reader stopped, kept in their own browser only.
    var PLACE = 'rarl-reading';
    function places() { try { return JSON.parse(localStorage.getItem(PLACE)) || {}; } catch (e) { return {}; } }
    function keep(n) {
      if (!cfg.id) return;
      try {
        var all = places(), ids;
        if (n > 1 && n < cfg.pages) all[cfg.id] = [n, Date.now()]; else delete all[cfg.id];
        ids = Object.keys(all).sort(function (a, b) { return all[b][1] - all[a][1]; });
        ids.slice(60).forEach(function (k) { delete all[k]; });
        localStorage.setItem(PLACE, JSON.stringify(all));
      } catch (e) {}
    }
    var saved = places()[cfg.id], from = saved && saved[0] > 1 && saved[0] < cfg.pages ? saved[0] : 1;

    function mark(n) {
      if (cur) { keep(n); if (note) note.remove(); }
      cur = n; seek.value = n; seek.style.setProperty('--at', (cfg.pages > 1 ? (n - 1) / (cfg.pages - 1) * 100 : 100) + '%');
      seek.setAttribute('aria-valuetext', cfg.unit + ' ' + n + ' of ' + cfg.pages);
      count.textContent = n + ' / ' + cfg.pages;
      $('[data-act=prev]').disabled = n <= 1; $('[data-act=next]').disabled = n >= cfg.pages;
      grid.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-current', b.dataset.n == n ? 'true' : 'false'); });
    }

    var single;
    function show(n) {
      n = Math.max(1, Math.min(cfg.pages, n));
      if (scroll) { var el = pages.children[n - 1]; pages.scrollTo({top: el.offsetTop - pages.offsetTop - 14}); mark(n); return; }
      if (n === cur) return;
      mark(n); wanted = n;
      var slow = setTimeout(function () { if (wanted === n) msg.textContent = 'Loading…'; }, 250);
      get(n).then(function (bmp) {
        clearTimeout(slow);
        if (wanted !== n) return;
        paint(single, bmp); single.setAttribute('aria-label', cfg.unit + ' ' + n + ' of ' + cfg.pages); msg.textContent = '';
        [n + 1, n + 2, n - 1].forEach(function (k) { if (k >= 1 && k <= cfg.pages) get(k).catch(function () {}); });
      }).catch(function (e) { clearTimeout(slow); if (wanted === n) { single.width = single.width; fail(e); cur = 0; } });
    }

    if (scroll) {
      for (var n = 1; n <= cfg.pages; n++) {
        var d = document.createElement('div'); d.className = 'sv-page'; d.dataset.n = n;
        d.setAttribute('role', 'img'); d.setAttribute('aria-label', cfg.unit + ' ' + n + ' of ' + cfg.pages); pages.appendChild(d);
      }
      // Only pages near the screen hold a picture, so long documents stay light.
      var near = new IntersectionObserver(function (es) {
        es.forEach(function (e) {
          var el = e.target;
          if (!e.isIntersecting) { el.textContent = ''; el._on = false; return; }
          if (el._on) return; el._on = true;
          load(+el.dataset.n).then(function (b) { msg.textContent = ''; if (!el._on) return; var c = document.createElement('canvas'); paint(c, b); b.close(); el.replaceChildren(c); }).catch(function (e) { el._on = false; fail(e); });
        });
      }, {root: pages, rootMargin: '900px 0px'});
      Array.prototype.forEach.call(pages.children, function (el) { near.observe(el); });
      pages.addEventListener('scroll', function () {
        var mid = pages.scrollTop + pages.clientHeight / 2, at = 1;
        Array.prototype.forEach.call(pages.children, function (el, i) { if (el.offsetTop - pages.offsetTop <= mid) at = i + 1; });
        if (at !== cur) mark(at);
      }, {passive: true});
      mark(1);
      if (from > 1) requestAnimationFrame(function () { show(from); carryOn(); });
    } else {
      single = document.createElement('canvas'); single.setAttribute('role', 'img'); single.width = cfg.w; single.height = cfg.h; pages.appendChild(single);
      show(from);
      if (from > 1) carryOn();
    }
    function carryOn() {
      note = document.createElement('div'); note.className = 'sv-note';
      note.innerHTML = '<span></span><button type="button">Start again</button>';
      note.firstChild.textContent = 'You were on ' + cfg.unit.toLowerCase() + ' ' + from;
      note.lastChild.onclick = function () { show(1); keep(1); note.remove(); root.focus({preventScroll: true}); };
      stage.appendChild(note);
      setTimeout(function () { note.remove(); }, 9000);
    }

    // ── Overview ──
    var thumbs;
    function toggleGrid(open) {
      if (open && !thumbs) {
        thumbs = new IntersectionObserver(function (es) {
          es.forEach(function (e) { if (!e.isIntersecting) return; thumbs.unobserve(e.target); load(+e.target.dataset.n, true).then(function (b) { paint(e.target.firstChild, b); b.close(); }).catch(function () {}); });
        }, {root: grid, rootMargin: '200px'});
        for (var i = 1; i <= cfg.pages; i++) {
          var b = document.createElement('button'), c = document.createElement('canvas'), s = document.createElement('span');
          b.type = 'button'; b.dataset.n = i; b.setAttribute('aria-label', cfg.unit + ' ' + i); b.setAttribute('aria-current', i === cur ? 'true' : 'false');
          c.width = cfg.w > cfg.h ? 320 : 226; c.height = 320 * cfg.h / cfg.w * (c.width / 320); s.textContent = i;
          b.append(c, s); grid.appendChild(b); thumbs.observe(b);
        }
      }
      grid.hidden = !open;
      $('[data-act=grid]').setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) (grid.querySelector('[aria-current=true]') || grid.firstChild).focus();
    }
    grid.addEventListener('click', function (e) { var b = e.target.closest('button'); if (!b) return; toggleGrid(false); show(+b.dataset.n); root.focus({preventScroll: true}); });

    // ── Full screen (iPhone has none for page elements, so the viewer fills the window there) ──
    function isMax() { return document.fullscreenElement === root || root.classList.contains('sv-max'); }
    function max(on) {
      if (on && root.requestFullscreen) { root.requestFullscreen().catch(function () { cssMax(true); }); return; }
      if (!on && document.fullscreenElement) { document.exitFullscreen(); return; }
      cssMax(on);
    }
    function cssMax(on) { root.classList.toggle('sv-max', on); document.body.style.overflow = on ? 'hidden' : ''; icon(); }
    function icon() { var b = $('[data-act=full]'), on = isMax(); b.firstChild.className = 'fa-solid ' + (on ? 'fa-compress' : 'fa-expand'); b.title = on ? 'Exit full screen' : 'Full screen'; b.setAttribute('aria-label', b.title); }
    document.addEventListener('fullscreenchange', icon);

    // ── Controls ──
    var acts = {prev: function () { show(cur - 1); }, next: function () { show(cur + 1); }, grid: function () { toggleGrid(grid.hidden); }, full: function () { max(!isMax()); }};
    root.addEventListener('click', function (e) { var b = e.target.closest('[data-act]'); if (b) acts[b.dataset.act](); });
    seek.addEventListener('input', function () { show(+seek.value); });
    root.addEventListener('keydown', function (e) {
      if (e.ctrlKey || e.metaKey || e.altKey) return;
      var k = e.key, onSeek = e.target === seek, onButton = e.target.closest('button,a');
      if (k === 'Escape') { if (!grid.hidden) toggleGrid(false); else if (root.classList.contains('sv-max')) cssMax(false); return; }
      if (k === 'f' || k === 'F') { acts.full(); return; }
      if (!grid.hidden || onSeek) return;
      var step = {ArrowRight: 1, PageDown: 1, ArrowLeft: -1, PageUp: -1}[k];
      if (k === ' ' && !onButton) step = e.shiftKey ? -1 : 1;
      if (step) { e.preventDefault(); show(cur + step); }
      else if (k === 'Home') { e.preventDefault(); show(1); }
      else if (k === 'End') { e.preventDefault(); show(cfg.pages); }
      else if (scroll && (k === 'ArrowDown' || k === 'ArrowUp')) { e.preventDefault(); pages.scrollBy({top: k === 'ArrowDown' ? 90 : -90}); }
    });
    if (!scroll) {
      var x0 = null, y0;
      stage.addEventListener('touchstart', function (e) { x0 = e.touches.length === 1 ? e.touches[0].clientX : null; y0 = e.touches[0].clientY; }, {passive: true});
      stage.addEventListener('touchend', function (e) {
        if (x0 === null) return;
        var dx = e.changedTouches[0].clientX - x0, dy = e.changedTouches[0].clientY - y0; x0 = null;
        if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy) * 1.5) show(cur + (dx < 0 ? 1 : -1));
      }, {passive: true});
    }

    ['contextmenu', 'dragstart', 'selectstart', 'copy'].forEach(function (t) { root.addEventListener(t, function (e) { e.preventDefault(); }); });
  }

  document.querySelectorAll('[data-viewer]').forEach(Viewer);
})();
