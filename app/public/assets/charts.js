import { h, apColor, uni, S, now, link } from './core.js';
import { t, bytes, num, parse, fTime, fDay, fDT, dur } from './i18n.js';

// ---- tooltip ----
let tip;
function showTip(e, kids) { tip ||= document.body.appendChild(h('div.tip', { role: 'tooltip' })); tip.replaceChildren(...kids.flat().filter(Boolean)); (document.querySelector('dialog[open]') || document.body).append(tip); tip.hidden = false; moveTip(e); }
function moveTip(e) { if (!tip) return; const r = tip.getBoundingClientRect(); const x = e.clientX ?? e.target.getBoundingClientRect().left, y = e.clientY ?? e.target.getBoundingClientRect().top; tip.style.left = Math.min(innerWidth - r.width - 8, Math.max(8, x + 14)) + 'px'; tip.style.top = (y + r.height + 24 > innerHeight ? y - r.height - 12 : y + 16) + 'px'; }
export function hideTip() { if (tip) tip.hidden = true; }
const tipOn = (kids) => ({ onpointerenter: (e) => showTip(e, kids()), onpointermove: moveTip, onpointerleave: hideTip, onfocus: (e) => showTip(e, kids()), onblur: hideTip });
const tipRow = (color, label, value) => h('div', color && h('span.dot', { css: { background: color } }), h('span', label), h('span', value));

export const legend = (items) => h('div.legend', items.map(([c, l]) => h('span.ap', h('span.dot', { css: { background: c } }), l)));

function nice(max, base) { if (max <= 0) return base === 1000 ? 1e6 : 4; const p = 10 ** Math.floor(Math.log10(max)); for (const m of [1, 2, 4, 5, 8, 10]) if (m * p >= max) return m * p; return 10 * p; }
/** Stacked columns. series: [{key, label, color}], lower series first. */
export function columns(rows, series, { label, tick, every = 1, format = num, traffic, height = 200, width = 640, name }) {
  const W = width, H = height, L = 58, B = 24, T = 8;
  const max = nice(Math.max(...rows.map((r) => series.reduce((a, s) => a + r[s.key], 0))), traffic ? 1000 : 1);
  const step = (W - L) / rows.length, w = Math.min(24, step * 0.66), y = (v) => T + (H - T - B) * (1 - v / max);
  const ticks = max < 4 && !traffic ? [...Array(max + 1).keys()] : [0, max / 2, max].filter((v) => traffic || Number.isInteger(v));
  return h('div.chart', h('svg', { viewBox: `0 0 ${W} ${H}`, role: 'img', 'aria-label': name },
    ticks.map((v) => [h('line.grid', { x1: L, x2: W, y1: y(v), y2: y(v) }), h('text', { x: L - 8, y: y(v) + 4, 'text-anchor': 'end' }, format(v))]),
    rows.map((r, i) => {
      const x = L + step * i + (step - w) / 2;
      let sum = 0;
      const drawn = series.filter((s) => r[s.key] > 0);
      return [drawn.map((s, k) => {
        const y0 = y(sum) - (k ? 2 : 0); sum += r[s.key]; const y1 = Math.min(y(sum), y0 - 1.5); const top = k === drawn.length - 1; const q = top ? Math.min(4, w / 2, y0 - y1) : 0;
        return h('path', { css: { fill: s.color }, d: `M${x} ${y0}V${y1 + q}q0 ${-q} ${q} ${-q}h${w - 2 * q}q${q} 0 ${q} ${q}V${y0}z` });
      }), i % every === 0 && h('text', { x: L + step * (i + 0.5), y: H - 6, 'text-anchor': 'middle' }, tick(r)),
      h('rect.hit', { x: L + step * i, y: T, width: step, height: H - T - B, ...tipOn(() => [h('b', label(r)), ...series.slice().reverse().map((s) => tipRow(s.color, s.label, format(r[s.key])))]) })];
    })));
}
export const trafficSeries = () => [{ key: 'down', label: t('c.down'), color: 'var(--s1)' }, { key: 'up', label: t('c.up'), color: 'var(--s2)' }];
export const trafficChart = (days, name, height, width) => columns(days, trafficSeries(), { name, height, width, traffic: true, format: bytes, every: Math.ceil(days.length / (width > 700 ? 15 : 8)), tick: (r) => fDay(r.day).replace(/^\S+\s/, ''), label: (r) => fDay(r.day) });
export const hourChart = (hours, name) => columns(hours, [{ key: 'ok', label: t('si.ok'), color: 'var(--s1)' }, { key: 'failed', label: t('si.failed'), color: 'var(--crit)' }], { name, every: 4, tick: (r) => fTime(r.at), label: (r) => `${fTime(r.at)}–${fTime(new Date(parse(r.at).getTime() + 3600e3))}` });
export function bars(rows, value, format, dot) {
  const max = Math.max(1, ...rows.map(value));
  return h('div.hbar', rows.map((r) => [h('span.nm', { title: r.name }, dot && h('span.dot', { css: { background: dot(r), 'margin-right': '8px' } }), r.name || t('unknown')), h('div.bar', { css: { width: (100 * value(r)) / max + '%', ...(dot ? { background: dot(r) } : {}) } }), h('span.num', format(value(r)))]));
}

