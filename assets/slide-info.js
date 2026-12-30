/**
 * Reads the talk title, speaker and affiliation from the title page of a PDF.
 * Runs in the admin's browser on the text pdf.js finds; nothing is uploaded.
 *
 * The title page is not always page 1: many decks open with a cover picture. The
 * PDF's own "title" property is ignored on purpose, because decks made from a
 * template carry the title of whatever was presented first.
 *
 *   pageLines(textContent, viewport) → {w, h, lines: [{t, s, x, y, r}]}   (s = font size, y from the top)
 *   titleInfo(pages, fileName)       → {page, title, speaker, affiliation, from: 'page' | 'file'}
 */
const word = s => new RegExp('(?<![\\p{L}\\p{N}_])(?:' + s + ')(?![\\p{L}\\p{N}_])', 'iu');

const HONOR  = /^(?:(?:assoc(?:iate)?|asst|assistant)\.?\s+)?(?:prof(?:essor)?|dr|mr|mrs|ms|miss|engr?|ing|ir)(?:\.\s*|\s+)/i;
const DEGREE = /[\s,]+(?:ph\.?\s?d|m\.?\s?sc|b\.?\s?sc|m\.?\s?eng|m\.?d|mba|dr\.?-?ing|fieee|smieee)\.?(?=$|[\s,])/gi;
const ORG    = word('universit\\p{L}*|univ|uni|institut\\p{L}*|polytech\\p{L}*|politecn\\p{L}*|college|school|facult\\p{L}*|facultad|department|departamento|dept|laborator\\p{L}*|laboratoire|labs?|cent(?:er|re)|centro|academ\\p{L}*|foundation|hospital|compan(?:y|ies)|corporation|corp|inc|ltd|llc|gmbh|ministry|agency|council|cnrs|inria|hochschule|[ée]cole|escuela');
const ORG_HAN = /大学|学院|研究|公司|实验室/;
const ROLE   = word('student|professor|prof|researcher|lecturer|engineer|scientist|ceo|cto|coo|md|director|chair\\p{L}*|president|founder|co-founder|manager|fellow|post-?doc\\p{L}*|candidate|member|head|dean|reader|instructor|assistant');
const EVENT  = word('webinar|conference|symposium|congress|summit|seminar|workshop|riw\\s*\\d*');
const AGENDA = /^(?:today['’]s\s+)?(?:webinar\s+|speech\s+|talk\s+)?(?:agenda|outline|contents?|table of contents|overview|introduction|index)\b.{0,12}$/i;
const REF    = /^(?:paper\s*(?:ref|\+|doi)|ref(?:erence)?s?\b|doi\b|cite|citation|published in|based on)/i;
const MONTH  = '(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\\.?';
const DATE   = new RegExp('\\b\\d{1,4}[/.-]\\d{1,2}[/.-]\\d{1,4}\\b|\\b' + MONTH + '\\s+\\d{1,2}\\b|\\b\\d{1,2}(?:st|nd|rd|th)?\\s+' + MONTH + '(?:\\s|,|$)|\\b' + MONTH + '\\s+(?:19|20)\\d\\d\\b|\\b\\d{1,2}[:h]\\d{2}\\b', 'i');
const LINK   = /https?:|www\.|\S+@\S+\.\S|\bdoi\.org|\b10\.\d{4,}\/|\b[\w-]+\.(?:com|org|net|io|edu)\b/i;
const BLANK  = /^\[[^\]]*\b(?:date|time|name|title|affiliation|your|insert|speaker)\b[^\]]*\]$|^(?:click to (?:add|edit)|your (?:name|title))/i;
// Words that appear in titles and slogans but hardly ever in a person's name.
const TOPIC  = word('a|an|the|of|for|in|on|and|or|to|with|from|by|at|using|via|towards?|between|based|into|robot\\p{L}*|automat\\p{L}*|autonom\\p{L}*|system\\p{L}*|design\\p{L}*|sens(?:or|ing)\\p{L}*|learning|intelligen\\p{L}*|network\\p{L}*|technolog\\p{L}*|engineering|control\\p{L}*|data|model\\p{L}*|analysis|application\\p{L}*|digital|twins?|smart|innovation|international|global|future|method\\p{L}*|development|industr\\p{L}*|science|sciences|vision|computer|machine|human|energy|expo|lab|online|virtual|project|report|session|keynote|lecture|presentation|slides|template|format|speech|talk|thank|thanks|welcome|questions|connect|share|collaborate|abstract|keywords|final|draft|version|copy');
const PARTICLE = /^(?:de|da|do|dos|das|del|della|di|van|von|der|den|bin|binti|ibn|al|el|la|le|y|e|ter|ten|zu)$/;
const LABEL = {
  title: /^(?:(?:presentation|talk|paper|lecture)\s+)?(?:title|topic)\s*[:：]\s*/i,
  who: /^(?:(?:speakers?|presenters?|authors?|lecturer|name|presented by|prepared by|delivered by)\s*(?:[:：]\s*|$|(?<=by)\s+)|by\s*[:：]\s*|by\s+(?=\p{Lu}))/iu,
  org: /^(?:affiliations?|organi[sz]ation|institution|company)\s*[:：]\s*/i,
};

