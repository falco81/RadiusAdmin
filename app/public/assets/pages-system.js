import { go, reload, guard, S, h, t, tn, icon, get, api, seg, qs, link, isAdmin, btn, ibtn, tag, empty, note, facts, head, table, pager, tryDo, sheet, ask, toast, inp, repeat, choice, segment, toggle, field, form, submitBtn, agoEl, copy, errText, since } from './core.js';
import { num, bytes, dur, fDT, fDTS, fDate } from './i18n.js';
import * as I from './i18n.js';
import { qr } from './qr.js';

// ---- RADIUS server ----
const svTabs = (cur) => h('nav.tabs', [['', 'sv.status'], ['log', 'sv.log'], ['certificates', 'sv.cert'], ['files', 'sv.files'], ['test', 'sv.test']].map(([p, l]) => h('a', { href: link('server' + (p ? '/' + p : '')), 'aria-current': cur === p && 'page' }, t(l))));
const adminOnly = () => note('', 'lock', t('err.auth.forbidden'));
const svHead = (cur, lead, ...acts) => [head(t('nav.server'), lead, acts), svTabs(cur)];

export const server = {
  poll: 10000,
  async load() { const [health, logging] = await Promise.all([get('health'), isAdmin() ? get('server/logging') : null]); S.health = health; return { health, logging }; },
  view({ health: d, logging }) {
    const r = d.radius, s = r.stats || {};
    return [svHead('', r.active ? t('ov.running', { t: dur(since(r.since)) }) : t(r.active === null ? 'ov.nohealth' : 'ov.down'), isAdmin() && [btn(t('sv.check'), 'check', async (e) => { const b = e.currentTarget; b.disabled = true; const x = await tryDo(() => api('POST', 'server/check')); b.disabled = false; if (x) x.valid ? toast(t('sv.valid')) : sheet(t('sv.invalid'), '', () => h('div.body', h('pre.log.code', { css: { height: 'auto' } }, x.output))); }), btn(t('sv.restart'), 'refresh', async () => { if (await ask(t('sv.restart'), t('sv.restart2'), t('sv.restart'), false) && await tryDo(() => api('POST', 'server/restart'), t('sv.restarted'))) reload(); })]),
      h('div.cols', { css: { 'margin-top': 0 } }, h('section.panel.c7', h('header', h('h2', 'FreeRADIUS'), r.active !== null && tag(t(r.active ? 'sv.running' : 'sv.stopped'), r.active ? 'good' : 'bad')), facts([[t('sv.version'), r.version], [t('sv.since'), r.active && r.since && fDT(r.since)], [t('sv.live'), tag(t(r.live ? 'sv.live.y' : 'sv.live.n'), r.live ? 'good' : 'warn')], r.stats && [t('sv.requests'), num(s.requests || 0)], r.stats && [t('sv.accepts'), num(s.accepts || 0)], r.stats && [t('sv.rejects'), num(s.rejects || 0)], r.stats && [t('sv.badsecret'), num((s.bad_authenticator || 0) + (s.malformed || 0) + (s.dropped || 0))]])),
        h('section.panel.c5', h('header', h('h2', t('sv.services'))), h('div.rows', (d.services || []).map((x) => h('div', h('div.t', h('b', x.name)), tag(t(x.active ? 'sv.running' : 'sv.stopped'), x.active ? 'good' : 'bad')))), d.disk && h('div', { css: { 'margin-top': '14px' } }, facts([[t('sv.disk'), bytes(d.disk.free)], [t('sv.os'), d.os]]))),
        logging && h('section.panel.c12', form([h('header', { css: { display: 'flex', 'margin-bottom': '16px' } }, h('h2', t('sv.passlog'))), toggle('auth', t('sv.l.auth'), t('sv.l.auth.h'), logging.auth), toggle('auth_badpass', t('sv.l.bad'), t('sv.l.pass.h'), logging.auth_badpass), toggle('auth_goodpass', t('sv.l.good'), t('sv.l.pass.h'), logging.auth_goodpass)], h('div.acts', submitBtn(t('save')), h('span.muted', t('sv.l.note'))), async (v) => { await api('PUT', 'server/logging', v); toast(t('saved')); reload(); })))];
  },
};

