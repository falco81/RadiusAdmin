import { go, reload, S, h, t, tn, icon, get, api, seg, link, isAdmin, btn, ibtn, tag, empty, note, head, apColor, apEl, table, tryDo, sheet, ask, toast, inp, repeat, choice, segment, toggle, field, form, submitBtn, secret, agoEl, copy, errText } from './core.js';
import { num, dur, fDT, fDate, parse } from './i18n.js';

const OPS = [':=', '=', '==', '+=', '!=', '>', '>=', '<', '<=', '=~', '!~', '=*', '!*'];
function attributes(name, label, rows) {
  const list = h('div'); const add = (r = { attribute: '', op: ':=', value: '' }) => { const e = h('div.attr', h('input', { type: 'text', value: r.attribute, placeholder: t('usr.attr'), 'aria-label': t('usr.attr'), spellcheck: 'false', 'data-k': 'attribute' }), h('select', { 'aria-label': 'op', 'data-k': 'op' }, OPS.map((o) => h('option', { value: o, selected: o === r.op }, o))), h('input', { type: 'text', value: r.value, placeholder: t('usr.value'), 'aria-label': t('usr.value'), spellcheck: 'false', 'data-k': 'value' }), ibtn(t('delete'), 'x', () => e.remove())); list.append(e); };
  rows.forEach(add);
  const el = h('div.field', { 'data-field': name }, h('span.lb', label), list, btn(t('add'), 'plus', () => add()));
  el.read = () => [...list.children].map((r) => Object.fromEntries([...r.querySelectorAll('[data-k]')].map((i) => [i.dataset.k, i.value])));
  return el;
}
/** VLAN, timeout and raw attributes: the same block for users and groups. */
function rules(r) {
  const check = attributes('check', t('usr.check'), r.check || []), reply = attributes('reply', t('usr.reply'), r.reply || []);
  return { read: () => ({ check: check.read(), reply: reply.read() }), limits: h('div.two', field('vlan', t('usr.vlan'), inp('vlan', r.vlan), t('usr.vlan.h')), field('timeout', t('usr.timeout'), inp('timeout', r.timeout, { inputmode: 'numeric' }))), adv: h('details', { open: !!(r.check?.length || r.reply?.length) }, h('summary', t('usr.adv')), h('p.muted.small', { css: { 'margin-bottom': '14px' } }, t('usr.adv.h')), check, reply) };
}
/** Input with generate, show and copy, used for passwords and shared secrets. "again" is the field from repeat(). */
function secretField(name, label, hint, len, load, again) {
  const i = inp(name, '', { type: 'password', autocomplete: 'new-password' });
  const j = again?.querySelector('input');
  const mode = (type) => { i.type = type; if (j) j.type = type; };
  // A generated or stored value needs no retyping.
  const fill = (v) => { i.value = v; if (j) j.value = v; mode('text'); };
  const see = ibtn(t('show'), 'eye', () => mode(i.type === 'password' ? 'text' : 'password'));
  return h('div.field', { 'data-field': name }, h('label.lb', { for: (i.id = 's-' + name) }, label), h('div.with', i, see, ibtn(t('copy'), 'copy', () => i.value && copy(i.value)), ibtn(t('generate'), 'dice', () => { fill(secret(len)); i.dispatchEvent(new Event('input', { bubbles: true })); })), hint && h('div.hint', hint), load && h('div.hint', h('a', { href: '#', onclick: async (e) => { e.preventDefault(); const v = await tryDo(load); if (v) fill(v); } }, load.label)));
}

