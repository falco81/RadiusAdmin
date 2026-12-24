import { t, tn, has, getLang, setLang, parse, dur, fDT, bytes, num, LANGS } from './i18n.js';

// ---- DOM ----
const SVG = 'http://www.w3.org/2000/svg';
export function h(tag, attrs, ...kids) {
  const [name, ...cls] = tag.split('.');
  const svg = ['svg', 'path', 'g', 'rect', 'line', 'text', 'circle'].includes(name);
  const e = svg ? document.createElementNS(SVG, name) : document.createElement(name || 'div');
  if (cls.length) e.setAttribute('class', cls.join(' '));
  if (attrs !== null && (typeof attrs !== 'object' || attrs instanceof Node || Array.isArray(attrs))) { kids.unshift(attrs); attrs = null; }
  for (const [k, v] of Object.entries(attrs || {})) {
    if (v === undefined || v === null || v === false) continue;
    if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
    else if (k === 'css') for (const [p, x] of Object.entries(v)) e.style.setProperty(p, x);
    else if (k === 'value' && !svg) e.value = v;
    else if (k === 'checked' || k === 'disabled' || k === 'selected') e[k] = !!v;
    else e.setAttribute(k, v === true ? '' : v);
  }
  add(e, kids);
  return e;
}
function add(e, kids) { for (const k of kids.flat(5)) if (k !== null && k !== undefined && k !== false && k !== '') e.append(k instanceof Node ? k : document.createTextNode(k)); }
const ICONS = {
  home: 'M4 11l8-7 8 7v9h-5v-6H9v6H4z', wifi: 'M2.5 9a14 14 0 0 1 19 0M5.8 12.6a9 9 0 0 1 12.4 0M9 16.2a4.3 4.3 0 0 1 6 0M12 19.6v.01', device: 'M7 3h10v18H7zM11 18h2', key: 'M14.5 9.5a4 4 0 1 0-3.7 4L13 15.500h2v2h2v2h3v-3.200l-5.800-5.800', signin: 'M14 4h5v16h-5M4 12h11M11 8l4 4-4 4',
  users: 'M9 11a3.500 3.500 0 1 0 0-7 3.500 3.500 0 0 0 0 7M2.500 20c0-3.600 2.900-6 6.500-6s6.500 2.400 6.500 6M16 4.500a3.500 3.500 0 0 1 0 6.300M18 14.500c2.200.8 3.500 2.800 3.500 5.500', group: 'M4 5h7v6H4zM13 13h7v6h-7zM7.500 11v5H13M16.500 13V8H11', ap: 'M4 14h16v5H4zM8 16.500h.01M12 14v-3M7.500 8a6.300 6.300 0 0 1 9 0M10 10.300a2.900 2.900 0 0 1 4 0', server: 'M4 4h16v6H4zM4 14h16v6H4zM8 7h.01M8 17h.01', backup: 'M4 7c0-1.700 3.600-3 8-3s8 1.300 8 3-3.600 3-8 3-8-1.300-8-3M4 7v10c0 1.700 3.600 3 8 3s8-1.300 8-3V7M4 12c0 1.700 3.600 3 8 3s8-1.300 8-3',
  gear: 'M12 15.200a3.200 3.200 0 1 0 0-6.400 3.200 3.200 0 0 0 0 6.400M12 2.800v3M12 18.200v3M2.800 12h3M18.200 12h3M5.500 5.500l2.100 2.100M16.400 16.400l2.100 2.100M18.500 5.500l-2.100 2.100M7.600 16.400l-2.100 2.100', search: 'M10.500 17a6.500 6.500 0 1 0 0-13 6.500 6.500 0 0 0 0 13M15.300 15.300L20 20', plus: 'M12 5v14M5 12h14', x: 'M6 6l12 12M18 6L6 18', check: 'M5 12.500l4.500 4.500L19 7.500', alert: 'M12 4L2.800 20h18.400zM12 10v4.500M12 17.300v.01', info: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18M12 11v5.500M12 7.700v.01',
  left: 'M14.500 6L8.500 12l6 6', right: 'M9.500 6l6 6-6 6', down: 'M12 4v14M6.500 12.500L12 18l5.500-5.500', up: 'M12 20V6M6.500 11.500L12 6l5.500 5.500', edit: 'M4 20l1-4.500L16 4.500 19.500 8 8.500 19zM13.500 7l3.500 3.500', trash: 'M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5', copy: 'M9 9h11v11H9zM5 15H4V4h11v1', eye: 'M2.500 12S6 5.500 12 5.500 21.500 12 21.500 12 18 18.500 12 18.500 2.500 12 2.500 12M12 14.700a2.700 2.700 0 1 0 0-5.400 2.700 2.700 0 0 0 0 5.400', dice: 'M4 4h16v16H4zM8.500 8.500h.01M15.500 15.500h.01M12 12h.01M15.500 8.500h.01M8.500 15.500h.01', refresh: 'M20 5v5h-5M4 19v-5h5M19 10a7.500 7.500 0 0 0-13.500-2M5 14a7.500 7.500 0 0 0 13.500 2', get: 'M12 4v11M7 10.500L12 15.500l5-5M4 20h16',
  user: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8M4.500 21c0-4 3.300-6.500 7.500-6.500s7.500 2.500 7.500 6.500', off: 'M7 6.500a8 8 0 1 0 10 0M12 3v9', lock: 'M6 11h12v9H6zM8.500 11V8a3.500 3.500 0 0 1 7 0v3', menu: 'M4 7h16M4 12h16M4 17h16', shield: 'M12 3l8 3v6c0 5-3.500 7.700-8 9-4.500-1.300-8-4-8-9V6z', cut: 'M3 3l18 18M8.500 5.500A14 14 0 0 1 21.500 9M5.800 12.600a9 9 0 0 1 3-2M2.500 9A14 14 0 0 1 5 7.200M9 16.200a4.300 4.300 0 0 1 6 0M12 19.600v.01', moon: 'M20 14.500A8.500 8.500 0 0 1 9.500 4a8.500 8.500 0 1 0 10.500 10.500',
};
export const icon = (n) => h('svg.i', { viewBox: '0 0 24 24', 'aria-hidden': 'true' }, h('path', { d: ICONS[n] }));

