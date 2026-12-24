// QR Code generator: byte mode, error correction level M, versions 1-10.
import { h } from './core.js';
const EC = [0, [10, 1, 16], [16, 1, 28], [26, 1, 44], [18, 2, 32], [24, 2, 43], [16, 4, 27], [18, 4, 31], [22, 2, 38, 2, 39], [22, 3, 36, 2, 37], [26, 4, 43, 1, 44]];
const ALIGN = [0, [], [6, 18], [6, 22], [6, 26], [6, 30], [6, 34], [6, 22, 38], [6, 24, 42], [6, 26, 46], [6, 28, 50]];
const EXP = [], LOG = [];
for (let i = 0, x = 1; i < 255; i++) { EXP[i] = x; LOG[x] = i; x <<= 1; if (x & 256) x ^= 285; }
const mul = (a, b) => (a && b ? EXP[(LOG[a] + LOG[b]) % 255] : 0);
function rs(data, n) {
  let g = [1];
  for (let i = 0; i < n; i++) { const m = [...g, 0]; g.forEach((c, j) => { m[j + 1] ^= mul(c, EXP[i]); }); g = m; }
  const r = [...data, ...Array(n).fill(0)];
  for (let i = 0; i < data.length; i++) { const c = r[i]; if (c) g.forEach((x, j) => { r[i + j] ^= mul(x, c); }); }
  return r.slice(data.length);
}
export function matrix(text) {
  const bytes = [...new TextEncoder().encode(text)];
  let v = 1, blocks;
  for (; ; v++) { if (v > 10) throw new Error('text too long'); const e = EC[v]; blocks = []; for (let i = 1; i < e.length; i += 2) for (let k = 0; k < e[i]; k++) blocks.push(e[i + 1]); if (blocks.reduce((a, b) => a + b) >= bytes.length + (v > 9 ? 3 : 2)) break; }
  const total = blocks.reduce((a, b) => a + b), bits = [];
  const put = (x, n) => { for (let i = n - 1; i >= 0; i--) bits.push((x >> i) & 1); };
  put(4, 4); put(bytes.length, v > 9 ? 16 : 8); bytes.forEach((b) => put(b, 8)); put(0, Math.min(4, total * 8 - bits.length)); while (bits.length % 8) bits.push(0);
  const cw = []; for (let i = 0; i < bits.length; i += 8) cw.push(parseInt(bits.slice(i, i + 8).join(''), 2)); for (let p = 236; cw.length < total; p ^= 236 ^ 17) cw.push(p);
  let o = 0; const D = blocks.map((n) => cw.slice(o, (o += n))), E = D.map((d) => rs(d, EC[v][0])), out = [];
  for (let i = 0; i < Math.max(...blocks); i++) for (const d of D) if (i < d.length) out.push(d[i]);
  for (let i = 0; i < EC[v][0]; i++) for (const e of E) out.push(e[i]);
  const N = 17 + 4 * v, M = Array.from({ length: N }, () => Array(N).fill(null));
  const set = (r, c, x) => { if (r >= 0 && c >= 0 && r < N && c < N) M[r][c] = x; };
  for (const [r, c] of [[0, 0], [0, N - 7], [N - 7, 0]]) for (let i = -1; i < 8; i++) for (let j = -1; j < 8; j++) set(r + i, c + j, +(i >= 0 && i < 7 && j >= 0 && j < 7 && (i % 6 === 0 || j % 6 === 0 || (i > 1 && i < 5 && j > 1 && j < 5))));
  for (const a of ALIGN[v]) for (const b of ALIGN[v]) if (M[a][b] === null) for (let i = -2; i < 3; i++) for (let j = -2; j < 3; j++) set(a + i, b + j, +(Math.max(Math.abs(i), Math.abs(j)) !== 1));
  for (let i = 8; i < N - 8; i++) { M[6][i] ??= +(i % 2 === 0); M[i][6] ??= +(i % 2 === 0); }
  const fmt = (m) => { let d = m, r = d << 10; for (let i = 14; i > 9; i--) if (r & (1 << i)) r ^= 1335 << (i - 10); r = ((d << 10) | r) ^ 21522; const b = (i) => (r >> i) & 1; for (let i = 0; i < 6; i++) M[i][8] = b(i); M[7][8] = b(6); M[8][8] = b(7); M[8][7] = b(8); for (let i = 9; i < 15; i++) M[8][14 - i] = b(i); for (let i = 0; i < 8; i++) M[8][N - 1 - i] = b(i); for (let i = 8; i < 15; i++) M[N - 15 + i][8] = b(i); M[N - 8][8] = 1; };
  fmt(0);
  if (v > 6) { let r = v << 12; for (let i = 17; i > 11; i--) if (r & (1 << i)) r ^= 7973 << (i - 12); r |= v << 12; for (let i = 0; i < 18; i++) { const b = (r >> i) & 1, a = Math.floor(i / 3), c = N - 11 + (i % 3); M[a][c] = b; M[c][a] = b; } }
  const stream = out.flatMap((b) => [7, 6, 5, 4, 3, 2, 1, 0].map((i) => (b >> i) & 1)); let k = 0;
  for (let c = N - 1, up = true; c > 0; c -= 2, up = !up) { if (c === 6) c--; for (let i = 0; i < N; i++) { const r = up ? N - 1 - i : i; for (const cc of [c, c - 1]) if (M[r][cc] === null) M[r][cc] = (stream[k++] || 0) ^ +((r + cc) % 2 === 0); } }
  return M;
}
export function qr(text) { const M = matrix(text), N = M.length; return h('svg', { viewBox: `0 0 ${N} ${N}`, 'shape-rendering': 'crispEdges', role: 'img', 'aria-label': 'QR' }, h('path', { fill: '#000', d: M.flatMap((r, y) => r.map((c, x) => (c ? `M${x} ${y}h1v1h-1z` : ''))).join('') })); }