// ---- users ----
export async function userForm(u, groups, isNew = !u?.saved) {
  u ||= {}; groups ||= (await get('users')).groups;
  let method = isNew ? u.method || 'certificate' : u.password_type ? 'password' : 'certificate';
  sheet(isNew ? t('usr.add') : u.username, !isNew && t('usr.edit'), (close) => {
    const r = rules(u), hint = h('p.hint.muted.small', { css: { margin: '7px 0 17px' } });
    const load = !isNew && u.password_type === 'Cleartext-Password' ? Object.assign(async () => (await get(`users/${seg(u.username)}/password`)).password, { label: t('usr.reveal') }) : null;
    const again = repeat('password');
    const pw = secretField('password', t('usr.pw'), !isNew && u.password_type ? t('usr.pw.keep') : null, 16, load, again);
    const show = () => { pw.hidden = again.hidden = method !== 'password'; hint.textContent = t(method === 'password' ? 'usr.pass.h' : 'usr.cert.h'); };
    show();
    return form(h('div.body',
      field('username', t('usr.name'), inp('username', u.username), t('usr.name.h')),
      h('span.lb', { css: { 'font-weight': 600, display: 'block', 'margin-bottom': '5px' } }, t('usr.method')), segment([['certificate', t('usr.cert')], ['password', t('usr.pass')]], method, (v) => { method = v; show(); }), hint, pw, again,
      toggle('blocked', t('usr.blocked'), t('usr.blocked.h'), u.blocked),
      h('div.two', field('expires', t('usr.expires'), inp('expires', (u.expires || '').replace(' ', 'T'), { type: 'datetime-local' }), t('usr.expires.h')), field('name', t('usr.full'), inp('name', u.name))),
      h('div.field', { 'data-field': 'groups' }, h('span.lb', t('usr.groups')), groups.length ? h('div.chips', groups.map((g) => h('label', h('input', { type: 'checkbox', name: 'groups', value: g, 'data-list': 1, checked: (u.groups || []).includes(g) }), h('span', g)))) : h('div.hint', t('usr.nogroups'))),
      r.limits, h('div.two', field('email', t('usr.mail'), inp('email', u.email, { type: 'email' })), field('notes', t('usr.notes'), inp('notes', u.notes))), r.adv),
    h('div.foot', submitBtn(isNew ? t('usr.add') : t('save')), btn(t('cancel'), null, close), h('span.grow'), !isNew && btn(t('delete'), 'trash', async () => { if (await ask(t('usr.del', { u: u.username }), t('usr.del2'), t('delete')) && await tryDo(() => api('DELETE', `users/${seg(u.username)}`), t('usr.deleted'))) { close(); reload(); } }, '.danger')),
    async (v) => { await api(isNew ? 'POST' : 'PUT', 'users' + (isNew ? '' : '/' + seg(u.username)), { groups: [], ...v, method, ...r.read() }); close(); toast(isNew ? t('usr.added') : t('saved')); reload(); });
  });
}
const expired = (u) => u.expires && parse(u.expires) < new Date();
const userState = (u) => (u.blocked ? tag(t('usr.blocked'), 'bad', 'lock') : u.blocked_by_group ? tag(t('usr.viagroup', { g: u.blocked_by_group }), 'bad', 'lock') : expired(u) ? tag(t('usr.expired'), 'warn') : u.online ? tag([h('span.live'), t('st.online')], 'good') : tag(t('usr.active')));
export const users = {
  load: () => get('users'),
  view(d, p) {
    const q = (p.q || '').toLowerCase(), rows = d.rows.filter((u) => !q || [u.username, u.name, u.email, u.notes, ...u.groups].some((x) => (x || '').toLowerCase().includes(q))), A = isAdmin();
    const open = (u) => (A ? userForm({ ...u, saved: true }, d.groups) : go('wifi/history', { user: u.username }));
    return [head(t('nav.users'), t('us2.lead'), A && btn(t('usr.add'), 'plus', () => userForm(null, d.groups), '.main')),
      d.rows.length > 6 && h('form.filters', { onsubmit: (e) => { e.preventDefault(); go('users', { q: e.target.q.value }, true); } }, h('label.wide', t('search'), inp('q', p.q, { type: 'search', onchange: (e) => go('users', { q: e.target.value }, true) }))),
      h('section.panel.flush', rows.length ? table([
        { label: t('c.user'), cell: (u) => [h('strong', u.username), (u.name || u.notes) && h('span.sub', u.name || u.notes)] }, { label: t('c.state'), cell: userState }, { label: t('usr.method'), cell: (u) => (u.password_type ? t('usr.pw') : t('usr.cert.short')) }, { label: t('usr.groups'), cell: (u) => h('div.tags', u.groups.map((g) => tag(g))) }, { label: t('usr.vlan'), cell: (u) => u.vlan }, { label: t('usr.expires'), cell: (u) => u.expires && fDate(u.expires) }, { label: t('dv.last'), cell: (u) => agoEl(u.last) },
        A && { sr: t('edit'), num: 1, cell: (u) => [ibtn(u.blocked ? t('usr.unblock') : t('usr.block'), u.blocked ? 'check' : 'lock', async () => { if (await tryDo(() => api('PUT', `users/${seg(u.username)}/block`, { blocked: !u.blocked }), t(u.blocked ? 'usr.isfree' : 'usr.isblocked', { u: u.username }))) reload(); }), ibtn(t('usr.sessions'), 'wifi', () => go('wifi/history', { user: u.username }))] },
      ].filter(Boolean), rows, open) : empty('users', t('usr.empty'), t('us2.lead'), A && btn(t('usr.add'), 'plus', () => userForm(null, d.groups), '.main'))),
      d.unlisted.length > 0 && h('section.panel', { css: { 'margin-top': '18px' } }, h('header', { css: { 'margin-bottom': '6px' } }, h('h2', t('usr.unlisted'))), h('p.muted', { css: { 'margin-bottom': '14px' } }, t('usr.unlisted2')), h('div.rows', d.unlisted.map((u) => h('div', h('div.badge', icon('shield')), h('div.t', h('b', u.username), h('span', u.online ? t('st.online') : agoEl(u.last))), A && btn(t('add'), 'plus', () => userForm({ username: u.username }, d.groups))))))];
  },
};

