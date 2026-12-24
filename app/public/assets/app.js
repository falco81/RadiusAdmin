import { nav, guard, S, h, t, icon, get, api, qs, link, isAdmin, ibtn, btn, empty, note, field, inp, form, submitBtn, langSwitch, useLang, setAuthHandler, errText, ask, tryDo } from './core.js';
import { getLang } from './i18n.js';
import { hideTip } from './charts.js';
import * as W from './pages-wifi.js';
import * as A from './pages-access.js';
import * as Y from './pages-system.js';

const PAGES = {
  '': W.overview, wifi: W.live, 'wifi/timeline': W.timeline, 'wifi/history': W.history, 'wifi/usage': W.usage, devices: W.devices, signins: W.signins,
  users: A.users, groups: A.groups, nas: A.nas,
  server: Y.server, 'server/log': Y.serverLog, 'server/certificates': Y.certificates, 'server/files': Y.files, 'server/test': Y.testing, backups: Y.backups,
  settings: Y.general, 'settings/unifi': Y.unifi, 'settings/data': Y.data, 'settings/operators': Y.operators, 'settings/updates': Y.updates, 'settings/audit': Y.audit, account: Y.account,
};
const NAV = [['', 'home', 'nav.overview'], ['wifi', 'wifi', 'nav.wifi'], ['devices', 'device', 'nav.devices'], ['signins', 'signin', 'nav.signins'], null, ['users', 'users', 'nav.users'], ['groups', 'group', 'nav.groups'], ['nas', 'ap', 'nav.nas'], null, ['server', 'server', 'nav.server'], ['backups', 'backup', 'nav.backups'], ['settings', 'gear', 'nav.settings']];

const root = document.getElementById('app');
let cur = { key: null, page: null, params: {}, data: undefined, error: null, json: '' }, main, side, seq = 0, timer, lastHash = location.hash;