const lg = { q: '', follow: true };
export const serverLog = {
  poll: 3000,
  load: () => (isAdmin() ? get('server/log?lines=600') : null),
  view(d) {
    if (!d) return [svHead('log'), adminOnly()];
    const pre = h('pre.log.code', { tabindex: 0 });
    const fill = () => { const q = lg.q.toLowerCase(); pre.replaceChildren(...d.lines.filter((l) => !q || l.toLowerCase().includes(q)).map((l) => h('div' + (/ : Error: |Login incorrect/.test(l) ? '.e' : / : Warning: /.test(l) ? '.w' : /Login OK/.test(l) ? '.a' : ''), l))); if (lg.follow) requestAnimationFrame(() => { pre.scrollTop = pre.scrollHeight; }); else pre.scrollTop = lg.top || 0; };
    pre.addEventListener('scroll', () => { lg.top = pre.scrollTop; });
    fill();
    return [svHead('log'), h('div.filters', h('label.wide', t('sv.filter'), inp('q', lg.q, { type: 'search', oninput: (e) => { lg.q = e.target.value; fill(); } })), h('div', { css: { 'padding-bottom': '6px' } }, h('label.switch', { css: { margin: 0 } }, h('input', { type: 'checkbox', checked: lg.follow, onchange: (e) => { lg.follow = e.target.checked; } }), h('b', t('sv.follow')))), h('span.muted.small', { css: { 'padding-bottom': '8px' } }, t('sv.masked'))), pre];
  },
};

export const certificates = {
  load: () => (isAdmin() ? get('server/certificates') : null),
  view(d) {
    if (!d) return [svHead('certificates'), adminOnly()];
    const area = (name, label, hint) => field(name, label, h('textarea.code', { name, rows: 6, spellcheck: 'false' }), hint);
    const left = (c) => tag(c.days < 0 ? t('usr.expired') : tn('ct.left', c.days), c.days < 14 ? 'bad' : c.days < 45 ? 'warn' : 'good');
    const about = (c) => facts([[t('ct.for'), c.subject], [t('ct.by'), c.issuer], [t('ct.valid'), fDT(c.to)], c.file && [t('ct.file'), c.file], [t('ct.fp'), h('span.code', c.fingerprint)]]);
    const send = async (v, close) => { await api('POST', 'server/certificates', v); close?.(); toast(t('ct.done')); reload(); };
    const names = d.cas.map((c) => c.subject).join(', ');
    const newServer = () => sheet(t('ct.replace'), '', (close) => form(h('div.body', h('div', { css: { 'margin-bottom': '18px' } }, note('warn', 'alert', t('ct.warn'))), area('certificate', t('ct.pem')), area('key', t('ct.key')), field('passphrase', `${t('ct.pass')} (${t('optional')})`, inp('passphrase', '', { type: 'password', autocomplete: 'new-password' }))), h('div.foot', submitBtn(t('ct.replace')), btn(t('cancel'), null, close)), (v) => send(v, close)));
    const newCa = () => sheet(t('ct.ca.change'), '', (close) => {
      let mode = 'add'; const say = h('div', { css: { margin: '14px 0 18px' } });
      const show = () => say.replaceChildren(mode === 'add' ? note('', 'info', t('ct.ca.add.h')) : note('bad', 'alert', h('b', t('ct.ca.swap.h')), h('p', t('ct.ca.swap.h2', { c: names }))));
      show();
      return form(h('div.body', segment([['add', t('ct.ca.add')], ['replace', t('ct.ca.swap')]], mode, (v) => { mode = v; show(); }), say, area('ca', t('ct.capem'), t('ct.capem.h'))), h('div.foot', submitBtn(t('save')), btn(t('cancel'), null, close)), async (v) => {
        if (mode === 'replace' && v.ca.trim() && !(await ask(t('ct.ca.swap.h'), t('ct.ca.swap.h2', { c: names }), t('ct.ca.swap')))) return;
        await send({ ca: v.ca, ca_mode: mode }, close);
      });
    });
    const drop = async (c) => { if (await ask(t('ct.ca.drop', { c: c.subject }), t('ct.ca.swap.h2', { c: c.subject }), t('ct.ca.drop1')) ) await tryDo(() => send({ ca_remove: c.fingerprint })); };
    return [svHead('certificates', t('ct.lead')),
      h('div.cols', { css: { 'margin-top': 0 } },
        h('section.panel.c6.stack', h('header', { css: { 'margin-bottom': 0 } }, h('h2', t('ct.server')), d.server && left(d.server)), note('', 'server', h('b', t('ct.server.role')), h('p', t('ct.server.role2'))), h('div', d.server ? about(d.server) : t('unknown')), h('div.acts', btn(t('ct.replace'), 'refresh', newServer))),
        h('section.panel.c6.stack', h('header', { css: { 'margin-bottom': 0 } }, h('h2', t('ct.ca')), d.cas.length === 1 && left(d.cas[0])), note('warn', 'shield', h('b', t('ct.ca.role')), h('p', t('ct.ca.role2', { c: names || t('unknown') }))),
          d.cas.map((c) => h('div', d.cas.length > 1 && h('div.acts', { css: { 'margin-bottom': '8px' } }, left(c), h('span', { css: { flex: 1 } }), btn(t('ct.ca.drop1'), 'trash', () => drop(c))), about(c))), d.ca && h('p.muted.small', `${t('ct.file')}: ${d.ca.file}`), h('div.acts', btn(t('ct.ca.change'), 'shield', newCa)))),
      d.tls_min && h('p.muted', { css: { 'margin-top': '14px' } }, `${t('ct.tls')}: ${d.tls_min} – ${d.tls_max}`)];
  },
};