// ---- groups ----
function groupForm(g) {
  const isNew = !g; g ||= {};
  sheet(isNew ? t('gr.add') : g.name, !isNew && t('gr.edit'), (close) => {
    const r = rules(g);
    return form(h('div.body', field('name', t('gr.name'), inp('name', g.name)), r.limits, toggle('blocked', t('gr.blocked'), t('gr.blocked.h'), g.blocked), field('expires', t('usr.expires'), inp('expires', (g.expires || '').replace(' ', 'T'), { type: 'datetime-local' }), t('usr.expires.h')), r.adv),
      h('div.foot', submitBtn(isNew ? t('gr.add') : t('save')), btn(t('cancel'), null, close), h('span.grow'), !isNew && btn(t('delete'), 'trash', async () => { if (await ask(t('usr.del', { u: g.name }), g.members.length ? tn('gr.del2', g.members.length) : '', t('delete')) && await tryDo(() => api('DELETE', `groups/${seg(g.name)}`), t('gr.deleted'))) { close(); reload(); } }, '.danger')),
      async (v) => { await api(isNew ? 'POST' : 'PUT', 'groups' + (isNew ? '' : '/' + seg(g.name)), { ...v, ...r.read() }); close(); toast(isNew ? t('gr.added') : t('saved')); reload(); });
  });
}
export const groups = {
  load: () => get('groups'),
  view(d) {
    const A = isAdmin(), add = () => A && btn(t('gr.add'), 'plus', () => groupForm(), '.main');
    const what = (g) => { const x = [g.blocked && tag(t('usr.blocked'), 'bad', 'lock'), g.vlan && tag('VLAN ' + g.vlan, 'brand'), g.timeout && tag(t('gr.timeout', { t: dur(+g.timeout) })), g.expires && tag(fDate(g.expires)), ...[...g.check, ...g.reply].map((a) => tag(`${a.attribute} ${a.op} ${a.value}`))].filter(Boolean); return x.length ? h('div.tags', x) : h('span.muted', t('gr.norules')); };
    return [head(t('nav.groups'), t('gr.lead'), d.rows.length > 0 && add()), h('section.panel.flush', d.rows.length ? table([{ label: t('gr.name'), cell: (g) => h('strong', g.name) }, { label: t('gr.rules'), cell: what }, { label: t('gr.members'), cell: (g) => (g.members.length ? g.members.slice(0, 5).join(', ') + (g.members.length > 5 ? ` +${g.members.length - 5}` : '') : h('span.muted', t('none'))) }], d.rows, A ? groupForm : null) : empty('group', t('gr.empty'), t('gr.empty2'), add()))];
  },
};