function where() { const [p, q] = location.hash.replace(/^#\/?/, '').split('?'); return { key: p in PAGES ? p : '', params: Object.fromEntries(new URLSearchParams(q || '')) }; }
function go(page, params = {}, replace) { const u = link(page, params); if (replace) { history.replaceState(null, '', u); lastHash = u; route(true); } else if (location.hash === u) reload(); else location.hash = u; }
const reload = () => fetchPage(false);

Object.assign(nav, { go, reload });

/** Draws the current page from data already in memory; used for language changes too. */
function draw() {
  if (!main) return;
  hideTip();
  const f = document.activeElement, keep = main.contains(f) && f.name ? { name: f.name, a: f.selectionStart, b: f.selectionEnd } : null;
  let kids;
  if (cur.data !== undefined) kids = cur.page.view(cur.data, cur.params);
  else if (cur.error) kids = [empty('alert', errText(cur.error), '', btn(t('retry'), 'refresh', reload))];
  else kids = [h('p.muted', { role: 'status', css: { padding: '30px 0' } }, t('loading') + '…')];
  main.replaceChildren(...[kids].flat(6).filter(Boolean));
  if (keep) { const e = main.querySelector(`[name="${keep.name}"]`); if (e) { e.focus(); try { e.setSelectionRange(keep.a, keep.b); } catch { /* not a text input */ } } }
}
async function fetchPage(quiet) {
  const my = ++seq; clearTimeout(timer);
  const page = cur.page;
  try {
    const [d] = await Promise.all([page.load(cur.params), loadUnifi()]);
    if (my !== seq) return;
    const j = JSON.stringify([d, S.unifi]);
    cur.error = null;
    if (!quiet || j !== cur.json) { cur.data = d; cur.json = j; if (!quiet || !busy()) draw(); else cur.json = ''; }
    banner(null);
  } catch (e) {
    if (my !== seq || !S.me) return;
    if (cur.data === undefined || !quiet) { cur.data = undefined; cur.error = e; draw(); } else banner(e);
    if (!e.code) console.error(e);
  }
  if (page.poll && my === seq) timer = setTimeout(() => (document.hidden ? (timer = null) : fetchPage(true)), page.poll);
}
/** Never redraw under somebody who is typing or has a menu open. */
function busy() { const f = document.activeElement; return main.contains(f) && ['INPUT', 'TEXTAREA', 'SELECT'].includes(f.tagName) && f.type !== 'checkbox'; }
document.addEventListener('visibilitychange', () => { if (!document.hidden && !timer && cur.page?.poll && S.me) fetchPage(true); });
let uniAt = 0;
async function loadUnifi() { if (Date.now() - uniAt < 7000) return; uniAt = Date.now(); try { S.unifi = await get('unifi'); } catch { /* shown by the page itself */ } }
function banner(e) { let b = document.getElementById('net'); if (!e) { b?.remove(); return; } if (!b) { b = h('div', { id: 'net', css: { margin: '0 32px 12px' } }); main.before(b); } b.replaceChildren(note('bad', 'alert', errText(e))); }

function route(soft) {
  const w = where(), same = w.key === cur.key;
  cur = { ...cur, key: w.key, page: PAGES[w.key], params: w.params, ...(same || soft ? {} : { data: undefined, error: null, json: '' }) };
  if (!same) { guard.dirty = false; window.scrollTo(0, 0); }
  side?.classList.remove('show');
  drawNav(); if (!same) draw(); fetchPage(false);
}
window.addEventListener('hashchange', async () => {
  if (!S.me || location.hash === lastHash) return;
  if (guard.dirty) { const to = location.hash; history.replaceState(null, '', lastHash || '#/'); if (!(await ask(t('fl.dirty'), '', t('fl.discard')))) return; guard.dirty = false; lastHash = to; history.pushState(null, '', to); } else lastHash = location.hash;
  route();
});
window.addEventListener('beforeunload', (e) => { if (guard.dirty) e.preventDefault(); });

// ---- frame ----
let navEl;
function drawNav() {
  if (!navEl) return;
  const k = cur.key.split('/')[0];
  navEl.replaceChildren(...NAV.map((n) => (n ? h('a', { href: link(n[0]), 'aria-current': k === n[0] && 'page' }, icon(n[1]), t(n[2]), n[0] === 'settings' && S.update && h('span.count', { title: t('at.update', { v: S.update.version }) }, '1')) : h('hr'))));
  const title = NAV.find((n) => n && n[0] === k); document.title = `${title ? t(title[2]) : t('account')} | RadiusAdmin`;
}
function setTheme(x) { document.documentElement.dataset.theme = x; try { localStorage.setItem('rd-theme', x); } catch { /* storage blocked */ } api('PUT', 'me', { theme: x }).catch(() => {}); S.me.theme = x; }
async function changeLang(l) { useLang(l); if (S.me) { frame(); draw(); drawNav(); api('PUT', 'me', { lang: l }).catch(() => {}); } else gate(); }

function finder() {
  let tm, box = null; const i = inp('find', '', { type: 'search', placeholder: t('find'), 'aria-label': t('find') });
  const wrap = h('div.find', icon('search'), i), close = () => { box?.remove(); box = null; };
  i.addEventListener('input', () => { clearTimeout(tm); tm = setTimeout(async () => {
    const q = i.value.trim(); if (q.length < 2) return close();
    let r; try { r = await get('search?' + qs({ q })); } catch { return; }
    if (i.value.trim() !== q) return;
    close(); const a = (href, ic, x, y) => h('a', { href, onclick: () => { close(); i.value = ''; } }, icon(ic), h('span', { css: { flex: 1 } }, x), y && h('span.muted.small', y));
    const hits = [...r.users.map((u) => a(link('wifi/history', { user: u }), 'user', u)), ...r.devices.map((d) => a(link('wifi/history', { mac: d.mac }), 'device', d.mac, d.user)), ...r.nas.map((n) => a(link('wifi/history', { nas: n.address }), 'ap', n.name || n.address, n.address))];
    wrap.append((box = h('div.hits', hits.length ? hits : h('p.muted', t('find.none', { q })))));
  }, 250); });
  wrap.addEventListener('focusout', (e) => { if (!wrap.contains(e.relatedTarget)) setTimeout(close, 150); });
  wrap.addEventListener('keydown', (e) => { if (e.key === 'Escape') close(); if (e.key === 'ArrowDown') { e.preventDefault(); (document.activeElement === i ? box?.querySelector('a') : document.activeElement.nextElementSibling)?.focus(); } });
  return wrap;
}
function frame() {
  const menu = h('div.menu'); let pop = null;
  const closeMenu = () => { pop?.remove(); pop = null; };
  const themeItem = (x, ic) => h('button', { type: 'button', onclick: () => { setTheme(x); closeMenu(); } }, icon(ic), t('theme.' + x), document.documentElement.dataset.theme === x && h('span', { css: { 'margin-left': 'auto' } }, icon('check')));
  menu.append(ibtn(t('account'), 'user', () => { if (pop) return closeMenu(); menu.append((pop = h('div.pop', h('div.who', h('b', S.me.name || S.me.username), h('div.muted.small', t('op.' + S.me.role))), h('a', { href: link('account'), onclick: closeMenu }, icon('key'), t('account')), themeItem('light', 'eye'), themeItem('dark', 'moon'), themeItem('auto', 'device'), h('button', { type: 'button', onclick: async () => { const r = await tryDo(() => api('POST', 'auth/logout')); if (r) { S.csrf = r.csrf; leave(); } } }, icon('off'), t('logout'))))); }));
  menu.addEventListener('focusout', (e) => { if (!menu.contains(e.relatedTarget)) setTimeout(closeMenu, 150); });
  navEl = h('nav', { 'aria-label': t('nav.menu') });
  side = h('aside.side', h('a.logo', { href: '#/' }, h('img', { src: '/assets/icon.svg', alt: '' }), 'RadiusAdmin'), navEl, h('footer', S.host, h('br'), 'RadiusAdmin ' + S.version));
  main = h('main', { id: 'main' });
  root.replaceChildren(h('div.frame', side, h('div', h('div.top', h('span.burger', ibtn(t('nav.menu'), 'menu', () => side.classList.toggle('show'))), finder(), h('span.grow'), langSwitch(changeLang), menu), !isAdmin() && h('div', { css: { margin: '0 32px 12px' } }, note('', 'eye', t('viewer.note'))), main)));
  main.addEventListener('pointerdown', () => side.classList.remove('show'));
}

// ---- sign-in ----
const ART = [[0, 0, 26, 1], [0, 27, 20, 2], [0, 48, 45, 1], [1, 8, 14, 3], [1, 30, 52, 2], [2, 18, 40, 1], [2, 59, 12, 2], [2, 72, 28, 3], [3, 4, 30, 2], [3, 52, 34, 1], [4, 34, 16, 3], [4, 51, 49, 2]];
let step = 'login';
function gate() {
  main = navEl = null; clearTimeout(timer); seq++;
  document.title = 'RadiusAdmin';
  const art = h('svg', { viewBox: '0 0 100 40', 'aria-hidden': 'true' }, ART.map(([r, x, w, c]) => h('rect', { x, y: r * 8, width: w, height: 5, rx: 1, css: { fill: ['', '#5cc5cf', '#f2a65a', '#e9f1f2'][c], opacity: c === 3 ? 0.35 : 1 } })));
  const enter = (r) => { S.csrf = r.csrf; S.me = r.me; step = 'login'; start(); };
  const f = step === 'login' ? form([h('h2', t('login.h')), field('username', t('login.user'), inp('username', '', { autocomplete: 'username', autocapitalize: 'none' })), field('password', t('login.pass'), inp('password', '', { type: 'password', autocomplete: 'current-password' }))], submitBtn(t('login.go')), async (v) => { const r = await api('POST', 'auth/login', v); if (r.totp) { step = 'totp'; gate(); } else enter(r); })
    : form([h('h2', t('login.h')), field('code', t('login.code'), inp('code', '', { inputmode: 'numeric', autocomplete: 'one-time-code', maxlength: 7 }))], [submitBtn(t('login.verify')), h('p', { css: { 'margin-top': '14px' } }, h('a', { href: '#/', onclick: (e) => { e.preventDefault(); step = 'login'; gate(); } }, t('login.back')))], async (v) => enter(await api('POST', 'auth/totp', v)));
  root.replaceChildren(h('div.gate', h('section.art', h('div.logo', h('img', { src: '/assets/icon.svg', alt: '' }), 'RadiusAdmin'), h('h1', t('login.title').replace('Wi-Fi', 'Wi\u2060-\u2060Fi')), h('p', t('login.text')), art), langSwitch(changeLang), f));
  f.querySelector('input').focus();
}
function leave() { S.me = null; cur = { key: null, page: null, params: {}, data: undefined, error: null, json: '' }; for (const d of document.querySelectorAll('dialog')) d.remove(); gate(); }
setAuthHandler(leave);

async function start() {
  if (S.me.lang) useLang(S.me.lang); else api('PUT', 'me', { lang: getLang() }).catch(() => {});
  if (S.me.theme) { document.documentElement.dataset.theme = S.me.theme; try { localStorage.setItem('rd-theme', S.me.theme); } catch { /* storage blocked */ } }
  try { S.nas = (await get('nas')).rows.sort((a, b) => a.id - b.id); S.update = (await get('updates')).available; } catch { /* pages show their own errors */ }
  if (!S.me) return;
  frame(); route();
}
(async () => {
  let stored = null; try { stored = localStorage.getItem('rd-lang'); } catch { /* storage blocked */ }
  useLang(stored || 'en');
  try { const r = await get('me'); Object.assign(S, { me: r.me, csrf: r.csrf, version: r.version, host: r.host }); if (!stored) useLang(r.default_lang); } catch (e) { root.replaceChildren(h('div', { css: { padding: '10vh 24px' } }, empty('alert', errText(e), '', btn(t('retry'), 'refresh', () => location.reload())))); return; }
  S.me ? start() : gate();
})();
