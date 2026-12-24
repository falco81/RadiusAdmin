import { go, reload, S, h, t, tn, icon, get, api, qs, link, isAdmin, btn, ibtn, tag, empty, note, facts, head, apEl, uni, signal, stateTag, reason, table, pager, traffic, tryDo, sheet, ask, toast, inp, choice, segment, agoEl, durEl, copy, now, since } from './core.js';
import { bytes, num, dur, fDT, fDTS, fDate, fTime, fLong, fDay, parse, fTimeS } from './i18n.js';
import { air, apLegend, hourChart, trafficChart, trafficSeries, bars, legend } from './charts.js';
import { nasForm } from './pages-access.js';

/** UniFi knows better than the last RADIUS report whether a device is here. */
const truth = (s) => (s.state === 'unconfirmed' && uni(s.mac) ? { ...s, state: 'online' } : s);
const who = (s) => { const u = uni(s.mac); return [h('strong', s.user), h('span.sub', u?.name && u.name !== s.user ? u.name : s.mac)]; };

export function openSession(s) {
  s = truth(s);
  const u = s.state === 'online' ? uni(s.mac) : null;
  sheet(s.user, h('div.tags', stateTag(s.state), s.wifi && s.ssid && tag(s.ssid)), (close) => [
    h('div.body.stack',
      facts([[t('c.device'), h('span', u?.name && h('div', u.name), s.mac, ' ', ibtn(t('copy'), 'copy', () => copy(s.mac)))], [t('c.vendor'), u?.vendor], [t('c.ap'), apEl(s.nas, s.nas_ip)], [t('c.ssid'), s.ssid], [t('c.ip'), s.ip || u?.ip], [t('c.start'), fDTS(s.start)], [t('c.stop'), s.stop && fDTS(s.stop)], [t('c.time'), s.state === 'online' ? durEl(s.start) : dur(s.seconds)], s.state !== 'ended' && [t('c.last'), agoEl(s.last)], [t('c.down'), bytes(Math.max(s.down, u?.down || 0))], [t('c.up'), bytes(Math.max(s.up, u?.up || 0))], [t('c.cause'), s.stop && s.cause]]),
      (u || Object.keys(s.radio).length > 0) && h('div', h('h3', { css: { 'margin-bottom': '10px' } }, t('c.radio')), facts([[t('c.signal'), u && signal(u)], [t('c.radio'), [u?.band, (u?.channel || s.radio.channel) && t('nas.channel', { n: u?.channel || s.radio.channel }), u?.standard ? '802.11' + u.standard.toLowerCase() : s.radio.phy].filter(Boolean).join(', ')], [t('c.speed'), u ? `↓ ${num(u.down_rate)} Mb/s, ↑ ${num(u.up_rate)} Mb/s` : s.radio.speed], [t('c.exp'), u?.experience !== null && u?.experience !== undefined && u.experience >= 0 && `${u.experience} %`]])),
      h('div', facts([[t('c.bssid'), s.bssid], [t('c.id'), h('span.code', s.session)]]))),
    h('div.foot', isAdmin() && s.state === 'online' && btn(t('wf.kick'), 'cut', async () => {
      if (!(await ask(t('wf.kick'), t('wf.kick2'), t('wf.kick')))) return;
      const r = await tryDo(() => api('POST', `sessions/${s.id}/disconnect`));
      if (r) { toast(t({ done: 'wf.kicked', refused: 'wf.kickno', silent: 'wf.kicksilent' }[r.result]), r.result !== 'done'); if (r.result === 'done') close(); setTimeout(reload, 1500); }
    }, '.danger'), isAdmin() && ['stale', 'unconfirmed'].includes(s.state) && btn(t('wf.closeone'), 'check', async () => { if (await ask(t('wf.closeone'), t('wf.closeone2'), t('wf.closeone'), false) && await tryDo(() => api('POST', `sessions/${s.id}/close`), t('saved'))) { close(); reload(); } }), h('span.grow'), h('a.btn', { href: link('wifi/history', { mac: s.mac }), onclick: close }, t('usr.sessions'))),
  ]);
}