/** The air timeline: one lane per device, one color per access point. */
export function air(d, onOpen) {
  const from = parse(d.from).getTime(), to = parse(d.to).getTime(), span = to - from, n = now().getTime();
  const days = Math.round(span / 864e5);
  const lanes = new Map();
  for (const s of d.rows) { const k = s.user.toLowerCase() + '|' + s.mac; if (!lanes.has(k)) lanes.set(k, []); lanes.get(k).push(s); }
  const at = (x) => (100 * (Math.min(to, Math.max(from, x)) - from)) / span;
  const marks = days === 1 ? [0, 3, 6, 9, 12, 15, 18, 21, 24].map((x) => [x / 24, `${x}:00`]) : [...Array(days).keys()].map((x) => [(x + 0.5) / days, fDay(new Date(from + (x + 0.5) * 864e5))]);
  const row = [...lanes.values()].sort((a, b) => a[0].user.localeCompare(b[0].user)).map((list) => {
    const s0 = list[list.length - 1], u = uni(s0.mac);
    const track = h('div.track', { css: { '--step': 100 / (days === 1 ? 24 : days) + '%' } }, list.map((s) => {
      const a = parse(s.start).getTime(); const online = s.state === 'online';
      const b = online ? n : parse(s.stop || s.last).getTime();
      const l = at(a), w = at(Math.max(b, a + 1000)) - l;
      if (b < from) return null;
      return h('button.bar' + (online ? '.open' : '') + (s.state === 'stale' || s.state === 'unconfirmed' ? '.guess' : ''), { type: 'button', 'aria-label': `${s.user}, ${s.nas}, ${fDT(s.start)}`, onclick: () => { hideTip(); onOpen(s); }, css: { left: l + '%', width: `max(3px, ${w}%)`, background: apColor(s.nas_ip) },
        ...tipOn(() => [h('b', s.nas + (s.ssid ? ', ' + s.ssid : '')), tipRow(null, `${fTime(s.start)} – ${s.stop ? fTime(s.stop) : online ? t('now') : '?'}`, dur((b - a) / 1000)), (s.down + s.up) > 0 && tipRow(null, `↓ ${bytes(s.down)}`, `↑ ${bytes(s.up)}`)]) });
    }));
    return h('div.lane', h('div.who', h('a', { href: link('wifi/history', { user: s0.user }), title: s0.user }, u?.name || s0.user), h('small', u?.name && u.name !== s0.user ? s0.user : s0.mac)), track);
  });
  const el = h('div.air', h('div.hours', marks.map(([p, l]) => h('span', { css: { left: p * 100 + '%' } }, l))), row);
  if (n > from && n < to) { const line = h('div.nowline', { css: { left: `calc(var(--lab) + (100% - var(--lab)) * ${at(n) / 100})` } }); el.append(line); }
  return el;
}
export const apLegend = (rows) => { const m = new Map(rows.map((s) => [s.nas_ip, s.nas])); const o = S.nas.map((x) => x.address); return legend([...m].sort((a, b) => o.indexOf(a[0]) - o.indexOf(b[0])).map(([ip, name]) => [apColor(ip), name])); };