const ed = {};
export const files = {
  async load(p) { if (!isAdmin()) return null; const [l, f] = await Promise.all([get('server/files'), p.path ? get('server/file?' + qs({ path: p.path })) : null]); if (f && ed.path !== f.path) Object.assign(ed, { path: f.path, text: f.content }); if (f && !guard.dirty) ed.text = f.content; return { list: l.rows, file: f }; },
  view(d, p) {
    if (!d) return [svHead('files'), adminOnly()];
    const f = d.file;
    const area = f && h('textarea.code.editor', { name: 'content', spellcheck: 'false', wrap: 'off', readonly: f.readonly, 'aria-label': f.path, oninput: (e) => { ed.text = e.target.value; guard.dirty = ed.text !== f.content; }, onkeydown: (e) => { if (e.key === 'Tab' && !e.shiftKey && !f.readonly) { e.preventDefault(); e.target.setRangeText('\t', e.target.selectionStart, e.target.selectionEnd, 'end'); e.target.dispatchEvent(new Event('input')); } } });
    if (area) area.value = ed.text;
    return [svHead('files', t('fl.lead')), h('div.split', h('nav.panel.files', ['main', 'sites', 'mods', 'policy', 'data'].map((g) => { const x = d.list.filter((r) => r.group === g); return x.length > 0 && [h('h3', t('fl.g.' + g)), x.map((r) => h('a', { href: link('server/files', { path: r.path }), 'aria-current': p.path === r.path && 'page' }, r.path.replace(/^(sites|mods)-available\/|^policy\.d\/|^mods-config\//, '')))]; })),
      h('section.panel', f ? form([h('header', { css: { display: 'flex', 'margin-bottom': '14px', gap: '12px', 'align-items': 'center' } }, h('h2', f.path), f.readonly && tag(t('fl.ro'), '', 'lock')), h('div', { 'data-field': 'content' }, area)], !f.readonly && h('div.acts', { css: { 'margin-top': '14px' } }, submitBtn(t('fl.save'))), async () => { const r = await api('PUT', 'server/file', { path: f.path, content: ed.text, hash: f.hash }); guard.dirty = false; ed.text = r.content; toast(t('fl.saved')); reload(); }) : empty('edit', t('fl.pick'), t('fl.lead'))))];
  },
};

let tested = null;
/** 'Tunnel-Private-Group-Id:0 = "20"' -> ['Tunnel-Private-Group-Id', '20'] */
const replyAttr = (l) => { const m = l.match(/^([\w.-]+?)(?::\d+)? = (.*)$/s); return m ? [m[1], m[2].replace(/^"(.*)"$/s, '$1').replace(/\\(["\\])/g, '$1')] : [l, '']; };
function testResult(r) {
  if (!r.answered) return note('bad', 'x', h('b', t('ts.silent')), h('p', t('ts.silent2')));
  const attrs = r.reply.map(replyAttr), one = (n) => attrs.find(([a]) => a.toLowerCase() === n)?.[1];
  const groups = r.groups.length > 0 && [t('usr.groups'), r.groups.join(', ')], said = one('reply-message') && [t('ts.message'), one('reply-message')];
  if (!r.accepted) {
    const { code, detail } = r.reason, d = code === 'expired' && detail ? fDT(detail) : detail;
    return note('bad', 'x', h('b', t('ts.no', { n: num(r.ms) })), h('p', h('strong', t('ts.r.' + code, { d }))), h('p', t('ts.r2.' + code)),
      facts([groups, said, r.message && r.message !== 'blocked' && [t('ts.server'), r.message]]));
  }
  const vlan = one('tunnel-private-group-id'), timeout = one('session-timeout'), complete = one('tunnel-type') === 'VLAN' && one('tunnel-medium-type') === 'IEEE-802';
  const known = ['tunnel-private-group-id', 'tunnel-type', 'tunnel-medium-type', 'session-timeout', 'reply-message'];
  return h('div.stack', note('', 'check', h('b', t('ts.ok', { n: num(r.ms) })),
    facts([[t('usr.vlan'), vlan || t('ts.novlan')], [t('ts.timeout'), timeout ? `${dur(Number(timeout))} (${num(Number(timeout))} s)` : t('ts.notimeout')], groups, r.expires && [t('usr.expires'), fDT(r.expires)], said, ...attrs.filter(([a]) => !known.includes(a.toLowerCase()))])),
    vlan && !complete && note('warn', 'alert', t('ts.vlanbad')),
    r.reply.length > 0 && h('details', h('summary', t('ts.raw')), h('pre.code', { css: { 'white-space': 'pre-wrap' } }, r.reply.join('\n'))));
}
export const testing = {
  load: () => ({}),
  view() {
    if (!isAdmin()) return [svHead('test'), adminOnly()];
    const out = h('div'), draw = () => out.replaceChildren(tested ? testResult(tested) : '');
    draw();
    return [svHead('test', t('ts.lead')), h('section.panel', { css: { 'max-width': '640px' } }, form([field('username', t('usr.name'), inp('username')), field('password', t('usr.pw'), inp('password', '', { type: 'password', autocomplete: 'off' }))], h('div.acts', { css: { 'margin-bottom': '16px' } }, submitBtn(t('ts.go'))), async (v) => { tested = await api('POST', 'server/test', v); draw(); }), out)];
  },
};

// ---- backups ----
export const backups = {
  load: () => (isAdmin() ? get('backups') : null),
  view(d) {
    if (!d) return [head(t('nav.backups')), adminOnly()];
    const make = async (e) => { const b = e.currentTarget; b.disabled = true; await tryDo(() => api('POST', 'backups'), t('bk.done')); b.disabled = false; reload(); };
    return [head(t('nav.backups'), t('bk.lead'), d.rows.length > 0 && btn(t('bk.now'), 'plus', make, '.main')), h('section.panel.flush', d.rows.length ? table([{ label: t('bk.created'), cell: (r) => h('strong', fDT(r.at)) }, { label: t('ct.file'), cell: (r) => r.name }, { label: t('bk.size'), num: 1, cell: (r) => bytes(r.size) }, { sr: t('bk.get'), num: 1, cell: (r) => [h('a.icon', { href: '/api/backups/' + r.name, download: r.name, title: t('bk.get'), 'aria-label': t('bk.get') }, icon('get')), ibtn(t('delete'), 'trash', async () => { if (await ask(t('bk.del'), r.name, t('delete')) && await tryDo(() => api('DELETE', 'backups/' + r.name), t('bk.deleted'))) reload(); })] }], d.rows) : empty('backup', t('bk.empty'), t('bk.empty2'), btn(t('bk.now'), 'plus', make, '.main'))),
      d.rows.length > 0 && h('p.muted', { css: { 'margin-top': '16px', 'max-width': 'none' } }, t('bk.restore'), h('br'), h('code.code', '/opt/radiusadmin/current/install.sh --restore /var/lib/radiusadmin/backups/' + d.rows[0].name))];
  },
};

// ---- settings ----
const pagesSet = [['', 'set.general'], ['unifi', 'set.unifi'], ['data', 'set.data'], ['operators', 'set.ops'], ['updates', 'set.updates'], ['audit', 'set.audit']];
const frame = (cur, wide, ...kids) => [head(t('nav.settings')), h('div.set' + (wide ? '.wide' : ''), h('nav', pagesSet.map(([p, l]) => h('a', { href: link('settings' + (p ? '/' + p : '')), 'aria-current': cur === p && 'page' }, t(l)))), h('div.stack', isAdmin() ? kids : adminOnly()))];
const saveSettings = async (v) => { for (const k in v) if (typeof v[k] === 'boolean') v[k] = v[k] ? '1' : '0'; await api('PUT', 'settings', v); toast(t('saved')); reload(); };
const loadSettings = () => (isAdmin() ? get('settings') : {});
export const general = { load: loadSettings, view: (d) => frame('', false, h('section.panel', form([field('default_lang', t('set.lang'), choice('default_lang', [['en', 'English'], ['cs', 'Čeština']], d.default_lang), t('set.lang.h')), field('online_hours', t('set.online'), inp('online_hours', d.online_hours, { type: 'number', min: 1, max: 720 }), t('set.online.h')), field('coa_port', t('set.coa'), inp('coa_port', d.coa_port, { type: 'number' }), t('set.coa.h'))], submitBtn(t('save')), saveSettings))) };
export const data = { load: loadSettings, view: (d) => frame('data', false, h('section.panel', form([toggle('backup_enabled', t('set.backup'), t('set.backup.h'), d.backup_enabled === '1'), field('backup_keep', t('set.keep'), inp('backup_keep', d.backup_keep, { type: 'number', min: 1, max: 365 })), toggle('autoclose', t('set.autoclose'), t('set.autoclose.h'), d.autoclose === '1'), field('keep_signins_days', t('set.ks'), inp('keep_signins_days', d.keep_signins_days, { type: 'number', min: 0 }), t('set.zero')), field('keep_sessions_days', t('set.ka'), inp('keep_sessions_days', d.keep_sessions_days, { type: 'number', min: 0 }), t('set.zero'))], submitBtn(t('save')), saveSettings))) };

export const unifi = {
  load: () => (isAdmin() ? get('unifi/config') : {}),
  view(d) {
    let tls = d.tls;
    const ca = field('ca', t('ct.ca'), h('textarea.code', { name: 'ca', rows: 5, spellcheck: 'false', value: d.ca || '' })), warn = h('div', { css: { 'margin-bottom': '17px' } }, note('warn', 'alert', t('un.tls.off.h')));
    const show = () => { ca.hidden = tls !== 'ca'; warn.hidden = tls !== 'off'; }; show();
    return frame('unifi', false, h('section.panel.stack', h('p', t('un.lead')), d.url && !S.unifi.error && note('', 'check', t('un.connected', { a: num(S.unifi.aps.length), c: num(S.unifi.clients.length) })), d.url && S.unifi.error && note('bad', 'alert', t('err.' + S.unifi.error)),
      form([field('url', t('un.url'), inp('url', d.url, { type: 'url', placeholder: 'https://' })), field('key', t('un.key'), inp('key', '', { type: 'password', autocomplete: 'new-password' }), d.has_key ? t('un.key.keep') : t('un.key.h')), field('site', t('un.site'), inp('site', d.site), t('un.site.h')), h('div.field', { 'data-field': 'tls' }, h('span.lb', t('un.tls')), segment([['system', t('un.tls.system')], ['ca', t('un.tls.ca')], ['off', t('un.tls.off')]], tls, (v) => { tls = v; show(); })), ca, warn],
        h('div.acts', submitBtn(d.url ? t('save') : t('un.connect')), d.url && btn(t('un.off'), null, async () => { if (await ask(t('un.off'), '', t('un.off')) && await tryDo(() => api('PUT', 'unifi', { url: '' }), t('un.offed'))) { S.unifi = { enabled: false, clients: [], aps: [] }; reload(); } }, '.danger')),
        async (v) => { const r = await api('PUT', 'unifi', { ...v, tls }); S.unifi = r.snapshot; toast(t('un.connected', { a: num(S.unifi.aps.length), c: num(S.unifi.clients.length) })); reload(); })));
  },
};

function opForm(o) {
  const isNew = !o; o ||= { role: 'viewer' }; let role = o.role;
  sheet(isNew ? t('op.add') : o.username, !isNew && t('op.edit'), (close) => form(h('div.body', field('username', t('login.user'), inp('username', o.username)), h('div.two', field('name', t('usr.full'), inp('name', o.name)), field('email', t('usr.mail'), inp('email', o.email, { type: 'email' }))), h('div.field', { 'data-field': 'role' }, h('span.lb', t('op.role')), segment([['admin', t('op.admin')], ['viewer', t('op.viewer')]], role, (v) => { role = v; })), field('password', t('op.new'), inp('password', '', { type: 'password', autocomplete: 'new-password' }), [t('op.new.h'), !isNew && ' ' + t('usr.pw.keep')]), repeat('password'), o.totp && toggle('reset_totp', t('op.reset'), t('op.reset.h'), false)),
    h('div.foot', submitBtn(isNew ? t('op.add') : t('save')), btn(t('cancel'), null, close), h('span.grow'), !isNew && o.id !== S.me.id && btn(t('delete'), 'trash', async () => { if (await ask(t('usr.del', { u: o.username }), '', t('delete')) && await tryDo(() => api('DELETE', 'operators/' + o.id), t('op.deleted'))) { close(); reload(); } }, '.danger')), async (v) => { await api(isNew ? 'POST' : 'PUT', 'operators' + (isNew ? '' : '/' + o.id), { ...v, role }); close(); toast(isNew ? t('op.added') : t('saved')); reload(); }));
}
export const operators = { load: () => (isAdmin() ? get('operators') : { rows: [] }), view: (d) => frame('operators', true, h('section.panel.flush', h('header', h('h2', t('set.ops')), btn(t('op.add'), 'plus', () => opForm(), '.main')), h('p.muted', { css: { padding: '0 22px 6px' } }, t('op.lead')), table([{ label: t('login.user'), cell: (o) => [h('strong', o.username), o.name && h('span.sub', o.name)] }, { label: t('op.role'), cell: (o) => tag(t('op.' + o.role), o.role === 'admin' ? 'brand' : '') }, { label: t('op.2fa'), cell: (o) => t(o.totp ? 'yes' : 'no') }, { label: t('op.last'), cell: (o) => agoEl(o.last) }], d.rows, opForm))) };

export const audit = { load: (p) => (isAdmin() ? get('audit?' + qs(p)) : { rows: [] }), view: (d, p) => frame('audit', true, h('section.panel.flush', h('header', h('h2', t('set.audit'))), h('p.muted', { css: { padding: '0 22px 6px' } }, t('au.lead')), table([{ label: t('c.when'), cell: (r) => h('span.nowrap', fDTS(r.at)) }, { label: t('au.who'), cell: (r) => r.actor }, { label: t('au.what'), cell: (r) => (I.has('a.' + r.action) ? t('a.' + r.action) : r.action) }, { label: t('au.on'), cell: (r) => r.target }, { label: t('au.more'), cell: (r) => r.detail }], d.rows), pager(d, (n) => go('settings/audit', { page: n })))) };

async function follow(version) {
  const step = h('p.muted'), out = h('div');
  const d = sheet(t('up.install', { v: version }), '', () => h('div.body.stack', step, out));
  d.addEventListener('cancel', (e) => e.preventDefault());
  for (;;) {
    let s; try { s = await get('updates/status'); } catch { s = null; }
    if (s?.state === 'done') { location.reload(); return; }
    if (s?.state === 'failed') { out.replaceChildren(note('bad', 'alert', h('b', t('up.failed')), h('p', errText({ code: s.step })), s.detail && h('pre.code', { css: { 'white-space': 'pre-wrap' } }, s.detail))); step.remove(); return; }
    if (s?.step && I.has('up.s.' + s.step)) step.textContent = t('up.s.' + s.step) + '…';
    await new Promise((r) => setTimeout(r, 1500));
  }
}
function releaseNote(r, latest) {
  const text = t('up.install', { v: r.version }), notes = r.notes?.[I.getLang()];
  const install = async () => { if (await ask(text, t('up.install2'), text, false) && await tryDo(() => api('POST', 'updates/install', { version: r.version }))) follow(r.version); };
  return note('', 'get', h('b', t(latest ? 'up.has' : 'up.version', { v: r.version })), h('p', t('up.released', { d: fDate(r.released) })), notes && h('p', notes), h('div.acts', btn(text, null, install, latest ? '.main' : '')));
}
export const updates = {
  load: async () => { if (!isAdmin()) return {}; const [u, s] = await Promise.all([get('updates'), get('settings')]); S.update = u.available; return { ...u, s }; },
  view: (d) => frame('updates', false, d.s && [h('section.panel.stack', h('header', { css: { 'margin-bottom': 0 } }, h('h2', `${t('up.now')}: ${d.version}`), d.repo && btn(t('up.check'), 'refresh', async (e) => { const b = e.currentTarget; b.disabled = true; const r = await tryDo(() => api('POST', 'updates/check')); b.disabled = false; if (r && !r.available) toast(t('up.none')); reload(); })),
    d.available ? [releaseNote(d.available, true), d.releases.length > 1 && h('details', h('summary', t('up.others')), h('div.stack', d.releases.slice(1).map((r) => releaseNote(r, false))))]
      : d.checked && h('p.muted', t('up.none'), '. ', t('up.last', { t: '' }).trim(), ' ', agoEl(d.checked))),
  h('section.panel', h('p.muted', { css: { 'margin-bottom': '18px' } }, t('up.lead')), form([field('update_repo', t('up.repo'), inp('update_repo', d.s.update_repo, { placeholder: 'falco81/RadiusAdmin' }), t('up.repo.h')), field('update_branch', t('up.branch'), inp('update_branch', d.s.update_branch)), toggle('update_auto_check', t('up.auto'), t('up.auto.h'), d.s.update_auto_check === '1')], submitBtn(t('save')), saveSettings))]),
};

// ---- own account ----
export const account = {
  load: () => ({}),
  view() {
    const on = S.me.totp;
    return [head(t('account'), S.me.username), h('div.cols', { css: { 'margin-top': 0 } },
      h('section.panel.c6', h('header', h('h2', t('ac.pass'))), form([field('password', t('ac.cur'), inp('password', '', { type: 'password', autocomplete: 'current-password' })), field('new_password', t('op.new'), inp('new_password', '', { type: 'password', autocomplete: 'new-password' }), t('op.new.h')), repeat('new_password')], submitBtn(t('ac.pass')), async (v, f) => { try { await api('PUT', 'me', v); } catch (e) { if (e.code === 'password.length') e.field = 'new_password'; throw e; } f.reset(); toast(t('ac.done')); })),
      h('section.panel.c6.stack', h('header', { css: { 'margin-bottom': 0 } }, h('h2', t('op.2fa')), tag(t(on ? 'yes' : 'no'), on ? 'good' : '')), h('p', h('b', t(on ? 'ac.on' : 'ac.off'))), h('p.muted', t('ac.off2')), on ? form([field('password', t('ac.cur'), inp('password', '', { type: 'password', autocomplete: 'current-password' }))], h('button.btn.danger', { type: 'submit' }, t('ac.disable')), async (v) => { await api('POST', 'totp/disable', v); S.me.totp = false; toast(t('saved')); reload(); }) : btn(t('ac.enable'), 'shield', async () => {
        const x = await tryDo(() => api('POST', 'totp/start')); if (!x) return;
        sheet(t('op.2fa'), '', (close) => form(h('div.body.stack', h('p', t('ac.scan')), h('div.qr', qr(x.uri)), h('p.muted.small', t('ac.manual'), h('br'), h('span.code', x.secret.match(/.{1,4}/g).join(' '))), field('code', t('ac.code'), inp('code', '', { inputmode: 'numeric', autocomplete: 'one-time-code', maxlength: 7 }))), h('div.foot', submitBtn(t('ac.enable')), btn(t('cancel'), null, close)), async (v) => { await api('POST', 'totp/enable', v); S.me.totp = true; close(); toast(t('ac.on')); reload(); }));
      }, '.main')))];
  },
};