// ---- overview ----
export const overview = {
  poll: 10000,
  async load() { const [d, health, users] = await Promise.all([get('overview'), get('health'), get('nas')]); S.health = health; return { ...d, health, unknown: users.unknown }; },
  view(d) {
    const online = [...d.online, ...d.timeline.rows.map(truth).filter((s) => s.state === 'online' && !d.online.some((o) => o.id === s.id))];
    const r = d.health.radius, ok24 = d.hours.reduce((a, x) => a + x.ok, 0), A = [];
    const item = (cls, ic, a, b, href) => A.push(h('div', h('div.badge.' + cls, icon(ic)), h(href ? 'a.t' : 'div.t', { href }, h('b', a), h('span', b))));
    if (r.active === false) item('bad', 'server', t('at.service', { s: 'radiusd' }), t('ov.down'), link('server'));
    for (const s of d.health.services || []) if (!s.active) item('bad', 'server', t('at.service', { s: s.name }), '', link('server'));
    if (S.unifi.error) item('warn', 'ap', t('at.unifi'), t('err.' + S.unifi.error), isAdmin() ? link('settings/unifi') : null);
    for (const u of d.unknown) A.push(h('div', h('div.badge.warn', icon('ap')), h('div.t', h('b', t('nas.unknown', { ip: u.ip })), h('span', t('nas.unknown2', { t: '' }).replace(' .', '.').split('  ')[0], ' ', agoEl(u.last))), isAdmin() && btn(t('add'), 'plus', () => nasForm({ address: u.ip }))));
    const c = d.health.certificate;
    if (c && c.days < 45) item(c.days < 14 ? 'bad' : 'warn', 'shield', tn('at.server', Math.max(0, c.days)), fDate(c.to), link('server/certificates'));
    for (const x of d.expiring) item(x.cert.days < 0 ? 'bad' : 'warn', 'shield', x.cert.days < 0 ? t('at.certgone', { u: x.last.user }) : tn('at.cert', x.cert.days, { u: x.last.user }), t('dv.until', { d: fDate(x.cert.expires) }), link('devices', { q: x.mac }));
    for (const f of d.failures.filter((x, i, a) => a.findIndex((y) => y.user === x.user) === i).slice(0, 4)) A.push(h('div', h('div.badge.bad', icon('x')), h('a.t', { href: link('signins', { result: 'failed' }) }, h('b', t('at.failed', { u: f.user })), h('span', reason(f.reason), f.nas && `, ${f.nas}`, ', ', agoEl(f.at)))));
    if (d.stale) item('warn', 'wifi', tn('at.stale', d.stale), t('wf.other'), link('wifi'));
    if (d.health.disk && d.health.disk.free / d.health.disk.total < 0.1) item('bad', 'backup', t('at.disk', { n: bytes(d.health.disk.free) }), '');
    if (d.health.os !== undefined && !d.health.backup) item('warn', 'backup', t('at.nobackup'), '', link('backups')); else if (d.health.backup && since(d.health.backup) > 3 * 86400) item('warn', 'backup', t('at.backup', { n: 3 }), fDT(d.health.backup), link('backups'));
    if (S.update) item('warn', 'get', t('at.update', { v: S.update.version }), '', link('settings/updates'));
    return [
      h('div.head', h('div', h('h1', online.length ? tn('ov.title', online.length) : t('ov.none')), h('p', r.active === null ? t('ov.nohealth') : r.active ? [t('ov.running', { t: dur(since(r.since)) }), ' ', tn('ov.signed', ok24), '.'] : h('strong', t('ov.down'))))),
      h('section.panel', h('header', h('h2', t('ov.today')), apLegend(d.timeline.rows)), d.timeline.rows.length ? air({ ...d.timeline, rows: d.timeline.rows.map(truth) }, openSession) : empty('wifi', t('tl.empty'), t('wf.empty2'))),
      h('div.cols',
        h('section.panel.c7', h('header', h('h2', t('ov.online')), h('a', { href: link('wifi') }, t('wf.live'))), online.length ? h('div.rows.aligned', online.map((s) => { const u = uni(s.mac); return h('div', h('div.badge', icon('device')), h('button.t', { type: 'button', css: { all: 'unset', flex: 1, cursor: 'pointer', 'min-width': 0 }, onclick: () => openSession(s) }, h('b', u?.name || s.user), h('span', apEl(s.nas, s.nas_ip), s.ssid && ', ' + s.ssid)), signal(u) || h('span'), h('span.muted.small.end', durEl(s.start))); })) : empty('wifi', t('wf.empty'), t('wf.empty2'))),
        h('section.panel.c5', h('header', h('h2', t('ov.attention'))), A.length ? h('div.rows', A) : h('div.rows', h('div', h('div.badge.good', icon('check')), h('div.t', h('b', t('ov.calm')), h('span', t('ov.calm2')))))),
        h('section.panel.c6', h('header', h('h2', t('ov.hours')), legend([['var(--s1)', t('si.ok')], ['var(--crit)', t('si.failed')]])), hourChart(d.hours, t('ov.hours'))),
        h('section.panel.c6', h('header', h('h2', t('ov.days')), legend(trafficSeries().map((s) => [s.color, s.label]))), trafficChart(d.days, t('ov.days')))),
    ];
  },
};

