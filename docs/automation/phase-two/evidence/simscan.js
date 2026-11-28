// Near-duplicate scan over stored title embeddings (read-only export). node simscan.js vec.tsv titles.tsv
const fs = require('fs');
const [vecFile, titleFile] = process.argv.slice(2);
const titles = new Map();
for (const l of fs.readFileSync(titleFile, 'utf8').split('\n')) { const i = l.indexOf('\t'); if (i > 0) titles.set(+l.slice(0, i), l.slice(i + 1)); }
const byArea = new Map();
for (const l of fs.readFileSync(vecFile, 'utf8').split('\n')) {
  if (!l) continue;
  const [id, area, hex] = l.split('\t');
  const buf = Buffer.from(hex, 'hex');
  const v = new Float32Array(buf.length / 4);
  for (let i = 0; i < v.length; i++) v[i] = buf.readFloatLE(i * 4);
  if (!byArea.has(+area)) byArea.set(+area, []);
  byArea.get(+area).push([+id, v]);
}
const bands = [0.99, 0.97, 0.95, 0.92];
const pairCount = Object.fromEntries(bands.map(b => [b, 0]));
const inBand = Object.fromEntries(bands.map(b => [b, new Set()]));
const examples = { 0.99: [], 0.97: [], 0.95: [] };
const norm = s => s.toLowerCase().replace(/training course|course/g, '').replace(/[^a-z0-9]+/g, ' ').trim();
let nn = [];
for (const [area, list] of byArea) {
  const n = list.length;
  const best = new Float32Array(n).fill(-1);
  for (let i = 0; i < n; i++) {
    const a = list[i][1];
    for (let j = i + 1; j < n; j++) {
      const b = list[j][1];
      let d = 0;
      for (let k = 0; k < a.length; k++) d += a[k] * b[k];
      if (d > best[i]) best[i] = d;
      if (d > best[j]) best[j] = d;
      if (d >= 0.92) {
        for (const t of bands) if (d >= t) { pairCount[t]++; inBand[t].add(list[i][0]); inBand[t].add(list[j][0]); }
        const ti = titles.get(list[i][0]) || '', tj = titles.get(list[j][0]) || '';
        if (norm(ti) !== norm(tj)) {   // exact-title duplicates are counted separately by SQL
          for (const t of [0.99, 0.97, 0.95]) if (d >= t && (t === 0.95 ? d < 0.97 : t === 0.97 ? d < 0.99 : true) && examples[t].length < 8 && Math.random() < 0.05) {
            examples[t].push([d.toFixed(3), area, list[i][0], ti, list[j][0], tj]);
          }
        }
      }
    }
  }
  for (let i = 0; i < n; i++) if (best[i] >= 0) nn.push(best[i]);
}
nn.sort((x, y) => x - y);
const q = p => nn[Math.floor(p * (nn.length - 1))].toFixed(3);
console.log(JSON.stringify({
  courses: nn.length, areas: byArea.size,
  nearest_neighbour: { p10: q(0.1), p50: q(0.5), p90: q(0.9) },
  pairs: pairCount, courses_in_pairs: Object.fromEntries(bands.map(b => [b, inBand[b].size])),
  examples,
}, null, 1));
