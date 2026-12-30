/* RARL Admin inbox (admin/inbox.php). Talks to admin/inbox-api.php.
   Messages are shown in a frame that can't run scripts, on top of the server's own cleaning. */
(() => {
'use strict';
const CFG = window.INBOX, $ = (s, r = document) => r.querySelector(s), $$ = (s, r = document) => [...r.querySelectorAll(s)];
const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const boxOf = id => CFG.boxes.find(b => b.id === +id);

// ── Mailbox settings ──
const modal = $('#mb-modal');
function fillMailbox(b, title) {
  const f = $('form', modal);
  for (const k of ['id', 'email', 'name', 'signature', 'username', 'imap_host', 'imap_port', 'smtp_host', 'smtp_port', 'password']) f.elements[k].value = b?.[k] ?? '';
  const old = !!(b && b.id);
  $('[data-mb-title]', modal).textContent = title || (old ? 'Mailbox settings' : 'Add a mailbox');
  $('[data-mb-hint]', modal).textContent = old ? 'Leave the password empty to keep the saved one.' : 'The mailbox password from cPanel. For Gmail, use an app password.';
  f.elements.password.required = !old;
  $('[data-mb-remove]', modal).hidden = !old;
  $('#mb-remove').elements.id.value = old ? b.id : '';
  $('details', modal).open = !old && !!(b && (b.imap_host || b.smtp_host));
}
document.addEventListener('click', e => {
  if (e.target.closest('[data-mb-new]')) fillMailbox(null);
  if (e.target.closest('[data-mb-edit]')) fillMailbox(boxOf($('#ib-box').value));
}, true);
if (CFG.draft) fillMailbox(CFG.draft);

const ib = $('#ib');
if (!ib) return;

// ── Talking to the server ──
async function api(data, files) {
  const f = new FormData();
  for (const [k, v] of Object.entries({ acsrf: CFG.csrf, ...data })) f.append(k, v);
  for (const x of files || []) f.append('files[]', x, x.name);
  let r, j;
  try { r = await fetch('inbox-api.php', { method: 'POST', body: f }); } catch { throw new Error('No connection. Check your internet and try again.'); }
  try { j = JSON.parse(await r.text()); } catch { throw new Error(r.redirected || r.ok ? 'You have been signed out. Reload the page to sign in again.' : 'The server had a problem. Try again.'); }
  if (j.error) throw new Error(j.error);
  return j;
}
const fail = e => window.rarlToast(e.message, 'error');
function toastUndo(msg, undo) {
  window.rarlToast(msg, 'success');
  const t = $('#rarl-toasts')?.lastElementChild;
  if (!t || !undo) return;
  const b = document.createElement('button');
  b.type = 'button'; b.className = 'ib-undo'; b.textContent = 'Undo';
  b.onclick = () => { t.remove(); undo(); };
  t.insertBefore(b, t.lastElementChild);
}

// ── State ──
const S = { box: +CFG.box, folder: 'INBOX', q: '', filter: '', page: 0, v: 0, items: [], more: false, uid: 0, msg: null, folders: [], picked: new Set() };
let listRun = 0, readRun = 0, folderRun = 0;
const rowsEl = $('#ib-rows'), readEl = $('#ib-read'), foldersEl = $('#ib-folders');
const role = (id = S.folder) => S.folders.find(f => f.id === id)?.role ?? (id === 'INBOX' ? 'inbox' : '');
const icon = { inbox: 'fa-inbox', drafts: 'fa-file-pen', sent: 'fa-paper-plane', archive: 'fa-box-archive', spam: 'fa-ban', trash: 'fa-trash', '': 'fa-folder' };
const who = a => a?.name || a?.email || '';

const hashOf = () => '#' + new URLSearchParams({ box: S.box, folder: S.folder, ...(S.uid ? { m: S.uid } : {}) });
const remember = push => { if (location.hash !== hashOf()) history[push ? 'pushState' : 'replaceState'](null, '', hashOf()); };
function fromHash() {
  const p = new URLSearchParams(location.hash.slice(1)), b = boxOf(p.get('box'));
  return { box: b ? b.id : +CFG.box, folder: p.get('folder') || 'INBOX', uid: +p.get('m') || 0 };
}

function when(iso, long) {
  const d = new Date(iso), n = new Date();
  if (isNaN(d)) return '';
  if (long) return d.toLocaleString([], { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
  if (d.toDateString() === n.toDateString()) return d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  return d.toLocaleDateString([], d.getFullYear() === n.getFullYear() ? { day: 'numeric', month: 'short' } : { day: 'numeric', month: 'short', year: 'numeric' });
}
const size = n => n > 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB';

// ── Folders ──
async function loadFolders(quiet) {
  const run = ++folderRun, box = S.box;
  try {
    const r = await api({ do: 'folders', box, ...(quiet ? { quiet: 1 } : {}) });
    if (run !== folderRun || box !== S.box) return;
    S.folders = r.folders; drawFolders(); if (!quiet) { drawBulk(); if (S.items.length) drawRows(); }
  } catch (e) { if (!quiet && run === folderRun) foldersEl.innerHTML = ''; }
}
function drawFolders() {
  foldersEl.innerHTML = S.folders.map(f => `<button type="button" data-folder="${esc(f.id)}"${f.id === S.folder ? ' aria-current="true"' : ''}><i class="fa-solid ${icon[f.role]}"></i><span>${esc(f.label)}</span>${f.count ? `<b>${f.count}</b>` : ''}</button>`).join('');
  const n = S.folders.find(f => f.role === 'inbox')?.count || 0;
  document.title = document.title.replace(/^(\(\d+\) )?/, n ? `(${n}) ` : '');
}
function bump(folder, by) { const f = S.folders.find(x => x.id === folder); if (f && f.role !== 'drafts') { f.count = Math.max(0, f.count + by); drawFolders(); } }

// ── List ──
async function loadList(more) {
  const run = ++listRun;
  if (!more) { S.page = 0; S.items = []; S.picked.clear(); drawBulk(); rowsEl.innerHTML = '<div class="ib-skel" aria-label="Loading">' + '<i class="rarl-skeleton"></i>'.repeat(7) + '</div>'; }
  try {
    const r = await api({ do: 'list', box: S.box, folder: S.folder, q: S.q, filter: S.filter, page: more ? S.page + 1 : 0 });
    if (run !== listRun) return;
    if (more) S.page++;
    const have = new Set(S.items.map(i => i.uid));
    S.v = r.v; S.more = r.more; S.items = S.items.concat(r.items.filter(i => !have.has(i.uid)));
    drawRows();
  } catch (e) {
    if (run !== listRun) return;
    if (more) { fail(e); drawRows(); return; }
    rowsEl.innerHTML = `<div class="ib-empty"><i class="fa-solid fa-plug-circle-xmark"></i><p>${esc(e.message)}</p><button type="button" class="rarl-btn" data-retry>Try again</button></div>`;
  }
}
function drawRows() {
  if (!S.items.length) {
    rowsEl.innerHTML = `<div class="ib-empty"><i class="fa-regular fa-envelope-open"></i><p>${S.q ? 'No messages match your search.' : S.filter === 'unread' ? 'No unread messages.' : S.filter === 'starred' ? 'No starred messages.' : 'No messages here.'}</p></div>`;
    return;
  }
  const out = ['sent', 'drafts'].includes(role()), top = rowsEl.scrollTop;
  rowsEl.innerHTML = S.items.map(i => {
    const name = out ? (i.to.length ? 'To: ' + i.to.map(who).join(', ') : 'No recipient') : who(i.from) || 'Unknown sender', subj = i.subject || '(no subject)';
    return `<div class="ib-row${i.seen ? '' : ' unread'}${i.uid === S.uid ? ' on' : ''}" data-uid="${i.uid}">
      <input type="checkbox" aria-label="Select: ${esc(subj)}"${S.picked.has(i.uid) ? ' checked' : ''}>
      <button type="button" class="ib-open"><span class="ib-l1"><span class="ib-from">${i.seen ? '' : '<span class="sr-only">Unread. </span>'}${esc(name)}</span>${i.member && !out ? '<em class="ib-mem">Member</em>' : ''}<time>${esc(when(i.date))}</time></span><span class="ib-l2">${i.answered ? '<i class="fa-solid fa-reply" title="Answered"></i> ' : ''}<span>${esc(subj)}</span>${i.files ? '<i class="fa-solid fa-paperclip" title="Has attachments"></i>' : ''}</span></button>
      <button type="button" class="ib-star" aria-pressed="${i.starred}" title="${i.starred ? 'Remove star' : 'Star'}" aria-label="Star"><i class="fa-${i.starred ? 'solid' : 'regular'} fa-star"></i></button></div>`;
  }).join('') + (S.more ? '<button type="button" class="rarl-btn ib-more" data-more>Show older messages</button>' : '');
  rowsEl.scrollTop = top;
}
const act1 = (a, i, label, cls = '') => `<button type="button" class="rarl-icon-btn ${cls}" data-act="${a}" title="${label}" aria-label="${label}"><i class="fa-solid ${i}"></i></button>`;
function moveActions() {
  const r = role();
  return (['trash', 'spam', 'archive'].includes(r) ? act1('inbox', 'fa-inbox', 'Move to Inbox') : r === 'drafts' ? '' : act1('archive', 'fa-box-archive', 'Archive'))
    + (['spam', 'sent', 'drafts', 'trash'].includes(r) ? '' : act1('spam', 'fa-ban', 'Mark as spam'))
    + (['trash', 'spam', 'drafts'].includes(r) ? act1('erase', 'fa-trash', 'Delete for good', 'danger') : act1('trash', 'fa-trash', 'Move to Trash', 'danger'));
}
function drawBulk() {
  const el = $('#ib-bulk'), n = S.picked.size;
  el.hidden = !n; $('#ib-filters').hidden = !!n;
  const all = $('#ib-all'); all.checked = n > 0 && n === S.items.length; all.indeterminate = n > 0 && n < S.items.length;
  if (n) el.innerHTML = `<span class="ib-n">${n} selected</span>` + act1('read', 'fa-envelope-open', 'Mark as read') + act1('unread', 'fa-envelope', 'Mark as unread') + moveActions();
}

// ── Actions on messages ──
const said = { archive: 'archived', spam: 'moved to Spam', trash: 'moved to Trash', inbox: 'moved to Inbox', erase: 'deleted', move: 'moved' };
async function act(a, uids, to) {
  if (!uids.length) return;
  const where = { box: S.box, folder: S.folder, v: S.v }, flag = ['read', 'unread', 'star', 'unstar'].includes(a);
  if (a === 'erase' && !await window.rarlConfirm(`${uids.length > 1 ? `These ${uids.length} messages` : 'This message'} will be deleted for good.`, { title: 'Delete for good?', ok: 'Delete', danger: true })) return;
  const here = () => where.box === S.box && where.folder === S.folder;
  const mine = S.items.filter(i => uids.includes(i.uid));
  if (flag) {
    const was = mine.map(i => [i, i.seen, i.starred]);
    const unread = mine.filter(i => !i.seen).length;
    for (const i of mine) { if (a === 'read') i.seen = true; if (a === 'unread') i.seen = false; if (a === 'star') i.starred = true; if (a === 'unstar') i.starred = false; }
    const by = a === 'read' ? -unread : a === 'unread' ? mine.length - unread : 0;
    if (by) bump(where.folder, by);
    drawRows();
    try { await api({ do: 'act', ...where, uids: uids.join(), act: a }); }
    catch (e) { was.forEach(([i, s, t]) => { i.seen = s; i.starred = t; }); if (by) bump(where.folder, -by); if (here()) drawRows(); fail(e); }
    return;
  }
  readEl.classList.add('busy');
  try {
    const r = await api({ do: 'act', ...where, uids: uids.join(), act: a, ...(to ? { to } : {}) });
    if (here()) {
      if (uids.includes(S.uid)) closeMessage();
      S.items = S.items.filter(i => !uids.includes(i.uid)); uids.forEach(u => S.picked.delete(u));
      if (!S.items.length && S.more) loadList(); else drawRows();
      drawBulk();
    }
    loadFolders(true);
    toastUndo((uids.length > 1 ? `${uids.length} messages ` : 'Message ') + said[a] + '.', r.undo && (async () => {
      try { await api({ do: 'act', box: where.box, folder: r.undo.folder, v: r.undo.v, uids: r.undo.uids.join(), act: 'move', to: r.undo.back }); if (here()) loadList(); loadFolders(true); } catch (e) { fail(e); }
    }));
  } catch (e) { fail(e); } finally { readEl.classList.remove('busy'); }
}

// ── One message ──
function idle() { readEl.innerHTML = '<div class="ib-empty"><i class="fa-regular fa-envelope"></i><p>Choose a message to read it here.</p></div>'; }
function closeMessage(push) { readRun++; S.uid = 0; S.msg = null; ib.dataset.view = 'list'; idle(); $$('.ib-row.on').forEach(r => r.classList.remove('on')); remember(push); }
async function openMessage(uid, push = true) {
  const run = ++readRun;
  if (role() === 'drafts') { try { const m = await api({ do: 'read', box: S.box, folder: S.folder, uid, v: S.v }); if (run === readRun) compose('draft', m); } catch (e) { fail(e); } return; }
  S.uid = uid; S.msg = null; ib.dataset.view = 'read'; remember(push);
  $$('.ib-row').forEach(r => r.classList.toggle('on', +r.dataset.uid === uid));
  readEl.innerHTML = '<div class="ib-skel"><i class="rarl-skeleton"></i><i class="rarl-skeleton"></i><i class="rarl-skeleton tall"></i></div>';
  try {
    const m = await api({ do: 'read', box: S.box, folder: S.folder, uid, v: S.v });
    if (run !== readRun) return;
    S.msg = m; if (!S.v) S.v = m.v; drawMessage();
    const i = S.items.find(x => x.uid === uid);
    if (i && !i.seen) { i.seen = true; bump(S.folder, -1); drawRows(); }
  } catch (e) {
    if (run === readRun) readEl.innerHTML = `<div class="ib-empty"><i class="fa-solid fa-triangle-exclamation"></i><p>${esc(e.message)}</p><button type="button" class="rarl-btn" data-act="back">Back to the list</button></div>`;
  }
}
const own = e => CFG.boxes.some(b => b.email.toLowerCase() === String(e).toLowerCase());
const others = m => [...m.to, ...m.cc].filter(a => !own(a.email) && !m.reply.some(r => r.email.toLowerCase() === a.email.toLowerCase()));
const full = a => a.name ? `${a.name} <${a.email}>` : a.email;
function drawMessage() {
  const m = S.msg, files = m.files.filter(f => !f.inline), moves = S.folders.filter(f => f.id !== S.folder && !['drafts', 'sent'].includes(f.role));
  readEl.innerHTML = `<div class="ib-bar">
      <button type="button" class="rarl-icon-btn ib-back" data-act="back" title="Back to the list" aria-label="Back to the list"><i class="fa-solid fa-arrow-left"></i></button>
      <button type="button" class="rarl-btn rarl-btn-sm" data-act="reply"><i class="fa-solid fa-reply"></i> Reply</button>
      ${others(m).length ? '<button type="button" class="rarl-btn rarl-btn-sm" data-act="replyall" title="Reply all" aria-label="Reply all"><i class="fa-solid fa-reply-all"></i> <span>Reply all</span></button>' : ''}
      <button type="button" class="rarl-btn rarl-btn-sm" data-act="forward" title="Forward" aria-label="Forward"><i class="fa-solid fa-share"></i> <span>Forward</span></button>
      <span class="ib-gap"></span>${act1('unread', 'fa-envelope', 'Mark as unread')}${moveActions()}
      ${moves.length ? `<select class="rarl-input ib-move" aria-label="Move to folder"><option value="">Move to…</option>${moves.map(f => `<option value="${esc(f.id)}">${esc(f.label)}</option>`).join('')}</select>` : ''}
    </div>
    <div class="ib-scroll"><header class="ib-head"><h2 dir="auto">${esc(m.subject || '(no subject)')}</h2>
      <div class="ib-who"><span class="ib-av" aria-hidden="true">${esc((who(m.from)[0] || '?').toUpperCase())}</span><div><p><b>${esc(who(m.from) || 'Unknown sender')}</b>${m.from.name ? ` <span>${esc(m.from.email)}</span>` : ''}</p>
      <p class="ib-to">To ${esc(m.to.map(who).join(', ') || 'nobody listed')}${m.cc.length ? `, copy to ${esc(m.cc.map(who).join(', '))}` : ''}${m.bcc.length ? `, blind copy to ${esc(m.bcc.map(who).join(', '))}` : ''}</p></div><time>${esc(when(m.date, true))}</time></div>
      ${m.member ? `<a class="ib-card" href="members.php#member-${m.member.id}"><i class="fa-solid fa-id-badge"></i><span><b>${esc(m.member.name)}</b>${m.member.institution ? ', ' + esc(m.member.institution) : ''}</span><em>${esc([m.member.code, m.member.status].filter(Boolean).join(' · '))}</em></a>` : ''}
      ${files.length ? `<ul class="ib-files">${files.map(f => `<li><a href="inbox-api.php?${esc(new URLSearchParams({ do: 'file', box: S.box, folder: S.folder, uid: m.uid, v: m.v, i: f.i }))}" download="${esc(f.name)}"><i class="fa-solid fa-paperclip"></i><span>${esc(f.name)}</span><small>${size(f.size)}</small></a></li>`).join('')}</ul>` : ''}
      ${m.remote ? '<div class="ib-img" role="note"><i class="fa-regular fa-image"></i><span>Images from other servers are blocked. Loading them tells the sender you opened this email.</span><button type="button" class="rarl-btn rarl-btn-sm" data-act="images">Show images</button></div>' : ''}
    </header><div class="ib-body"></div></div>`;
  frame(false);
}
/** The message itself. No scripts; nothing is fetched from elsewhere unless images are allowed. */
function frame(images) {
  const f = document.createElement('iframe');
  f.title = 'Message text'; f.setAttribute('sandbox', 'allow-same-origin allow-popups allow-popups-to-escape-sandbox');
  f.srcdoc = `<!DOCTYPE html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:${images ? ' https:' : ''}; style-src 'unsafe-inline'; form-action 'none'"><meta name="referrer" content="no-referrer"><style>html{overflow-y:hidden}body{margin:0;padding:2px;font:15px/1.55 system-ui,-apple-system,"Segoe UI",Arial,sans-serif;color:#1e293b;overflow-wrap:break-word}img{max-width:100%}pre{white-space:pre-wrap}blockquote{margin:.5em 0 .5em .4em;padding-left:.8em;border-left:3px solid #e2e8f0}a{color:#1d4ed8}</style></head><body>${S.msg.html}</body></html>`;
  f.addEventListener('load', () => {
    const d = f.contentDocument, b = d && d.body; if (!b) return;
    let left = 60, last = 0;
    const fit = () => {
      if (left-- < 0) return;   // a message sized by its own window would grow for ever
      b.style.zoom = ''; const over = b.scrollWidth / f.clientWidth;
      if (over > 1.02 && f.clientWidth) b.style.zoom = Math.max(.5, 1 / over);
      const h = Math.min(30000, Math.ceil(b.getBoundingClientRect().bottom) + 24);
      if (Math.abs(h - last) > 2) { last = h; f.style.height = Math.max(120, h) + 'px'; }
    };
    fit(); new ResizeObserver(fit).observe(f.parentElement); $$('img', d).forEach(i => i.addEventListener('load', fit));
  });
  $('.ib-body', readEl).replaceChildren(f);
}

// ── Writing ──
const C = { dlg: $('#ib-compose'), src: null, kept: [], files: [], clean: '', busy: false, box: 0 };
const form = $('form', C.dlg), ed = $('#ib-editor'), people = $('#ib-people'), edDoc = () => ed.contentDocument;
const sigHtml = id => { const s = boxOf(id)?.signature; return s ? '<div class="rarl-sig">' + esc(s).replace(/\n/g, '<br>') + '</div>' : ''; };
const snapshot = () => JSON.stringify([form.elements.to.value, form.elements.cc.value, form.elements.bcc.value, form.elements.subject.value, edDoc()?.body?.innerHTML, C.kept.length, C.files.map(f => f.name + f.size)]);
const dirty = () => C.dlg.open && snapshot() !== C.clean;
const note = t => { const n = $('.ib-c-note'); n.textContent = t; n.hidden = !t; };

function compose(mode, m, to) {
  const F = form.elements, reply = mode === 'reply' || mode === 'replyall';
  C.files = []; C.kept = mode === 'forward' || mode === 'draft' ? m.files.filter(f => !f.inline) : [];
  C.src = m ? { box: S.box, folder: S.folder, uid: m.uid, v: m.v, mode: reply ? 'reply' : mode } : null;
  F.box.value = C.box = S.box;
  const list = a => a.map(x => x.name ? `"${x.name.replace(/["\\]/g, '')}" <${x.email}>` : x.email).join(', ') + (a.length ? ', ' : '');
  // Answering something we sent ourselves goes to the same people again.
  F.to.value = reply ? list(own(m.from.email) && m.to.length ? m.to : m.reply) : mode === 'draft' ? list(m.to) : to || '';
  F.cc.value = mode === 'replyall' ? list(own(m.from.email) ? m.cc : others(m)) : mode === 'draft' ? list(m.cc) : '';
  F.bcc.value = mode === 'draft' ? list(m.bcc) : '';
  F.subject.value = !m ? '' : mode === 'draft' ? m.subject : reply ? (/^re:/i.test(m.subject) ? m.subject : 'Re: ' + m.subject) : (/^fwd?:/i.test(m.subject) ? m.subject : 'Fwd: ' + m.subject);
  showCc(!!(F.cc.value || F.bcc.value));
  $('#ib-c-title').textContent = reply ? 'Reply' : mode === 'forward' ? 'Forward' : mode === 'draft' ? 'Draft' : 'New email';
  const q = 'margin:0 0 0 .4em;padding-left:.8em;border-left:3px solid #ddd';
  const html = mode === 'draft' ? m.quote : '<div><br></div>' + (sigHtml(S.box) && '<div><br></div>' + sigHtml(S.box)) + (reply ? `<div><br></div><div>On ${esc(when(m.date, true))}, ${esc(full(m.from))} wrote:</div><blockquote style="${q}">${m.quote}</blockquote>`
    : mode === 'forward' ? `<div><br></div><div>---------- Forwarded message ----------<br>From: ${esc(full(m.from))}<br>Date: ${esc(when(m.date, true))}<br>Subject: ${esc(m.subject)}<br>To: ${esc(m.to.map(full).join(', '))}</div><br>${m.quote}` : '');
  note(''); drawFiles(); busy(false); C.clean = '';
  ed.onload = () => {
    const d = edDoc(); d.body.innerHTML = html;
    if (reply) $$('img:not([src^="data:"])', d).forEach(i => i.remove());   // no trackers or broken pictures in the quoted text
    d.body.contentEditable = 'true'; d.body.setAttribute('aria-label', 'Message');
    d.execCommand('defaultParagraphSeparator', false, 'div'); d.execCommand('styleWithCSS', false, false);
    d.addEventListener('keydown', e => { if (e.key === 'Escape') { e.preventDefault(); closeCompose(); } if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); form.requestSubmit(); } });
    d.addEventListener('paste', e => { const f = [...(e.clipboardData?.files || [])]; if (f.length && !e.clipboardData.types.includes('text/html')) { e.preventDefault(); addFiles(f); } });
    d.addEventListener('drop', e => { if (e.dataTransfer?.files.length) { e.preventDefault(); addFiles([...e.dataTransfer.files]); } });
    d.addEventListener('click', e => { if (e.target.closest?.('a')) e.preventDefault(); });
    if (F.to.value) { ed.focus(); d.body.focus(); const r = d.createRange(); r.setStart(d.body, 0); r.collapse(true); const s = d.getSelection(); s.removeAllRanges(); s.addRange(r); } else F.to.focus();
    C.clean = snapshot();
  };
  if (!C.dlg.open) C.dlg.showModal();
  ed.srcdoc = `<!DOCTYPE html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src data:; style-src 'unsafe-inline'; form-action 'none'"><style>html,body{height:100%}body{margin:0;padding:14px 18px;box-sizing:border-box;font:15px/1.55 Arial,Helvetica,sans-serif;color:#1e293b;outline:0;overflow-wrap:break-word}img{max-width:100%}.rarl-sig{color:#475569}</style></head><body></body></html>`;
}
function showCc(on) { $$('[data-cc]', form).forEach(l => { l.hidden = !on; }); $('[data-c="cc"]', form).hidden = on; }
function addFiles(list) {
  const total = [...C.kept, ...C.files, ...list].reduce((n, f) => n + f.size, 0);
  if (total > CFG.max) return note('Attachments can be 20 MB in total. Share larger files as a link.');
  if (C.files.length + list.length > 20) return note('You can attach up to 20 files.');
  note(''); C.files.push(...list); drawFiles();
}
function drawFiles() {
  const chip = (f, k, i) => `<span><i class="fa-solid fa-paperclip"></i><b>${esc(f.name)}</b> ${size(f.size)}<button type="button" data-drop="${k}" data-i="${i}" aria-label="Remove ${esc(f.name)}">&times;</button></span>`;
  $('#ib-c-files').innerHTML = C.kept.map((f, i) => chip(f, 'kept', i)).join('') + C.files.map((f, i) => chip(f, 'files', i)).join('');
}
function busy(on, label) { C.busy = on; const b = $('[type=submit]', form); b.disabled = on; $('span', b).textContent = on ? label : 'Send'; $$('footer button, header button', form).forEach(x => { if (x !== b) x.disabled = on; }); }
const payload = what => api({ do: what, box: form.elements.box.value, to: form.elements.to.value, cc: form.elements.cc.value, bcc: form.elements.bcc.value, subject: form.elements.subject.value,
  html: edDoc().body.innerHTML, src: C.src ? JSON.stringify({ ...C.src, keep: C.kept.map(f => f.i) }) : '' }, C.files);
const shut = () => { people.hidden = true; C.dlg.close(); };
const afterDraft = () => { loadFolders(true); if (role() === 'drafts') loadList(); };

async function closeCompose() {
  if (C.busy) return;
  if (!dirty()) return shut();
  busy(true, 'Saving…');
  try { await payload('draft'); shut(); window.rarlToast('Saved in Drafts.', 'success'); afterDraft(); }
  catch (e) { note('Not saved. ' + e.message); } finally { busy(false); }
}
form.addEventListener('submit', async e => {
  e.preventDefault(); if (C.busy) return;
  const F = form.elements; people.hidden = true;
  if (![F.to, F.cc, F.bcc].some(i => i.value.trim())) { note('Add at least one recipient.'); F.to.focus(); return; }
  if (!F.subject.value.trim() && !await window.rarlConfirm('This email has no subject.', { title: 'Send without a subject?', ok: 'Send', danger: false })) { F.subject.focus(); return; }
  note(''); busy(true, 'Sending…');
  try {
    const r = await payload('send'); shut();
    window.rarlToast(r.saved ? 'Email sent.' : 'Email sent, but no copy could be kept in the Sent folder.', r.saved ? 'success' : 'info');
    if (C.src?.mode === 'reply') { const i = S.items.find(x => x.uid === C.src.uid); if (i && C.src.folder === S.folder) { i.answered = true; drawRows(); } }
    if (C.src?.mode === 'draft') afterDraft(); else if (role() === 'sent') loadList();
  } catch (e) { note(e.message); } finally { busy(false); }
});
C.dlg.addEventListener('cancel', e => { e.preventDefault(); if (!people.hidden) people.hidden = true; else closeCompose(); });
form.addEventListener('click', async e => {
  const t = e.target.closest('button'); if (!t) return;
  if (t.dataset.c === 'close') closeCompose();
  if (t.dataset.c === 'cc') { showCc(true); form.elements.cc.focus(); }
  if (t.dataset.drop) { C[t.dataset.drop].splice(+t.dataset.i, 1); note(''); drawFiles(); }
  if (t.dataset.cmd) {
    let v = null;
    if (t.dataset.cmd === 'createLink') { v = (prompt('Web address for the link') || '').trim(); if (!v) return; if (!/^(https?:\/\/|mailto:)/i.test(v)) v = 'https://' + v; }
    ed.contentWindow.focus();
    if (v && edDoc().getSelection().isCollapsed) edDoc().execCommand('insertHTML', false, `<a href="${esc(v)}">${esc(v)}</a>`); else edDoc().execCommand(t.dataset.cmd, false, v);
  }
  if (t.dataset.c === 'discard') {
    const saved = C.src?.mode === 'draft';
    if ((saved || dirty()) && !await window.rarlConfirm(saved ? 'This draft will be deleted.' : 'What you wrote will be lost.', { title: 'Discard this email?', ok: 'Discard', danger: true })) return;
    const s = C.src; shut();
    if (saved) try { await api({ do: 'act', box: s.box, folder: s.folder, v: s.v, uids: s.uid, act: 'erase' }); afterDraft(); } catch (x) { fail(x); }
  }
});
form.addEventListener('mousedown', e => { if (e.target.closest('[data-cmd]')) e.preventDefault(); });   // keep the text selected
$('#ib-attach').addEventListener('change', e => { addFiles([...e.target.files]); e.target.value = ''; });
C.dlg.addEventListener('dragover', e => e.preventDefault());
C.dlg.addEventListener('drop', e => { e.preventDefault(); if (e.dataTransfer.files.length) addFiles([...e.dataTransfer.files]); });
form.elements.box.addEventListener('change', e => {   // the other mailbox's signature, unless it was edited
  const d = edDoc(), old = $('.rarl-sig', d), tmp = d.createElement('div'); tmp.innerHTML = sigHtml(C.box);
  if (old && old.closest('blockquote')) { C.box = +e.target.value; return; }
  if (old && old.textContent.trim() === tmp.textContent.trim()) { const h = sigHtml(e.target.value); if (h) old.outerHTML = h; else old.remove(); }
  else if (!old && !tmp.textContent && C.src?.mode !== 'draft') { const h = sigHtml(e.target.value); if (h) (d.body.firstElementChild || d.body).insertAdjacentHTML(d.body.firstElementChild ? 'afterend' : 'beforeend', h); }
  C.box = +e.target.value;
});
window.addEventListener('beforeunload', e => { if (dirty()) e.preventDefault(); });

// Members suggested while typing an address
let pTimer, pRun = 0, pField = null, pOn = -1;
const cut = v => { let q = false, at = 0; [...v].forEach((c, i) => { if (c === '"') q = !q; if (!q && (c === ',' || c === ';')) at = i + 1; }); return at; };
function pick(li) { const v = pField.value; pField.value = v.slice(0, cut(v)) + (cut(v) ? ' ' : '') + li.dataset.v + ', '; people.hidden = true; pField.focus(); }
for (const n of ['to', 'cc', 'bcc']) {
  const f = form.elements[n];
  f.addEventListener('input', () => {
    clearTimeout(pTimer); const run = ++pRun, q = f.value.slice(cut(f.value)).trim();
    if (q.length < 2) { people.hidden = true; return; }
    pTimer = setTimeout(async () => {
      let r; try { r = await api({ do: 'people', q }); } catch { return; }
      if (run !== pRun || document.activeElement !== f) return;
      pField = f; pOn = -1; people.style.top = f.closest('label').offsetTop + f.closest('label').offsetHeight + 'px';
      people.innerHTML = r.people.map(p => `<li data-v="${esc(p.name ? `"${p.name.replace(/["\\]/g, '')}" <${p.email}>` : p.email)}"><b>${esc(p.name)}</b> <span>${esc(p.email)}</span></li>`).join('');
      people.hidden = !r.people.length;
    }, 200);
  });
  f.addEventListener('keydown', e => {
    const li = $$('li', people); if (people.hidden || !li.length) { if (e.key === 'Enter') e.preventDefault(); return; }
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); pOn = (pOn + (e.key === 'ArrowDown' ? 1 : -1) + li.length) % li.length; li.forEach((x, i) => x.classList.toggle('on', i === pOn)); }
    if (e.key === 'Enter' || (e.key === 'Tab' && pOn >= 0)) { e.preventDefault(); pick(li[Math.max(0, pOn)]); }
  });
  f.addEventListener('blur', () => setTimeout(() => { if (document.activeElement !== f && pField === f) people.hidden = true; }, 150));
}
people.addEventListener('mousedown', e => { const li = e.target.closest('li'); if (li) { e.preventDefault(); pick(li); } });

// ── Page controls ──
function go(folder, box) {
  if (box && box !== S.box) { S.box = box; S.folders = []; foldersEl.innerHTML = ''; $('#ib-box').value = box; S.folder = folder; loadFolders(); }
  S.folder = folder; S.q = ''; S.v = 0; $('#ib-search').elements.q.value = ''; setFilter(''); delete ib.dataset.menu;
  closeMessage(); drawFolders(); loadList();
}
function setFilter(f) { S.filter = f; $$('#ib-filters button').forEach(b => b.setAttribute('aria-pressed', b.dataset.filter === f)); }
foldersEl.addEventListener('click', e => { const b = e.target.closest('[data-folder]'); if (b) go(b.dataset.folder); });
$('#ib-box').addEventListener('change', e => go('INBOX', +e.target.value));
$('#ib-new').addEventListener('click', () => compose('new'));
$('#ib-menu').addEventListener('click', () => { ib.dataset.menu === 'open' ? delete ib.dataset.menu : ib.dataset.menu = 'open'; });
document.addEventListener('click', e => { if (ib.dataset.menu && !e.target.closest('#ib-menu, #ib-folders')) delete ib.dataset.menu; });
$('#ib-reload').addEventListener('click', () => { loadList(); loadFolders(); });
$('#ib-filters').addEventListener('click', e => { const b = e.target.closest('[data-filter]'); if (b) { setFilter(b.dataset.filter); loadList(); } });
let sTimer; const search = () => { clearTimeout(sTimer); const q = $('#ib-search').elements.q.value.trim(); if (q !== S.q) { S.q = q; loadList(); } };
$('#ib-search').addEventListener('submit', e => { e.preventDefault(); search(); });
$('#ib-search').addEventListener('input', () => { clearTimeout(sTimer); sTimer = setTimeout(search, 500); });
$('#ib-all').addEventListener('change', e => { S.picked = new Set(e.target.checked ? S.items.map(i => i.uid) : []); drawRows(); drawBulk(); });
$('#ib-bulk').addEventListener('click', e => { const b = e.target.closest('[data-act]'); if (b) act(b.dataset.act, [...S.picked]); });
rowsEl.addEventListener('change', e => { const u = +e.target.closest('.ib-row')?.dataset.uid; if (!u) return; e.target.checked ? S.picked.add(u) : S.picked.delete(u); drawBulk(); });
rowsEl.addEventListener('click', e => {
  if (e.target.closest('[data-retry]')) { loadList(); loadFolders(); return; }
  const more = e.target.closest('[data-more]'); if (more) { more.disabled = true; more.textContent = 'Loading…'; loadList(true); return; }
  const u = +e.target.closest('.ib-row')?.dataset.uid; if (!u) return;
  const star = e.target.closest('.ib-star'); if (star) { act(S.items.find(i => i.uid === u).starred ? 'unstar' : 'star', [u]); return; }
  if (e.target.closest('.ib-open')) openMessage(u);
});
readEl.addEventListener('click', e => {
  const a = e.target.closest('[data-act]')?.dataset.act; if (!a) return;
  if (a === 'back') closeMessage();
  else if (a === 'images') { e.target.closest('.ib-img').remove(); frame(true); }
  else if (['reply', 'replyall', 'forward'].includes(a)) compose(a, S.msg);
  else if (a === 'unread') { const u = S.uid; closeMessage(); act('unread', [u]); }
  else act(a, [S.uid]);
});
readEl.addEventListener('change', e => { if (e.target.matches('.ib-move') && e.target.value) act('move', [S.uid], e.target.value); });
window.addEventListener('popstate', () => {
  const h = fromHash();
  if (h.box !== S.box || h.folder !== S.folder) go(h.folder, h.box);
  if (h.uid && h.uid !== S.uid) openMessage(h.uid, false); else if (!h.uid && S.uid) closeMessage();
});

// ── New mail, once a minute while the page is in view ──
setInterval(async () => {
  if (document.hidden || C.busy) return;
  loadFolders(true);
  if (S.q || S.filter || !S.v) return;
  const run = listRun, box = S.box, folder = S.folder;
  try {
    const r = await api({ do: 'list', box, folder, page: 0, quiet: 1 });
    if (run !== listRun || box !== S.box || folder !== S.folder) return;
    if (r.v !== S.v) { loadList(); return; }
    const oldest = r.more && r.items.length ? r.items[r.items.length - 1].uid : 0;
    S.items = r.items.concat(S.items.filter(i => i.uid < oldest));
    const left = new Set(S.items.map(i => i.uid)); S.picked.forEach(u => { if (!left.has(u)) S.picked.delete(u); });
    if (!rowsEl.contains(document.activeElement)) drawRows(); drawBulk();
  } catch { /* the next minute tries again */ }
}, 60000);

// ── Start ──
const h0 = fromHash(); S.box = h0.box; S.folder = h0.folder; $('#ib-box').value = S.box;
idle(); loadFolders(); loadList(); if (h0.uid && !CFG.to) openMessage(h0.uid, false);
if (CFG.to) { compose('new', null, CFG.to + ', '); history.replaceState(null, '', 'inbox.php'); }
})();