// ---- Wi-Fi sessions ----
const wifiTabs = (cur) => h('nav.tabs', [['', 'wf.live'], ['timeline', 'wf.time'], ['history', 'wf.history'], ['usage', 'wf.usage']].map(([p, l]) => h('a', { href: link('wifi' + (p ? '/' + p : '')), 'aria-current': cur === p && 'page' }, t(l))));
const wifiHead = (cur, ...acts) => [head(t('nav.wifi'), t('wf.lead'), acts), wifiTabs(cur)];

export const live = {
  poll: 8000,
  load: () => get('open'),
  view(d) {
    const rows = d.rows.map(truth), on = rows.filter((s) => s.state === 'online'), rest = rows.filter((s) => s.state !== 'online'), stale = rest.filter((s) => s.state === 'stale').length, U = S.unifi.enabled && !S.unifi.error;
    return [wifiHead(''),
      h('section.panel.flush', on.length ? table([
        { label: t('c.user'), cell: who }, { label: t('c.ap'), cell: (s) => [apEl(s.nas, s.nas_ip), s.ssid && h('span.sub', s.ssid)] }, U && { label: t('c.signal'), cell: (s) => signal(uni(s.mac)) || '' }, U && { label: t('c.radio'), cell: (s) => { const u = uni(s.mac); return u ? [u.band, h('span.sub', `↓ ${num(u.down_rate)} Mb/s`)] : ''; } },
        { label: t('c.ip'), cell: (s) => s.ip || uni(s.mac)?.ip || '' }, { label: t('c.time'), num: 1, cell: (s) => durEl(s.start) }, { label: t('c.down'), num: 1, cell: (s) => bytes(Math.max(s.down, uni(s.mac)?.down || 0)) }, { label: t('c.up'), num: 1, cell: (s) => bytes(Math.max(s.up, uni(s.mac)?.up || 0)) },
      ].filter(Boolean), on, openSession) : empty('wifi', t('wf.empty'), t('wf.empty2'))),
      rest.length > 0 && h('section.panel.flush', { css: { 'margin-top': '18px' } }, h('header', { css: { 'margin-bottom': '4px' } }, h('h2', t('wf.other')), isAdmin() && stale > 0 && btn(t('wf.closeall'), 'check', async () => { const r = await tryDo(() => api('POST', 'sessions/close-stale')); if (r) { toast(tn('wf.closedn', r.closed)); reload(); } }), isAdmin() && rest.length > stale && btn(t('wf.closerest'), 'check', async () => {
        if (!(await ask(t('wf.closerest'), t('wf.closerest2', { n: num(rest.length) }), t('wf.closerest'), false))) return;
        const r = await tryDo(() => api('POST', 'sessions/close-silent', { ids: rest.map((s) => s.id) })); if (r) { toast(tn('wf.closedn', r.closed)); reload(); }
      })), h('p.muted', { css: { padding: '0 22px' } }, t('wf.other2')),
        table([{ label: t('c.user'), cell: who }, { label: t('c.ap'), cell: (s) => apEl(s.nas, s.nas_ip) }, { label: t('c.start'), cell: (s) => fDT(s.start) }, { label: t('c.last'), cell: (s) => agoEl(s.last) }, { label: t('c.state'), cell: (s) => stateTag(s.state) }], rest, openSession))];
  },
};