// ---- state and API ----
export const S = { me: null, csrf: '', version: '', host: '', skew: 0, nas: [], unifi: { enabled: false, clients: [], aps: [] }, health: null, update: null };
export const isAdmin = () => S.me?.role === 'admin';
export const now = () => new Date(Date.now() + S.skew);
export class ApiErr extends Error { constructor(e, status) { super(e.code); Object.assign(this, e, { status }); } }
export const errText = (e) => (has('err.' + e.code) ? t('err.' + e.code, { d: typeof e.detail === 'string' ? e.detail : '' }) : e instanceof ApiErr ? t('err.internal') : String(e.message || e));
let onAuth = () => {};
export const setAuthHandler = (f) => { onAuth = f; };
export async function api(method, path, body, retry = true) {
  let r;
  try {
    r = await fetch('/api/' + path, { method, headers: { 'X-CSRF-Token': S.csrf, ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : method === 'GET' ? undefined : '{}', credentials: 'same-origin' });
  } catch { throw new ApiErr({ code: 'network' }, 0); }
  let j;
  try { j = await r.json(); } catch { throw new ApiErr({ code: r.status >= 502 ? 'network' : 'internal' }, r.status); }
  if (j.now) S.skew = parse(j.now) - Date.now();
  if (j.error) {
    if (j.error.code === 'auth.csrf' && retry) { S.csrf = (await api('GET', 'me')).csrf; return api(method, path, body, false); }
    if (j.error.code === 'auth.required' && S.me) onAuth();
    throw new ApiErr(j.error, r.status);
  }
  return j.data;
}
export const get = (p) => api('GET', p);
// Names may contain "/" or "%": path segments are encoded twice.
export const seg = (s) => encodeURIComponent(encodeURIComponent(s));
export const qs = (o) => new URLSearchParams(Object.entries(o).filter(([, v]) => v !== '' && v !== undefined && v !== null)).toString();

// Navigation lives in app.js, which registers itself here.
export const nav = {};
export const go = (...a) => nav.go(...a);
export const reload = () => nav.reload();
export const guard = { dirty: false };

// ---- shared bits ----
export const link = (page, params) => '#/' + page + (params && Object.keys(params).length ? '?' + qs(params) : '');
export function since(s) { const d = parse(s); return d ? (now() - d) / 1000 : 0; }
export const ago = (s) => { const x = since(s); return !s ? t('never') : x < 45 ? t('now') : t('ago', { t: dur(x) }); };
export const agoEl = (s) => h('span.nowrap', { 'data-ago': s || '', title: s ? fDT(s) : '' }, ago(s));
export const durEl = (s) => h('span.nowrap', { 'data-since': s }, dur(since(s)));
setInterval(() => {
  for (const e of document.querySelectorAll('[data-ago]')) if (e.dataset.ago) e.textContent = ago(e.dataset.ago);
  for (const e of document.querySelectorAll('[data-since]')) e.textContent = dur(since(e.dataset.since));
}, 5000);
export const btn = (label, ic, on, cls = '', extra = {}) => h('button.btn' + cls, { type: 'button', onclick: on, ...extra }, ic && icon(ic), label);
export const ibtn = (label, ic, on) => h('button.icon', { type: 'button', title: label, 'aria-label': label, onclick: (e) => { e.stopPropagation(); on(e); } }, icon(ic));
export const tag = (text, cls = '', ic) => h('span.tag' + (cls ? '.' + cls : ''), ic && icon(ic), text);
export const empty = (ic, a, b, act) => h('div.empty', icon(ic), h('h3', a), b && h('p', b), act);
export const note = (cls, ic, ...kids) => h('div.note' + (cls ? '.' + cls : ''), icon(ic), h('div', ...kids));
export const facts = (list) => h('dl.facts', list.filter((x) => x && x[1] !== '' && x[1] !== null && x[1] !== undefined).map(([a, b]) => [h('dt', a), h('dd', b)]));
export function head(title, lead, ...acts) { return h('div.head', h('div', h('h1', title), lead && h('p', lead)), acts.flat().some(Boolean) && h('div.acts', acts)); }
/** Access points keep one color everywhere, in the order they were added. */
export function apColor(ip) { const i = S.nas.findIndex((n) => n.address === ip || (n.name && n.name === ip)); return i < 0 || i > 7 ? 'var(--ink-2)' : `var(--s${i + 1})`; }
export const apEl = (name, ip) => h('span.ap', h('span.dot', { css: { background: apColor(ip) } }), name);
export const uni = (mac) => S.unifi.clients.find((c) => c.mac === mac);
export function signal(c) {
  if (!c || c.signal === null) return null;
  const n = c.signal >= -60 ? 4 : c.signal >= -67 ? 3 : c.signal >= -75 ? 2 : 1;
  return h('span.nowrap', { title: [c.band, c.channel && t('nas.channel', { n: c.channel }), c.standard].filter(Boolean).join(', ') }, h('span.sig' + (n > 2 ? '' : n === 2 ? '.mid' : '.low'), { 'aria-hidden': 'true' }, [1, 2, 3, 4].map((i) => h('i' + (i <= n ? '.on' : '')))), ` ${c.signal} dBm`);
}
export function stateTag(s) { return s === 'online' ? tag([h('span.live'), t('st.online')], 'good') : s === 'ended' ? tag(t('st.ended')) : tag(t('st.' + s), 'warn'); }
export function reason(r) {
  if (!r) return t('rs.none');
  const m = [[/^blocked$/, 'blocked'], [/expire/i, 'expired'], [/previously rejected/i, 'rule'], [/incorrect|does not match|MS-CHAP2-Response|Password verification/i, 'password'], [/No .*password|known good|No Auth-Type found/i, 'nouser'], [/unfinished|timed? ?out|session/i, 'unfinished'], [/certificate|TLS|unknown ca|verify/i, 'cert']].find(([x]) => x.test(r));
  return m ? t('rs.' + m[1]) : r;
}
export function table(cols, rows, onRow) {
  return h('div.scroll', h('table', h('thead', h('tr', cols.map((c) => h('th' + (c.num ? '.num' : ''), { scope: 'col', 'aria-sort': c.sorted }, c.sort ? h('button', { onclick: c.sort }, c.label, c.sorted ? (c.sorted === 'ascending' ? ' ↑' : ' ↓') : '') : c.label ?? h('span.sr', c.sr || ''))))),
    h('tbody', rows.map((r) => {
      const tr = h('tr' + (onRow ? '.go' : ''), cols.map((c) => h('td' + (c.num ? '.num' : ''), c.cell(r))));
      if (onRow) { tr.tabIndex = 0; tr.addEventListener('click', (e) => { if (!e.target.closest('a,button')) onRow(r); }); tr.addEventListener('keydown', (e) => { if (e.key === 'Enter' && e.target === tr) onRow(r); }); }
      return tr;
    }))));
}
export function pager(d, go) { return d.pages > 1 && h('div.pager', h('span', t('page', { a: num(d.page), b: num(d.pages) })), btn(t('newer'), 'left', () => go(d.page - 1), '', { disabled: d.page <= 1 }), btn(t('older'), 'right', () => go(d.page + 1), '', { disabled: d.page >= d.pages })); }
export const traffic = (up, down) => h('span.nowrap', { title: `${t('c.down')} / ${t('c.up')}` }, '↓ ' + bytes(down), ' ', h('span.muted', '↑ ' + bytes(up)));

// ---- toasts, dialogs, forms ----
const box = h('div.toasts', { role: 'status', popover: 'manual' });
export function toast(text, bad) {
  document.body.append(box);
  const e = h('div.toast' + (bad ? '.bad' : ''), icon(bad ? 'alert' : 'check'), text);
  box.append(e);
  try { box.hidePopover(); } catch { /* not open */ }
  box.showPopover?.();
  setTimeout(() => { e.remove(); }, bad ? 9000 : 3500);
}
export async function tryDo(fn, ok) { try { const r = await fn(); if (ok) toast(ok); return r ?? true; } catch (e) { toast(errText(e), true); return null; } }
export function sheet(title, sub, build) {
  const d = h('dialog.sheet', { 'aria-label': title });
  const close = () => d.close();
  d.addEventListener('close', () => d.remove());
  d.addEventListener('mousedown', (e) => { if (e.target === d) d.dataset.out = 1; });
  d.addEventListener('click', (e) => { if (e.target === d && d.dataset.out && !d.querySelector('form')) close(); });
  const inner = h('div.in', h('header', h('div', h('h2', title), sub && h('div.muted', sub)), ibtn(t('close'), 'x', close)));
  d.append(inner); add(inner, [build(close)].flat()); document.body.append(d); d.showModal();
  d.querySelector('.body input:not([type=checkbox]):not([type=radio])')?.focus();
  return d;
}
export function ask(title, text, action, danger = true) {
  return new Promise((res) => {
    const d = h('dialog.ask', { 'aria-label': title }, h('h2', title), text && h('p.muted', text), h('div.foot', btn(t('cancel'), null, () => { d.close(); }), btn(action, null, () => { d.returnValue = 'y'; d.close('y'); }, '.main' + (danger ? '.danger' : ''))));
    d.addEventListener('close', () => { d.remove(); res(d.returnValue === 'y'); });
    document.body.append(d); d.showModal();
  });
}
let fid = 0;
export function field(name, label, input, hint) { const id = 'f' + ++fid; input.id ||= id; return h('div.field', { 'data-field': name }, label && h('label.lb', { for: input.id }, label), input.dataset.wrap ? input : input, hint && h('div.hint', hint)); }
export const inp = (name, value, extra = {}) => h('input', { type: 'text', name, value: value ?? '', autocomplete: 'off', spellcheck: 'false', ...extra });
/** Second input for a new password; form() refuses to send the form when the two differ. */
export const repeat = (name) => field(name + '_repeat', t('pw.repeat'), inp(name + '_repeat', '', { type: 'password', autocomplete: 'new-password', 'data-repeat': name }));
export function choice(name, options, value) { const s = h('select', { name }, options.map(([v, l]) => h('option', { value: v, selected: v === value }, l))); return s; }
export function toggle(name, label, hint, on, onchange) { return h('label.switch', { 'data-field': name }, h('input', { type: 'checkbox', name, checked: on, onchange }), h('span', h('b', label), hint && h('small', hint))); }
export function segment(options, value, on) { const e = h('div.seg', { role: 'group' }, options.map(([v, l]) => h('button', { type: 'button', 'aria-pressed': String(v === value), onclick: () => { for (const b of e.children) b.setAttribute('aria-pressed', String(b.dataset.v === String(v))); on(v); }, 'data-v': v }, l))); return e; }
export function values(form) { const o = {}; for (const e of form.elements) if (e.name) { if (e.type === 'checkbox') { if (e.dataset.list) (o[e.name] ||= []).push(...(e.checked ? [e.value] : [])); else o[e.name] = e.checked; } else o[e.name] = e.value; } return o; }
export function form(kids, foot, submit) {
  const f = h('form', { novalidate: true, onsubmit: async (ev) => {
    ev.preventDefault();
    const b = f.querySelector('[type=submit]') || f.parentElement.querySelector(`[form="${f.id}"]`);
    if (b?.disabled) return;
    for (const x of f.querySelectorAll('.err')) x.remove();
    for (const x of f.querySelectorAll('[data-field].bad')) x.classList.remove('bad');
    if (b) b.disabled = true;
    try {
      const v = values(f);
      for (const x of f.querySelectorAll('[data-repeat]')) {
        if (x.value !== v[x.dataset.repeat] && !x.closest('[hidden]')) throw new ApiErr({ code: 'password.mismatch', field: x.name }, 0);
        delete v[x.name];
      }
      await submit(v, f);
    } catch (e) {
      const at = e.field && f.querySelector(`[data-field="${e.field}"]`);
      const box = h('div.err', { role: 'alert' }, errText(e), e.code === 'config.invalid' && e.detail && h('pre.code', e.detail));
      if (at) { at.classList.add('bad'); at.append(box); at.closest('details')?.setAttribute('open', ''); at.scrollIntoView({ block: 'nearest' }); at.querySelector('input,textarea')?.focus(); } else (f.querySelector('.body') || f).append(box), box.scrollIntoView({ block: 'nearest' });
    } finally { if (b) b.disabled = false; }
  }, oninput: (ev) => { const at = ev.target.closest('[data-field].bad'); if (at) { at.classList.remove('bad'); at.querySelector('.err')?.remove(); } } }, kids, foot);
  return f;
}
export const submitBtn = (label) => h('button.btn.main', { type: 'submit' }, label);
export async function copy(text) {
  try { await navigator.clipboard.writeText(text); } catch { const a = h('textarea', { value: text }); (document.querySelector('dialog[open]') || document.body).append(a); a.select(); document.execCommand('copy'); a.remove(); }
  toast(t('copied'));
}
export function secret(n, set) { const c = set || 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789'; let s = ''; const r = new Uint32Array(n); crypto.getRandomValues(r); for (const x of r) s += c[x % c.length]; return s; }
export const langSwitch = (on) => h('div.lang', { role: 'group', 'aria-label': t('language') }, LANGS.map((l) => h('button', { type: 'button', 'aria-pressed': String(getLang() === l), lang: l, title: l === 'en' ? 'English' : 'Čeština', onclick: () => on(l) }, l.toUpperCase())));
export function useLang(l) { setLang(l); try { localStorage.setItem('rd-lang', l); } catch { /* storage blocked */ } }
export { t, tn };