const tidy = s => s.replace(/[\u200b-\u200d\ufeff]/g, '').replace(/\s+/g, ' ').replace(/\(\s+/g, '(').replace(/\s+([,;:.)])/g, '$1').replace(/(\p{L})\(/gu, '$1 (').trim();
const unspace = s => /^(?:\p{L}\s){3,}\p{L}$/u.test(s) ? s.replace(/\s/g, '') : s;       // "A G E N D A"
const letters = s => (s.match(/\p{L}/gu) || []).length;

export function pageLines(text, viewport) {
  const parts = [];
  for (const i of text.items) {
    if (!i.str || !i.str.trim()) continue;
    const [a, b, c, d, e, f] = i.transform;
    if (Math.abs(b) > Math.abs(a) * .2) continue;                  // sideways text
    const [x, y] = viewport.convertToViewportPoint(e, f), s = Math.hypot(c, d);
    if (s < 1 || x < -5 || y < -5 || x > viewport.width + 5 || y > viewport.height + 5) continue;
    parts.push({t: i.str, s, x, y, r: x + i.width * viewport.scale});
  }
  parts.sort((p, q) => p.y - q.y || p.x - q.x);
  const rows = [];
  for (const p of parts) {
    const row = rows.findLast(r => Math.abs(r.y - p.y) < Math.max(r.s, p.s) * .45);
    if (row) { row.parts.push(p); if (p.s > row.s) { row.s = p.s; row.y = p.y; } } else rows.push({y: p.y, s: p.s, parts: [p]});
  }
  const lines = [];
  for (const row of rows) {
    let cur = null;
    for (const p of row.parts.sort((p, q) => p.x - q.x)) {
      const gap = cur ? p.x - cur.r : 0;
      if (cur && Math.abs(p.x - cur.x0) < p.s * .15 && p.t === cur.last) continue;       // drawn twice for a shadow
      if (!cur || gap > row.s * 2.5) lines.push(cur = {t: p.t, s: p.s, x: p.x, y: row.y, r: p.r});
      else { cur.t += (gap > row.s * .12 && !/\s$/.test(cur.t) && !/^\s/.test(p.t) ? ' ' : '') + p.t; cur.r = Math.max(cur.r, p.r); cur.s = Math.max(cur.s, p.s); }
      cur.last = p.t; cur.x0 = p.x;
    }
  }
  return {w: viewport.width, h: viewport.height, lines: lines.map(({t, s, x, y, r}) => ({t: unspace(tidy(t)), s, x, y, r}))};
}

/** The name, cleaned, when the text looks like one or several people; '' otherwise. sure = has Dr, Prof, PhD… */
function people(text) {
  const parts = text.replace(/(?<=\p{L})[\d¹²³⁴⁵⁶⁷⁸⁹*†‡]+(?:,[\d*†‡]+)*/gu, '').replace(DEGREE, m => m.replace(',', '')).split(/\s*[,;&]\s*|\s+and\s+/i).filter(Boolean);
  let sure = false; const names = [];
  for (const part of parts) {
    let bare = part.trim();
    const had = bare; while (HONOR.test(bare)) bare = bare.replace(HONOR, '');
    bare = (' ' + bare).replace(DEGREE, '').trim();
    const strong = bare !== had, ws = bare.split(/\s+/);
    if (/^\p{Script=Han}{2,4}$/u.test(bare)) { names.push(had); continue; }
    if (/[\d_:!?/\\]/.test(bare) || ws.length > 6 || ws.length < (strong ? 1 : 2) || TOPIC.test(bare.replace(/(?<!\p{L})\p{Lu}\.(?!\p{L})/gu, '')) || ORG.test(bare) || ROLE.test(bare)) return null;
    if (!ws.every(w => /^\(?\p{Lu}[\p{L}'’.\-]*\)?$/u.test(w) || PARTICLE.test(w)) || letters(bare) < 3) return null;
    if (strong) sure = true;
    names.push(tidy(had));
  }
  return names.length ? {name: names.join(', '), sure, n: names.length} : null;
}

/** "M.Sc. Student, Department of X, Y" → "Department of X, Y"; '' when only a job title is left. */
function employer(text) {
  const segs = text.replace(/^[\d¹²³⁴⁵⁶⁷⁸⁹*†‡]{1,2}\s*(?=\p{Lu})/u, '').split(/\s*[,|｜]\s*|\s+(?:at|@)\s+/).filter(Boolean);
  while (segs.length && ROLE.test(segs[0]) && !ORG.test(segs[0])) segs.shift();
  return tidy(segs.join(', '));
}

const near = (a, b, k) => b.y - a.y <= Math.max(a.s, b.s) * k && a.x < b.r + a.s && b.x < a.r + a.s;
const join = ls => tidy(ls.reduce((o, l) => o + (!o ? '' : /\p{L}-$/u.test(o) ? '' : ' ') + l.t, ''));

function readPage(page, hint) {
  let lines = page.lines.filter(l => l.t && (letters(l.t) > 1 || /\p{Script=Han}/u.test(l.t))).sort((a, b) => a.y - b.y || a.x - b.x).map(l => ({...l}));
  const cut = lines.findIndex(l => /^abstract\b/i.test(l.t)); if (cut > 0) lines = lines.slice(0, cut);

  // Labels such as "Title:" say what follows, on the same line or the next one.
  let carry = '';
  lines = lines.filter(l => {
    l.t = l.t.replace(/^[|｜•·\-–—\s]+(?=\S)/, '');
    if (carry) { l.label = carry; carry = ''; }
    for (const [k, re] of Object.entries(LABEL)) if (re.test(l.t)) { l.t = l.t.replace(re, '').trim(); l.label = k; if (!l.t) { carry = k; return false; } }
    return true;
  });

  // Lines of one size that sit together form a block (a title over three lines, for example).
  const blocks = [];
  for (const l of lines) {
    const b = blocks.findLast(b => { const p = b.at(-1); return Math.abs(p.s - l.s) <= p.s * .1 && near(p, l, 1.65); });
    if (b && !(l.label && b.length && l.label !== b[0].label)) b.push(l); else blocks.push([l]);
  }
  for (const b of blocks) {
    const ref = REF.test(b[0].t), ev = b[0].label !== 'title' && EVENT.test(b[0].t);
    for (const l of b) {
      l.noise = ref || LINK.test(l.t) || BLANK.test(l.t) || (DATE.test(l.t) && l.label !== 'title') || /^\W*(?:online|virtual|zoom)\W*$/i.test(l.t) || (l.t.match(/\s[•·|]\s/g) || []).length > 1;
      l.event = ev;
    }
  }

  // Title: the biggest text, leaning towards the top; names, events and page furniture count for less.
  const cands = blocks.map(b => {
    const ls = b.filter(l => !l.noise && !l.done), text = join(ls); if (!ls.length || letters(text) < 3) return null;
    // Stop the title where the speaker begins, when both are set in one size.
    if (!ls[0].label || ls[0].label === 'title') { const stop = ls.findIndex((l, i) => i > 0 && (l.label === 'who' || (people(l.t)?.sure))); if (stop > 0) ls.length = stop; }
    const t = join(ls), who = people(t);
    let k = 1 - .35 * ls[0].y / page.h;
    if (ls[0].label === 'title') k *= 6; else if (ls[0].label) k = 0;
    if (ls[0].event) k *= .4;
    if (who) k *= who.sure ? .3 : .6;
    if (ORG.test(t) && (t.match(/,/g) || ROLE.test(t) || ls.length === 1)) k *= .6;
    if (t.length > 260) k *= .3;
    return {ls, t, score: ls[0].s * k, event: ls[0].event};
  }).filter(c => c && c.score > 0).sort((a, b) => b.score - a.score);
  const top = cands[0];
  if (!top) return null;
  let title = top.t; const used = new Set(top.ls);
  // "SSA 2027" over "Smart Sensor Asia Expo": a short headline and the line under it belong together.
  if (title.split(' ').length <= 2 && !top.ls[0].label) {
    const sub = cands.find(c => c !== top && c.ls[0].y > top.ls[0].y && c.ls[0].s >= top.ls[0].s * .7 && near(top.ls.at(-1), c.ls[0], 2.4) && !people(c.t) && !c.event);
    if (sub) { title += ': ' + sub.t; sub.ls.forEach(l => used.add(l)); }
  }
  title = tidy(title.replace(/^["“”']+(.*?)["“”']+$/, '$1')).slice(0, 300);

  // People, and what is written next to or under them.
  const rest = lines.filter(l => !used.has(l) && !l.noise), found = [], orgs = [], roles = [];
  const isOrg = t => ORG.test(t) || ORG_HAN.test(t);
  const org = t => { const e = employer(t); if (e && !(ROLE.test(e) && !isOrg(e))) { if (!orgs.some(o => o.toLowerCase() === e.toLowerCase())) orgs.push(e); } else if (tidy(t)) roles.push(tidy(t)); };
  let last = null;
  rest.forEach((l, i) => {
    const bar = l.t.split(/\s*[|｜]\s*|\s+[–—-]\s+/);
    let who = people(l.t), tail = '';
    if (!who && bar.length > 1 && (who = people(bar[0]))) tail = l.t.slice(l.t.indexOf(bar[0]) + bar[0].length).replace(/^[\s|｜–—-]+/, '');
    if (!who) { const c = l.t.indexOf(','); if (c > 0 && (isOrg(l.t.slice(c)) || ROLE.test(l.t.slice(c))) && (who = people(l.t.slice(0, c)))) tail = l.t.slice(c + 1); }
    if (who && !l.event && l.label !== 'org') {
      const next = rest[i + 1], proof = who.sure || l.label === 'who' || (tail && (isOrg(tail) || ROLE.test(tail))) || (next && near(l, next, 3.2) && (isOrg(next.t) || ROLE.test(next.t)) && !people(next.t))
        || who.name.toLowerCase().split(/[^\p{L}]+/u).some(w => w.length > 3 && hint.includes(w));
      found.push({...who, proof: !!proof, y: l.y}); last = l; if (tail) org(tail); return;
    }
    if (l.event) return;
    if (l.label === 'org' || isOrg(l.t) || (ROLE.test(l.t) && l.t.length < 90 && last)) { org(l.t); last = last && l; return; }
    // "Unifal - Brazil": no telling word, but directly under the speaker in the same style.
    if (last && near(last, l, 1.65) && Math.abs(last.s - l.s) <= last.s * .35 && l.t.length < 90) { org(l.t); last = l; } else last = null;
  });
  let who = found.filter(f => f.proof);
  if (!who.length && found.length === 1 && found[0].y > top.ls[0].y) who = found;
  const names = [...new Set(who.map(f => f.name))];
  return {title, speaker: names.join(', ').slice(0, 255), affiliation: (orgs.length ? orgs.join(', ') : names.length ? roles.join(', ') : '').slice(0, 255),
          event: top.event, agenda: AGENDA.test(title) || lines.some(l => l.s >= top.ls[0].s * .7 && AGENDA.test(l.t)), words: lines.filter(l => !l.noise).reduce((n, l) => n + l.t.split(' ').length, 0)};
}

/** "Talk02_Jane Doe - Swarm robotics.pdf" → speaker and title, without numbering and template words. */
export function fromFileName(name) {
  const s = name.replace(/\.[^.]+$/, '').replace(/[_\s]+/g, ' ').replace(/\s*\(\d+\)$/, '')
    .replace(/^(?:talk|slides?|presentation|session|lecture)\s*[-#]?\s*\d+\s*[-:.]?\s*/i, '').replace(/\b(?:(?:rev|final)?\s*format|rarl|international webinar|webinar|template)\b/gi, ' ').replace(/\s+/g, ' ').trim() || name.replace(/\.[^.]+$/, '');
  const m = s.match(/^(.{3,60}?)\s+[-–—]\s+(.{3,})$/);
  return m ? {speaker: m[1], title: m[2]} : {speaker: '', title: s};
}

export function titleInfo(pages, fileName = '') {
  const file = fromFileName(fileName), hint = fileName.toLowerCase();
  let spare = null;
  for (let i = 0; i < pages.length; i++) {
    const r = readPage(pages[i], hint);
    if (!r) continue;                                              // a cover picture
    if (r.agenda) break;                                           // the talk has started: there was no readable title page
    if (r.event && !r.speaker) { spare ??= {...r, page: i + 1}; continue; }   // only the event's name so far
    if (i > 0 && !r.speaker && !r.affiliation && r.words > 60) break;
    return {page: i + 1, title: r.title, speaker: r.speaker || file.speaker, affiliation: r.affiliation, from: 'page'};
  }
  if (spare) return {page: spare.page, title: spare.title, speaker: file.speaker, affiliation: '', from: 'page'};
  return {page: 1, title: file.title, speaker: file.speaker, affiliation: '', from: 'file'};
}

/** Opens nothing itself: pass a loaded pdf.js document. */
export async function readTitlePage(doc, fileName) {
  const pages = [];
  for (let n = 1; n <= Math.min(3, doc.numPages); n++) {
    const p = await doc.getPage(n);
    pages.push(pageLines(await p.getTextContent(), p.getViewport({scale: 1})));
  }
  return titleInfo(pages, fileName);
}