const dateInp = (name, v) => inp(name, v || '', { type: 'date' });
function filters(page, p, kids) {
  let tm; const f = h('form.filters', { role: 'search', onsubmit: (e) => { e.preventDefault(); apply(); }, onchange: (e) => { if (e.target.type !== 'search') apply(); }, oninput: (e) => { if (e.target.type === 'search') { clearTimeout(tm); tm = setTimeout(apply, 350); } } }, kids);
  const apply = () => { const o = { ...p, page: '' }; for (const e of f.elements) if (e.name) o[e.name] = e.value; go(page, o, true); };
  return f;
}
const searchBox = (p) => h('label.wide', t('search'), inp('q', p.q, { type: 'search' }));

export const history = {
  load: (p) => get('sessions?' + qs(p)),
  view(d, p) {
    const to = (o) => go('wifi/history', { ...p, page: '', ...o });
    const col = (k, label, x) => ({ ...x, label, sorted: (p.sort || 'start') === k ? (p.dir === 'asc' ? 'ascending' : 'descending') : undefined, sort: () => to({ sort: k, dir: (p.sort || 'start') === k && p.dir !== 'asc' ? 'asc' : '' }) });
    return [wifiHead('history', h('a.btn', { href: '/api/sessions/csv?' + qs({ ...p, page: '' }), download: true }, icon('get'), t('export'))),
      filters('wifi/history', p, [searchBox(p), h('label', t('c.ap'), choice('nas', [['', t('all')], ...S.nas.filter((n) => !n.address.includes('/')).map((n) => [n.address, n.name])], p.nas || '')), h('label', t('from'), dateInp('from', p.from)), h('label', t('to'), dateInp('to', p.to)), p.user && btn(p.user, 'x', () => to({ user: '' })), p.mac && btn(p.mac, 'x', () => to({ mac: '' }))]),
      h('section.panel.flush', d.rows.length ? [h('header', h('span.muted', tn('wf.sum', d.total, { d: bytes(d.down), u: bytes(d.up) }))), table([
        col('user', t('c.user'), { cell: who }), col('nas', t('c.ap'), { cell: (s) => [apEl(s.nas, s.nas_ip), s.ssid && h('span.sub', s.ssid)] }), { label: t('c.ip'), cell: (s) => s.ip }, col('start', t('c.start'), { cell: (s) => h('span.nowrap', fDT(s.start)) }), { label: t('c.stop'), cell: (s) => (s.stop ? h('span.nowrap', parse(s.stop).toDateString() === parse(s.start).toDateString() ? fTime(s.stop) : fDT(s.stop)) : stateTag(truth(s).state)) }, col('time', t('c.time'), { num: 1, cell: (s) => dur(s.seconds) }), col('down', t('c.down'), { num: 1, cell: (s) => bytes(s.down) }), col('up', t('c.up'), { num: 1, cell: (s) => bytes(s.up) }),
      ], d.rows, openSession), pager(d, (n) => go('wifi/history', { ...p, page: n }))] : empty('search', t('wf.nomatch'), t('wf.nomatch2')))];
  },
};

