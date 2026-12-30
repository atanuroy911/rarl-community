/* Admin → Certificates → Make. The event's own people, ticked if they came; anyone else is added by hand. */
(function () {
  var root = document.getElementById('cm'); if (!root) return;
  var cfg = JSON.parse(document.getElementById('cm-data').textContent);
  var $ = function (id) { return document.getElementById(id); };
  var ev = $('cm-event'), list = $('cm-list'), KEY = 'rarl-cert-make';
  var data = null, added = [], ticks = {}, names = {}, busy = false, loadId = 0, pvId = 0, pvTimer;
  var saved = {}; try { saved = JSON.parse(sessionStorage.getItem(KEY)) || {}; } catch (e) {}
  if (saved.event && !cfg.fixed && ev.querySelector('option[value="' + (+saved.event) + '"]')) ev.value = saved.event;
  if (Array.isArray(saved.added) && saved.event === ev.value) added = saved.added;
  if (saved.tpl) { var r = root.querySelector('[name=cm-tpl][value="' + (+saved.tpl) + '"]'); if (r) r.checked = true; }

  var MAIL = /^[^\s@<>,;]+@[^\s@<>,;]+\.[^\s@<>,;]+$/;
  var tpl = function () { var r = root.querySelector('[name=cm-tpl]:checked'); return r ? r.value : ''; };
  var plural = function (n, one) { return n + ' ' + one + (n === 1 ? '' : 's'); };
  function keep() { try { sessionStorage.setItem(KEY, JSON.stringify({ event: ev.value, tpl: tpl(), added: added })); } catch (e) {} }

  // ── Pasted or dropped lists: spreadsheets, "Name, email" lines or "Name <email>" ──
  function cells(text) {
    var first = text.split(/\r?\n/)[0] || '', d = /\t/.test(first) ? '\t' : (first.split(';').length > first.split(',').length ? ';' : ',');
    var rows = [], row = [], c = '', q = false;
    for (var i = 0; i < text.length; i++) {
      var ch = text[i];
      if (q) { if (ch === '"' && text[i + 1] === '"') { c += '"'; i++; } else if (ch === '"') q = false; else c += ch; }
      else if (ch === '"' && !c.trim()) { q = true; c = ''; }
      else if (ch === d) { row.push(c); c = ''; }
      else if (ch === '\n') { row.push(c); rows.push(row); row = []; c = ''; }
      else if (ch !== '\r') c += ch;
    }
    row.push(c); rows.push(row);
    return rows.map(function (r) { return r.map(function (x) { return x.trim(); }); }).filter(function (r) { return r.some(Boolean); });
  }
  function parse(text) {
    var rows = cells(text.replace(/^\uFEFF/, '')), out = [], bad = [];
    if (!rows.length) return { people: out, bad: bad };
    var head = rows[0].map(function (h) { return h.toLowerCase(); });
    var col = function (names) { for (var i = 0; i < names.length; i++) { var k = head.indexOf(names[i]); if (k >= 0) return k; } return -1; };
    var ei = col(cfg.emailHeads), ni = col(cfg.nameHeads), fi = col(['first name', 'first_name', 'firstname']), li = col(['last name', 'last_name', 'surname', 'lastname']);
    if (ei >= 0) rows.shift();
    rows.forEach(function (r) {
      var name = '', email = '';
      if (ei >= 0) { email = r[ei] || ''; name = ni >= 0 ? r[ni] || '' : [r[fi], r[li]].filter(Boolean).join(' '); }
      else {
        var line = r.join(' '), m = line.match(/[^\s@<>,;]+@[^\s@<>,;]+\.[^\s@<>,;]+/);
        if (m) { email = m[0]; name = (r.find(function (x) { return x && x.indexOf('@') < 0; }) || line.replace(m[0], '')).replace(/[<>",;]/g, ' ').replace(/\s+/g, ' ').trim(); }
      }
      if (name && MAIL.test(email)) out.push({ name: name, email: email.toLowerCase() }); else bad.push(r.filter(Boolean).join(', '));
    });
    return { people: out, bad: bad };
  }

  // ── The list ──
  var STATUS = { attended: 'Attended', registered: 'Not checked in', no_show: 'No-show' };
  function rows() {
    var seen = {};
    return added.concat(data ? data.event : []).filter(function (x) { var k = x.email.toLowerCase(); if (seen[k]) return false; return seen[k] = true; }).map(function (x) {
      var k = x.email.toLowerCase(), has = !!(data && data.has.indexOf(k) >= 0), mine = added.indexOf(x) >= 0;
      return { key: k, name: k in names ? names[k] : x.name, email: x.email, has: has, came: x.status === 'attended', mine: mine,
        on: !has && (k in ticks ? ticks[k] : mine || x.status === 'attended'),
        rank: mine ? 0 : has ? 2 : 1, note: has ? 'Already has one' : mine ? 'Added by you' : STATUS[x.status] + (x.guest ? ', guest' : '') };
    }).sort(function (a, b) { return a.rank - b.rank; });
  }
  function showBad(bad) {
    $('cm-bad').hidden = !bad.length;
    if (bad.length) $('cm-bad').textContent = 'Not added, because a name or a valid email is missing: ' + bad.slice(0, 4).join(' · ') + (bad.length > 4 ? ' and ' + (bad.length - 4) + ' more' : '');
  }
  function draw() {
    var all = rows(), q = $('cm-q').value.trim().toLowerCase();
    var came = all.filter(function (p) { return p.came; }).length, open = all.filter(function (p) { return !p.has && !p.came && !p.mine; }).length;
    $('cm-tools').hidden = !all.length;
    $('cm-who').textContent = !ev.value ? 'The people who registered for the event appear here.' : !data ? 'Loading…'
      : !data.event.length ? 'Nobody registered for this event on the website. Add the people below.'
      : came ? came + ' attended' + (open ? '. ' + open + ' more registered but ' + (open === 1 ? 'is' : 'are') + ' not marked as attended, so ' + (open === 1 ? 'is' : 'are') + ' not ticked.' : '.')
      : data.event.length + ' registered, but nobody has been marked as attended. Tick the ones who came.';
    $('cm-issued').hidden = !(data && data.has.length);
    if (data && data.has.length) { $('cm-issued').firstElementChild.textContent = plural(data.has.length, 'certificate') + ' already made for this event.'; $('cm-issued').lastElementChild.href = 'certificates.php?view=history&event=' + ev.value; }
    list.textContent = '';
    if (!all.length) {
      var e = document.createElement('p'); e.className = 'cm-empty';
      e.textContent = ev.value ? 'Nobody here yet.' : 'Choose an event first.';
      list.appendChild(e);
    }
    all.forEach(function (p) {
      if (q && (p.name + ' ' + p.email).toLowerCase().indexOf(q) < 0) return;
      var d = document.createElement('div'); d.className = 'cm-p' + (p.has ? ' is-done' : ''); d.dataset.k = p.key;
      d.innerHTML = '<input type="checkbox"><div><input type="text" spellcheck="false"><small></small></div><em></em>';
      var c = d.children[0], n = d.querySelector('[type=text]');
      c.checked = p.on; c.disabled = p.has; c.setAttribute('aria-label', 'Certificate for ' + p.name);
      n.value = p.name; n.disabled = p.has; n.title = 'Name as printed. Click to correct it.'; n.setAttribute('aria-label', 'Name on the certificate');
      d.querySelector('small').textContent = p.email; d.querySelector('em').textContent = p.note;
      list.appendChild(d);
    });
    sum(all); keep();
  }
  function sum(all) {
    all = all || rows();
    var on = all.filter(function (p) { return p.on; }), has = all.filter(function (p) { return p.has; }).length, send = $('cm-send').checked;
    $('cm-count').textContent = on.length + ' ticked';
    var title = ev.value ? ev.selectedOptions[0].dataset.title : '';
    $('cm-say').textContent = !ev.value ? 'Choose an event to begin.' : on.length ? plural(on.length, 'person').replace('persons', 'people') + ' will get a certificate for “' + title + '”.' : 'Tick the people who should get a certificate.';
    $('cm-skip').textContent = has ? plural(has, 'person').replace('persons', 'people') + ' already ' + (has === 1 ? 'has' : 'have') + ' one and will be left alone.' : '';
    $('cm-go').disabled = busy || !on.length || !ev.value;
    $('cm-go').textContent = !on.length ? 'Create certificates' : (send ? 'Create and email ' : 'Create ') + plural(on.length, 'certificate');
    clearTimeout(pvTimer); pvTimer = setTimeout(function () { preview(on[0]); }, 250);
    return on;
  }
  var lastPv = '';
  function preview(p) {
    var qs = new URLSearchParams({ action: 'design_preview', template: tpl(), event: ev.value, name: p ? p.name : '' }).toString();
    var edit = $('cm-edit'); if (edit) { edit.hidden = !tpl(); edit.href = 'templates.php?edit=' + tpl() + '&back=make'; }
    if (qs === lastPv) return; lastPv = qs;
    var id = ++pvId;
    fetch('certificates.php?' + qs).then(function (r) { return r.text(); }).then(function (h) { if (id === pvId) $('cm-pv').innerHTML = h; }).catch(function () { lastPv = ''; });
  }

  // ── Loading an event ──
  function load(first) {
    ticks = {}; names = {}; data = null;
    if (!first) added = [];
    if (!ev.value) { draw(); return; }
    var id = ++loadId; draw(); list.innerHTML = '<p class="cm-empty">Loading people…</p>';
    fetch('certificates.php?' + new URLSearchParams({ action: 'people', event: ev.value })).then(function (r) { if (!r.ok) throw 0; return r.json(); }).then(function (d) {
      if (id !== loadId) return;
      data = d;
      $('cm-adder').open = !d.event.length;
      draw();
    }).catch(function () { if (id === loadId) list.innerHTML = '<p class="cm-empty">Could not load the people. Check your connection and choose the event again.</p>'; });
  }
  ev.addEventListener('change', function () { load(false); });
  $('cm-q').addEventListener('input', draw);
  list.addEventListener('change', function (e) {
    var k = e.target.closest('[data-k]').dataset.k;
    if (e.target.type === 'checkbox') ticks[k] = e.target.checked;
    sum();
  });
  list.addEventListener('input', function (e) { if (e.target.type === 'text') { names[e.target.closest('[data-k]').dataset.k] = e.target.value; sum(); } });
  $('cm-all').addEventListener('click', function () { shown(true); }); $('cm-none').addEventListener('click', function () { shown(false); });
  function shown(on) { list.querySelectorAll('[data-k]').forEach(function (d) { ticks[d.dataset.k] = on; }); draw(); }
  root.addEventListener('change', function (e) { if (e.target.name === 'cm-tpl' || e.target.id === 'cm-send') { sum(); keep(); } });

  var file = $('cm-file'), area = $('cm-paste');
  function read(f) {
    if (!f) return;
    if (/\.(xlsx?|ods|numbers)$/i.test(f.name)) { rarlToast('Open the spreadsheet, copy the name and email columns, and paste them here.', 'info'); return; }
    f.text().then(function (x) { area.value = x; $('cm-add').requestSubmit(); });
  }
  file.addEventListener('change', function () { read(file.files[0]); file.value = ''; });
  ['dragenter', 'dragover'].forEach(function (n) { area.addEventListener(n, function (e) { e.preventDefault(); area.classList.add('is-over'); }); });
  ['dragleave', 'drop'].forEach(function (n) { area.addEventListener(n, function () { area.classList.remove('is-over'); }); });
  area.addEventListener('drop', function (e) { if (e.dataTransfer.files[0]) { e.preventDefault(); read(e.dataTransfer.files[0]); } });

  function include(people) {
    var have = {}; rows().forEach(function (r) { have[r.key] = r; });
    var fresh = 0, has = 0;
    people.forEach(function (p) {
      var r = have[p.email];
      if (r && r.has || data && data.has.indexOf(p.email) >= 0) { has++; if (!r) { added.push(p); have[p.email] = { has: true }; } return; }
      if (r) ticks[p.email] = true; else { added.unshift(p); have[p.email] = {}; }
      fresh++;
    });
    $('cm-q').value = ''; draw();
    rarlToast(plural(fresh, 'person').replace('persons', 'people') + ' ticked' + (has ? ', ' + has + ' already had a certificate' : '') + '.', fresh ? 'success' : 'info');
  }
  $('cm-add').addEventListener('submit', function (e) {
    e.preventDefault();
    if (!data) { rarlToast('Choose an event first.', 'error'); return; }
    var p = parse(area.value); showBad(p.bad);
    if (p.people.length) { include(p.people); area.value = p.bad.join('\n'); } else if (!p.bad.length) rarlToast('Type or paste at least one name and email.', 'info');
  });
  // Typing a member's name offers their saved name and email.
  area.addEventListener('input', function () {
    var box = $('cm-hits'), q = area.value.trim().toLowerCase(), hits = [];
    if (data && q.length > 1 && !/[\n@,;\t]/.test(q)) hits = data.members.filter(function (m) { return m.name.toLowerCase().indexOf(q) >= 0; }).slice(0, 6);
    box.hidden = !hits.length; box.textContent = '';
    hits.forEach(function (m) {
      var b = document.createElement('button'); b.type = 'button'; b.textContent = m.name; var s = document.createElement('small'); s.textContent = m.email; b.appendChild(s);
      b.addEventListener('click', function () { area.value = ''; box.hidden = true; include([{ name: m.name, email: m.email.toLowerCase() }]); area.focus(); }); box.appendChild(b);
    });
  });

  // ── Creating, a few at a time so a long list never times out ──
  $('cm-go').addEventListener('click', function () {
    var on = sum(), send = $('cm-send').checked, empty = on.filter(function (p) { return !p.name.trim(); }).length;
    if (busy || !on.length) return;
    if (empty) { rarlToast(plural(empty, 'ticked person').replace('persons', 'people') + ' without a name. Type it in the list first.', 'error'); return; }
    rarlConfirm($('cm-say').textContent + (send ? ' Each person is emailed their certificate now.' : ' Nothing is emailed yet.'), { title: 'Create ' + plural(on.length, 'certificate') + '?', ok: send ? 'Create and email' : 'Create', danger: false }).then(function (yes) { if (yes) run(on, send); });
  });
  function leave(e) { e.preventDefault(); e.returnValue = ''; }
  function run(on, send) {
    busy = true; sum(); addEventListener('beforeunload', leave);
    var event = ev.value, design = tpl(), done = 0, made = 0, had = 0, bad = 0, nopdf = 0, batch = '', bar = $('cm-bar');
    ev.disabled = true; bar.hidden = false;
    var step = function () {
      $('cm-go').textContent = 'Creating ' + Math.min(done + 1, on.length) + ' of ' + on.length + '…'; bar.firstElementChild.style.width = done / on.length * 100 + '%';
      if (done >= on.length) return finish('');
      var part = on.slice(done, done + 8), f = new FormData();
      f.append('acsrf', cfg.csrf); f.append('action', 'issue_people'); f.append('event_id', event); f.append('template_id', design); f.append('batch', batch);
      if (send) f.append('send_email', '1');
      f.append('people', JSON.stringify(part.map(function (p) { return { name: p.name.trim(), email: p.email }; })));
      fetch('certificates.php', { method: 'POST', body: f }).then(function (r) { return r.json(); }).then(function (r) {
        if (!r.ok) return finish(r.error || 'Something went wrong.');
        made += r.issued; had += r.duplicate; bad += r.invalid; nopdf += r.nopdf; batch = r.batch || batch; done += part.length; step();
      }).catch(function () { finish('The connection was lost or your session ended.'); });
    };
    var finish = function (err) {
      busy = false; removeEventListener('beforeunload', leave); ev.disabled = false; bar.hidden = true;
      var box = $('cm-done'), href = 'certificates.php?view=history&event=' + encodeURIComponent(event);
      box.querySelector('h2').textContent = err ? 'Stopped after ' + plural(made, 'certificate') : plural(made, 'certificate') + ' created';
      box.querySelector('p').textContent = (err ? err + ' Press the button again to carry on; nobody gets two. ' : send && made ? 'The emails are going out in the background. ' : made ? 'Nothing has been emailed yet. ' : '') + (had ? had + ' already had one. ' : '') + (bad ? bad + ' had an invalid name or email. ' : '') + (nopdf ? nopdf + ' could not be drawn as a PDF; open them and press Regenerate.' : '');
      $('cm-see').href = href; $('cm-see').textContent = send ? 'See them' : 'Check and email them'; $('cm-zip').href = 'certificates.php?export=zip&event=' + encodeURIComponent(event);
      $('cm-zip').hidden = !made; box.hidden = false; box.scrollIntoView({ block: 'center', behavior: 'smooth' }); box.querySelector('h2').focus();
      load(!!err);
    };
    $('cm-done').hidden = true; step();
  }
  load(true);
})();
