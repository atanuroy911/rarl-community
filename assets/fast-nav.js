/*
 * RARL — pages that feel instant.
 * When someone points at (or touches) a link, that page is fetched before the
 * click lands. Chrome and Edge do it themselves (speculation rules); Safari and
 * Firefox get it from the service worker (sw.js). Anything unsupported simply
 * loads the normal way.
 *
 * Only pages on the lists below are fetched early: they are safe to open twice.
 * Never add one that counts views, signs someone out, uses up a link, or sends
 * a file. data-no-fast on a link switches it off for that link.
 */
(function () {
  var PUBLIC = /^(|index|events|community|resources|videos|publications|people|directory|partners|speaker|dashboard|membership|profile|search|register)$/;
  var ADMIN = /^(|index|events|members|certificates|community|people|sections|talks|speakers|resources|videos|publications|newsletter|settings|partnerships|plans|standing|id-cards|templates|inbox|email-queue)$/;
  // Links that download a file or carry somebody's personal token.
  var SKIP_QUERY = /[?&](ics|guest|invite|k|ajax|export|qr|dl|thumb|panel|count|action|logged_out)=/;
  var KEEP_MS = 30000, HOVER_MS = 65, MAX = 2;
  var root = new URL(document.currentScript.dataset.root || './', location.href).pathname;
  var recent = {}, rules = [];

  function wanted(a) {
    if (!a || !a.href || a.hasAttribute('download') || a.hasAttribute('data-no-fast') || a.hasAttribute('data-confirm') || (a.target && a.target !== '_self')) return null;
    var u = new URL(a.href);
    if (u.origin !== location.origin || u.pathname.indexOf(root) !== 0 || SKIP_QUERY.test(u.search)) return null;
    if (u.pathname === location.pathname && u.search === location.search) return null;
    var page = u.pathname.slice(root.length), admin = page.indexOf('admin/') === 0;
    if (admin) page = page.slice(6);
    page = page.replace(/\.php$/, '');
    // In the admin only the side menu is fetched early, and only from the admin.
    if (admin ? !(ADMIN.test(page) && a.closest('#admin-sidebar')) : !PUBLIC.test(page)) return null;
    u.hash = '';
    return { url: u.href, admin: admin };
  }

  function fetchEarly(w) {
    if (!w || (recent[w.url] && Date.now() - recent[w.url] < KEEP_MS)) return;
    recent[w.url] = Date.now();
    if (HTMLScriptElement.supports && HTMLScriptElement.supports('speculationrules')) {
      var s = document.createElement('script');
      s.type = 'speculationrules';
      s.textContent = JSON.stringify({ prefetch: [{ urls: [w.url] }] });
      document.head.appendChild(s);
      rules.push(s);
      if (rules.length > MAX) rules.shift().remove();
      // Drop it after a while, so a click never shows an old copy.
      setTimeout(function () { s.remove(); rules = rules.filter(function (r) { return r !== s; }); }, KEEP_MS);
    } else if (!w.admin && navigator.serviceWorker && navigator.serviceWorker.controller) {
      navigator.serviceWorker.controller.postMessage({ warm: w.url });
    }
  }

  var c = navigator.connection;
  if (!(c && (c.saveData || /2g/.test(c.effectiveType || '')))) {
    var timer;
    var link = function (e) { return e.target.closest && e.target.closest('a[href]'); };
    document.addEventListener('pointerover', function (e) {
      if (e.pointerType === 'touch') return;
      clearTimeout(timer);
      var w = wanted(link(e));
      if (w) timer = setTimeout(function () { fetchEarly(w); }, HOVER_MS);
    }, { passive: true });
    document.addEventListener('pointerdown', function (e) { if (!e.button) fetchEarly(wanted(link(e))); }, { passive: true });
    document.addEventListener('focusin', function (e) { var a = link(e); if (a && a.matches(':focus-visible')) fetchEarly(wanted(a)); });
  }
})();
