/* Warns before something is posted twice (admin). Forms opt in with data-dup="<kind>";
   new items only. The answer comes from admin/duplicates.php. It never blocks: if the
   check itself fails, the form is sent as usual. */
(function () {
  'use strict';
  const isNew = f => !['ev_id', 'ann_id', 'res_id', 'id'].some(n => { const e = f.elements.namedItem(n); return e && +e.value > 0; });
  const line = m => '“' + m.title + '” in ' + m.where + (m.date ? ', ' + m.date : '') + '. ' + m.why + '.';

  window.rarlDuplicates = async function (kind, data, csrf) {
    const fd = data instanceof FormData ? data : new FormData();
    if (fd !== data) for (const k in data) fd.append(k, data[k] ?? '');
    for (const [k, v] of [...fd.entries()]) if (v instanceof File) fd.delete(k);
    fd.set('dup_kind', kind); if (csrf) fd.set('acsrf', csrf);
    const stop = new AbortController(), t = setTimeout(() => stop.abort(), 6000);
    try { const r = await fetch('duplicates.php', {method: 'POST', body: fd, signal: stop.signal}); return r.ok ? (await r.json()).matches : []; }
    catch { return []; } finally { clearTimeout(t); }
  };
  window.rarlDuplicateNote = function (matches) {
    const box = document.createElement('div');
    box.className = 'rarl-dup'; box.setAttribute('role', 'status');
    box.style.cssText = 'margin-top:.5rem;padding:.6rem .8rem;border-radius:.6rem;background:#fffbeb;color:#78350f;font-size:13px;line-height:1.45';
    const h = document.createElement('strong'); h.textContent = 'This may already be posted'; box.append(h);
    matches.slice(0, 3).forEach(m => {
      const p = document.createElement('div'), a = document.createElement('a');
      a.href = m.link; a.target = '_blank'; a.rel = 'noopener'; a.textContent = m.title; a.style.textDecoration = 'underline';
      p.append(a, ' in ' + m.where + (m.date ? ', ' + m.date : '') + '. ' + m.why + '.'); box.append(p);
    });
    return box;
  };
  window.rarlDuplicateAsk = (matches, ok) => rarlConfirm('duplicate', {title: 'Already posted?', message: matches.slice(0, 2).map(line).join('\n\n'), ok: ok || 'Post anyway', cancel: 'Go back', danger: false});

  const clear = f => f.querySelectorAll('.rarl-dup').forEach(n => n.remove());
  document.addEventListener('change', async e => {
    const f = e.target.form;
    if (!f || !f.dataset.dup || !/title|url|date|content|body/.test(e.target.name || '') || !isNew(f)) return;
    const turn = f._dupTurn = (f._dupTurn || 0) + 1;
    const found = await rarlDuplicates(f.dataset.dup, new FormData(f));
    if (turn !== f._dupTurn) return;
    clear(f);
    if (found.length) (e.target.closest('.ev-card') || e.target).after(rarlDuplicateNote(found));
  });
  document.addEventListener('reset', e => { if (e.target.dataset.dup) { e.target._dupTurn = (e.target._dupTurn || 0) + 1; clear(e.target); } });
  document.addEventListener('close', e => { if (e.target.querySelectorAll) e.target.querySelectorAll('form[data-dup]').forEach(clear); }, true);

  document.addEventListener('submit', async e => {
    const f = e.target;
    if (!f.dataset || !f.dataset.dup || f._dupOk || !isNew(f)) return;
    e.preventDefault(); e.stopImmediatePropagation();
    if (f._dupBusy) return;
    f._dupBusy = true;
    const by = e.submitter;
    const found = await rarlDuplicates(f.dataset.dup, new FormData(f));
    const go = !found.length || await rarlDuplicateAsk(found);
    f._dupBusy = false;
    if (!go) return;
    f._dupOk = true;
    try { f.requestSubmit(by && by.form === f ? by : undefined); } finally { f._dupOk = false; }
  }, true);
})();