// ---- access points ----
export function nasForm(n) {
  const isNew = !n?.id; n ||= {};
  sheet(isNew ? t('nas.add') : n.name || n.address, !isNew && t('nas.edit'), (close) => form(h('div.body',
    field('name', t('nas.name'), inp('name', n.name)), field('address', t('nas.addr'), inp('address', n.address), t('nas.addr.h')),
    secretField('secret', t('nas.secret'), isNew ? t('nas.secret.h') : t('nas.keep'), 32, isNew ? null : Object.assign(async () => (await get(`nas/${n.id}/secret`)).secret, { label: t('nas.reveal') })),
    field('description', t('nas.desc'), inp('description', n.description === 'RADIUS Client' ? '' : n.description)), toggle('require_ma', t('nas.ma'), t('nas.ma.h'), n.require_ma)),
  h('div.foot', submitBtn(isNew ? t('nas.add') : t('save')), btn(t('cancel'), null, close), h('span.grow'), !isNew && btn(t('delete'), 'trash', async () => { if (await ask(t('nas.del', { u: n.name || n.address }), t('nas.del2'), t('delete')) && await tryDo(() => api('DELETE', 'nas/' + n.id), t('nas.deleted'))) { close(); reload(); } }, '.danger')),
  async (v) => { const r = await api(isNew ? 'POST' : 'PUT', 'nas' + (isNew ? '' : '/' + n.id), { type: n.type || 'other', ...v }); close(); toast(t(r.live ? 'nas.live' : 'nas.soon')); reload(); }));
}
export const nas = {
  poll: 15000,
  async load() { const d = await get('nas'); S.nas = d.rows.slice().sort((a, b) => a.id - b.id); return d; },
  view(d) {
    const A = isAdmin(), aps = S.unifi.aps, missing = aps.filter((a) => a.ip && !d.rows.some((r) => r.address === a.ip || r.address.includes('/'))).filter((a) => !d.unknown.some((u) => u.ip === a.ip));
    const add = () => A && btn(t('nas.add'), 'plus', () => nasForm(), '.main');
    return [head(t('nav.nas'), t('nas.lead'), add()),
      h('div.stack', d.unknown.map((u) => note('warn', 'alert', h('b', t('nas.unknown', { ip: u.ip })), h('p', t('nas.unknown2', { t: fDT(u.last) })), A && h('div.acts', btn(t('nas.add'), 'plus', () => nasForm({ address: u.ip, name: aps.find((a) => a.ip === u.ip)?.name || '' }))))),
        missing.map((a) => note('', 'ap', h('b', t('nas.unifi', { n: a.name })), h('p', t('nas.unifi2', { ip: a.ip })), A && h('div.acts', btn(t('nas.add'), 'plus', () => nasForm({ address: a.ip, name: a.name })))))),
      d.rows.length ? h('div.apgrid', { css: { 'margin-top': (d.unknown.length + missing.length) ? '18px' : 0 } }, d.rows.map((n) => {
        const u = aps.find((a) => a.ip === n.address);
        return h('section.panel.apcard', { css: { 'border-top-color': apColor(n.address) } }, h('header', h('div', { css: { flex: 1, 'min-width': 0 } }, h('h2', n.name || n.address), h('div.muted', n.address, u && `, ${u.model}`)), u && !u.online && tag(t('nas.offline'), 'bad')),
          h('div', { css: { display: 'flex', gap: '10px', 'align-items': 'baseline', margin: '4px 0 12px' } }, h('span.big', num(n.online)), h('span.muted', tn('nas.on', n.online).replace(/^[\d\s.,]+/, ''))),
          h('dl.facts.small', [[t('nas.ok24'), num(n.ok)], [t('nas.bad24'), n.failed ? h('strong', { css: { color: 'var(--bad)' } }, num(n.failed)) : '0'], [t('nas.seen'), agoEl(n.last)], ...(u?.radios || []).map((r) => [r.band, [r.channel && t('nas.channel', { n: r.channel }), r.use !== null && t('nas.busy', { n: r.use })].filter(Boolean).join(', ')])].map(([a, b]) => [h('dt', a), h('dd', b)])),
          h('div.foot', h('span.small.muted', { css: { flex: 1 } }, u ? tn('nas.allclients', u.clients) : n.description !== 'RADIUS Client' ? n.description : ''), u?.upgradable && h('span', { title: t('nas.upgradable') }, icon('up')), ibtn(t('usr.sessions'), 'wifi', () => go('wifi/history', { nas: n.address })), A && ibtn(t('edit'), 'edit', () => nasForm(n))));
      })) : h('section.panel', empty('ap', t('nas.empty'), t('nas.lead'), add()))];
  },
};