const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
export const timeline = {
  poll: 30000,
  load: (p) => get('timeline?' + qs({ from: p.day, days: p.days })),
  view(d, p) {
    const day = parse(d.from), n = Number(p.days || 1), shift = (k) => { const x = new Date(day); x.setDate(x.getDate() + k); return iso(x); }, today = iso(now());
    return [wifiHead('timeline'),
      h('div.filters', segment([['1', t('tl.day')], ['7', t('tl.week')]], String(n), (v) => go('wifi/timeline', v === '7' ? { days: 7, day: shift(n === 1 ? -6 : 0) } : { day: n === 7 ? shift(6) : p.day || '' })), h('div.acts', ibtn(t('tl.prev'), 'left', () => go('wifi/timeline', { ...p, day: shift(-n) })), h('input', { type: 'date', value: iso(day), max: today, 'aria-label': t('us.day'), css: { width: '160px' }, onchange: (e) => e.target.value && go('wifi/timeline', { ...p, day: e.target.value }) }), iso(parse(d.to)) <= today && ibtn(t('tl.next'), 'right', () => go('wifi/timeline', { ...p, day: shift(n) })), (p.day || n > 1) && btn(t('tl.today'), null, () => go('wifi/timeline', {})))),
      h('section.panel', h('header', h('h2', n === 1 ? fLong(d.from) : `${fDay(d.from)} – ${fDay(shift(n - 1))}`), apLegend(d.rows)), d.rows.length ? [air({ ...d, rows: d.rows.map(truth) }, openSession), d.rows.some((s) => ['stale', 'unconfirmed'].includes(truth(s).state)) && h('p.muted.small', { css: { 'margin-top': '12px' } }, t('tl.guess'))] : empty('wifi', t('tl.empty')))];
  },
};

export const usage = {
  load: (p) => get('usage?days=' + (p.days || 30)),
  view(d, p) {
    const sum = (r) => r.up + r.down, days = Number(p.days || 30);
    return [wifiHead('usage'), h('div.filters', segment([7, 30, 90, 365].map((n) => [String(n), t('us.days', { n })]), String(days), (v) => go('wifi/usage', { days: v }))),
      h('section.panel', h('header', h('h2', t('us.perday')), legend(trafficSeries().map((s) => [s.color, s.label]))), trafficChart(d.days, t('us.perday'), 230, 1140), h('details', { css: { 'margin-top': '16px' } }, h('summary', t('us.table')), table([{ label: t('us.day'), cell: (r) => fDay(r.day) }, { label: t('us.devs'), num: 1, cell: (r) => num(r.devices) }, { label: t('c.down'), num: 1, cell: (r) => bytes(r.down) }, { label: t('c.up'), num: 1, cell: (r) => bytes(r.up) }], d.days.slice().reverse()))),
      h('div.cols', h('section.panel.c6', h('header', h('h2', t('us.users'))), d.users.length ? bars(d.users.slice(0, 12), sum, bytes) : t('none')), h('div.c6.stack', h('section.panel', h('header', h('h2', t('us.nas'))), d.nas.length ? bars(d.nas.slice(0, 12), sum, bytes, (r) => (S.nas.some((n) => n.address === r.ip) ? `var(--s${S.nas.findIndex((n) => n.address === r.ip) + 1})` : 'var(--ink-2)')) : t('none')), h('section.panel', h('header', h('h2', t('us.ssid'))), d.ssids.length ? bars(d.ssids.slice(0, 12), sum, bytes) : t('none'))))];
  },
};

