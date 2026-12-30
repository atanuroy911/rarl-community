/* Small comforts on every admin page (loaded by adminWrap):
   - writing forms (data-draft="<name>") keep an unsent draft in this browser,
     also when the session ends before Send is pressed
   - after a button on a list is used, the page comes back at the same place
   - text boxes grow with the text, the open tab is in view, wide tables show
     that there is more to the side
   - leaving a half-filled dialog or settings form asks first */
(function () {
  'use strict';
  const KEY = 'rarl-admin-draft-', root = document.querySelector('.rarl-admin-content');
  if (!root) return;
  const store = {
    get(k) { try { return JSON.parse(localStorage.getItem(k)); } catch { return null; } },
    set(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); } catch {} },
    del(k) { try { localStorage.removeItem(k); } catch {} },
  };

  // ── Drafts ──
  const fields = f => [...f.elements].filter(e => e.name && !/^(hidden|password|file|submit|button)$/.test(e.type) && e.name !== 'acsrf');
  const written = f => fields(f).some(e => /^(text|textarea|search|email)$/.test(e.type) && e.value.trim() && (e.type !== 'email' || !e.defaultValue));
  const read = f => { const d = {}; fields(f).forEach(e => { if (/checkbox|radio/.test(e.type)) { if (e.checked) (d[e.name] ??= []).push(e.value); else d[e.name] ??= []; } else d[e.name] = e.value; }); return d; };
  const fill = (f, d) => fields(f).forEach(e => {
    if (!(e.name in d)) return;
    if (/checkbox|radio/.test(e.type)) { const on = Array.isArray(d[e.name]) && d[e.name].includes(e.value); if (e.checked === on) return; e.checked = on; if (!on && e.type === 'radio') return; }
    else { if (e.value === d[e.name] || typeof d[e.name] !== 'string') return; e.value = d[e.name]; e.dispatchEvent(new Event('input', {bubbles: true})); }
    e.dispatchEvent(new Event('change', {bubbles: true}));
  });
  document.querySelectorAll('form[data-draft]').forEach(f => {
    const key = KEY + f.dataset.draft, old = store.get(key), failed = document.querySelector('.rarl-toast-error');
    // Sent, and the page came back empty without an error: the draft has done its job.
    const done = old && old.sent && !failed && !written(f);
    if (done || (old && Date.now() - old.at > 14 * 864e5)) store.del(key);
    else if (old && !written(f)) {
      const blank = read(f);
      fill(f, old.data);
      const bar = document.createElement('div');
      bar.className = 'rarl-draft-note'; bar.setAttribute('role', 'status');
      bar.innerHTML = '<span>Your unsent draft is back.</span><button type="button">Start again</button>';
      bar.querySelector('button').onclick = () => { fill(f, blank); store.del(key); bar.remove(); };
      f.prepend(bar);
      store.set(key, {...old, sent: 0});
    }
    let t;
    const save = () => { clearTimeout(t); t = 0; if (written(f)) store.set(key, {at: Date.now(), data: read(f)}); else store.del(key); };
    f.addEventListener('input', e => { if (!e.isTrusted) return; clearTimeout(t); t = setTimeout(save, 400); });
    addEventListener('pagehide', () => { if (t) save(); });
    f.addEventListener('submit', e => { setTimeout(() => { if (e.defaultPrevented) return; save(); const d = store.get(key); if (d) store.set(key, {...d, sent: 1}); }, 0); });
  });

  // ── Same place on the page after an action ──
  const PLACE = 'rarl-admin-place';
  document.addEventListener('submit', e => {
    if ((e.target.method || '').toLowerCase() !== 'post' || e.target.dataset.draft) return;
    try { sessionStorage.setItem(PLACE, JSON.stringify({p: location.pathname, y: scrollY, t: Date.now()})); } catch {}
  });
  try {
    const s = JSON.parse(sessionStorage.getItem(PLACE)); sessionStorage.removeItem(PLACE);
    if (s && s.p === location.pathname && Date.now() - s.t < 20000 && !location.hash) scrollTo({top: s.y, behavior: 'instant'});
  } catch {}

  // ── Text boxes grow with the text ──
  const grow = a => { if (!a.offsetParent || a.scrollHeight <= a.clientHeight + 2) return; a.style.height = Math.min(a.scrollHeight + 4, Math.max(innerHeight * .7, a.offsetHeight)) + 'px'; };
  document.addEventListener('input', e => { if (e.target.tagName === 'TEXTAREA' && root.contains(e.target)) grow(e.target); });
  root.querySelectorAll('textarea').forEach(grow);

  // ── Rows that scroll sideways ──
  root.querySelectorAll('.rarl-tabs').forEach(n => { const on = n.querySelector('.on,[aria-current]'); if (on && n.scrollWidth > n.clientWidth) n.scrollLeft = on.offsetLeft - n.offsetLeft - (n.clientWidth - on.offsetWidth) / 2; });
  root.querySelectorAll('.rarl-tabs,.rarl-table-scroll,.overflow-x-auto').forEach(n => {
    const mark = () => { n.classList.toggle('more-end', n.scrollWidth - n.clientWidth - n.scrollLeft > 4); };
    n.addEventListener('scroll', mark, {passive: true}); new ResizeObserver(mark).observe(n); mark();
  });

  // ── Half-filled forms ──
  const guarded = 'form.rarl-amodal-form,form[data-guard]';
  document.addEventListener('input', e => { const f = e.isTrusted && e.target.closest(guarded); if (f) f.dataset.dirty = '1'; });
  document.addEventListener('submit', e => { const f = e.target; setTimeout(() => { if (!e.defaultPrevented) delete f.dataset.dirty; }, 0); });
  document.addEventListener('reset', e => { delete e.target.dataset.dirty; });
  document.addEventListener('close', e => { if (e.target.querySelectorAll) e.target.querySelectorAll('[data-dirty]').forEach(f => delete f.dataset.dirty); }, true);
  addEventListener('beforeunload', e => { if (root.querySelector('form[data-dirty]')) e.preventDefault(); });
})();