// ---- devices ----
export const devices = {
  load: (p) => get('devices?' + qs({ q: p.q })),
  view(d, p) {
    return [head(t('nav.devices'), t('dv.lead')), filters('devices', p, [searchBox(p)]),
      h('section.panel.flush', d.rows.length ? table([
        { label: t('c.device'), cell: (r) => { const u = uni(r.mac); return [h('strong', u?.name || r.last.user), h('span.sub', u?.name && u.name !== r.last.user ? r.last.user + ', ' : '', r.mac)]; } }, { label: t('c.state'), cell: (r) => { const s = truth(r.last).state; return s === 'online' ? stateTag('online') : agoEl(r.last.stop || r.last.last); } }, { label: t('c.ap'), cell: (r) => [apEl(r.last.nas, r.last.nas_ip), r.last.ssid && h('span.sub', r.last.ssid)] },
        { label: t('dv.cert'), cell: (r) => (r.cert ? tag(r.cert.days < 0 ? t('usr.expired') : fDate(r.cert.expires), r.cert.days < 0 ? 'bad' : r.cert.days < 30 ? 'warn' : '') : h('span.muted', r.method)) }, { label: t('c.sessions'), num: 1, cell: (r) => num(r.sessions) }, { label: t('c.traffic'), num: 1, cell: (r) => traffic(r.up, r.down) },
      ], d.rows, (r) => sheet(uni(r.mac)?.name || r.last.user, r.mac, (close) => [h('div.body.stack', facts([[t('c.user'), r.last.user], [t('c.vendor'), uni(r.mac)?.vendor], [t('c.ip'), r.last.ip], [t('c.ap'), apEl(r.last.nas, r.last.nas_ip)], [t('c.ssid'), r.last.ssid], [t('c.signal'), signal(uni(r.mac))], [t('dv.first'), fDT(r.first)], [t('dv.last'), fDT(r.last.stop || r.last.last)], [t('c.sessions'), num(r.sessions)], [t('c.time'), dur(r.seconds)], [t('c.down'), bytes(r.down)], [t('c.up'), bytes(r.up)], [t('c.method'), r.method], [t('dv.cert'), r.cert && `${r.cert.cn}, ${t('dv.until', { d: fDate(r.cert.expires) })}`]]), r.random && note('', 'info', h('b', t('dv.random')), h('p', t('dv.random2')))),
        h('div.foot', truth(r.last).state === 'online' && btn(t('wf.live'), 'wifi', () => { close(); openSession(r.last); }), h('span.grow'), h('a.btn', { href: link('wifi/history', { mac: r.mac }), onclick: close }, t('usr.sessions')))])) : empty('device', t('dv.empty'), t('wf.empty2')))];
  },
};

// ---- sign-ins ----
export const signins = {
  poll: 10000,
  load: (p) => get('signins?' + qs(p)),
  view(d, p) {
    return [head(t('nav.signins'), t('si.lead')),
      filters('signins', p, [searchBox(p), h('label', t('c.result'), choice('result', [['', t('all')], ['ok', t('si.ok')], ['failed', t('si.failed')]], p.result || '')), h('label', t('from'), dateInp('from', p.from)), h('label', t('to'), dateInp('to', p.to))]),
      h('section.panel.flush', d.rows.length ? [table([
        { label: t('c.when'), cell: (r) => h('span.nowrap', fDTS(r.at)) }, { label: t('c.user'), cell: (r) => [h('strong', r.user), r.mac && h('span.sub', r.mac)] }, { label: t('c.result'), cell: (r) => (r.ok ? tag(t('si.ok'), 'good', 'check') : tag(t('si.failed'), 'bad', 'x')) }, { label: t('si.reason'), cell: (r) => (r.ok ? '' : h('span', { title: r.reason }, reason(r.reason))) }, { label: t('c.ap'), cell: (r) => (r.nas ? [apEl(r.nas, r.nas_ip), r.ssid && h('span.sub', r.ssid)] : '') }, { label: t('c.method'), cell: (r) => r.method.replace(/^TLS$/, 'EAP-TLS') },
      ], d.rows), pager(d, (n) => go('signins', { ...p, page: n }))] : empty('signin', t('si.empty'), t('wf.nomatch2')))];
  },
};
