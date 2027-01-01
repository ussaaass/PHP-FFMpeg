import { createHash } from 'node:crypto';
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';

const root = import.meta.dirname;
const read = path => readFileSync(resolve(root, path), 'utf8');
const json = path => JSON.parse(read(path));
const problems = [];
const remote = new Set();
const sources = new Map();
const records = new Set();
const matrix = 'compliance/standards-matrix.md';
const register = 'standards/SOURCES.md';
const files = ['README.md', '../README.md', 'specs/SDD-20261221-standards-evidence-and-traceability.md',
  'specs/SDD-20261229-f24-stage-recovery.md', 'evidence/F24.md',
  'specs/SDD-20261230-f25-object-storage-resume.md',
  'F25-storage-guide.md', 'F08-waveform-guide.md', 'specs/SDD-20261227-f08-waveform-peaks.md',
  'F12-loudness.md', 'specs/SDD-20261228-f12-loudness.md',
  'F13-clipping.md', 'specs/SDD-20261228-f13-clipping.md',
  'F09-metadata-guide.md', 'specs/SDD-20261231-f09-metadata.md',
  'specs/SDD-20261228-f21-encoder-benchmarks.md',
  'specs/SDD-20261224-f04-quality.md',
  'specs/SDD-20261224-f11-subtitles.md',
  'specs/SDD-20261227-f20-hardware-fallback.md',
  'specs/SDD-20261226-f17-quality-metrics.md',
  'specs/SDD-20261224-f23-run-reports.md'];
for (const name of readdirSync(resolve(root, 'specs'))) {
  if (/^SDD-20261224-f(01|02|03|05|06|07)-.*\.md$/.test(name)) files.push(`specs/${name}`);
  if (/^SDD-20261222-(ump-security|unified-media-protection|vod-sdk-review|vod-tracks-grouping-incremental)\.md$/.test(name)) files.push(`specs/${name}`);
}
for (const dir of ['standards', 'decisions', 'evidence', 'compliance', 'releases']) {
  for (const name of readdirSync(resolve(root, dir))) if (name.endsWith('.md')) files.push(`${dir}/${name}`);
}

if (!files.includes('evidence/F24-matrix.md')) throw new Error('Missing recovery matrix');
const han = /\p{Script=Han}/u;
const links = line => Array.from(line.matchAll(/\]\(([^)]+)\)/g), m => m[1]);
// Older specifications also cite tests, which are omitted from source archives.
const testSource = 'https://github.com/ussaaass/PHP-FFMpeg/blob/';
for (const dir of ['specs', 'evidence']) {
  for (const name of readdirSync(resolve(root, dir))) {
    if (!name.endsWith('.md')) continue;
    const file = `${dir}/${name}`;
    for (const url of links(read(file))) {
      if (url.startsWith('../../tests/')) problems.push(`${file}: archive excludes ${url}`);
      if (!url.startsWith(testSource)) continue;
      const target = url.slice(testSource.length).split('#')[0];
      if (!/^[a-f0-9]{40}\/.+/.test(target)) problems.push(`${file}: expected a pinned source file: ${url}`);
      const path = target.slice(41);
      if (path.startsWith('tests/') && existsSync(resolve(root, '../tests')) && !existsSync(resolve(root, '..', path))) {
        problems.push(`${file}: missing test source ${path}`);
      }
    }
  }
}
const headings = text => text.split('\n').filter(s => /^#+ /.test(s))
  .map(s => s.replace(/^#+ /, '').toLowerCase().replace(/ /g, '-'));
for (const file of files) {
  const lines = read(file).split('\n');
  const navigationEnd = lines.indexOf('## SDD 文档管理');
  if (file === '../README.md' && !lines.some(line => line.includes('doc/compliance/standards-matrix.md'))) {
    problems.push(`${file}: missing engineering navigation`);
  }
  let code = false;
  for (const [i, line] of lines.entries()) {
    const where = `${file}:${i + 1}`;
    if (file === '../README.md' && !line.includes('doc/compliance/') && !line.includes('doc/evidence/F20.md') && !line.includes('doc/evidence/F21.md')) continue;
    if (file === 'README.md' && i >= navigationEnd && !/SDD-2026122[12]-/.test(line)) continue;
    if (line.startsWith('```')) code = !code;
    if (code || !line.trim() || line.startsWith('```')) continue;
    if (line.trimEnd() !== line) problems.push(`${where}: trailing whitespace`);
    const id = line.match(/^### (E\d{3}|ADR-\d{4})$/)?.[1];
    if (id) {
      if (records.has(id) || !han.test(lines[i + 1] ?? '')) problems.push(`${where}: duplicate or empty ${id}`);
      records.add(id);
    } else if (file !== '../README.md' && !line.startsWith('|')) {
      if (han.test(line)) {
        const next = lines[i + 1] ?? '';
        if (han.test(next) || !/[a-z]/i.test(next) || links(line).join() !== links(next).join()) {
          problems.push(`${where}: missing English line or mismatched links`);
        }
      } else if (!han.test(lines[i - 1] ?? '')) problems.push(`${where}: missing Chinese line`);
    }
    for (const url of links(line)) {
      if (url.startsWith('https://')) {
        if (file.startsWith('standards/')) remote.add(url);
        continue;
      }
      const [path, anchor] = url.split('#');
      const target = path ? resolve(root, dirname(file), path) : file;
      if (!existsSync(resolve(root, target)) || (anchor && !headings(read(target)).includes(anchor))) {
        problems.push(`${where}: broken link ${url}`);
      }
    }
    if (file === register && line.startsWith('| ') && !/^\| (ID |---)/.test(line)) {
      const [, key, title, version, scope] = line.split('|').map(x => x.trim());
      if (!/^[A-Z0-9]+$/.test(key) || sources.has(key) || !links(title)[0]?.startsWith('https://') || !version || !scope) {
        problems.push(`${where}: duplicate or incomplete source ${key}`);
      }
      sources.set(key, version);
    }
  }
}

const referenced = new Set();
for (const [i, row] of read(matrix).split('\n').entries()) {
  if (!row.startsWith('| ') || /^\| (来源|---)/.test(row)) continue;
  const [, keys, implementation, decision, evidence, status] = row.split('|').map(x => x.trim());
  const where = `${matrix}:${i + 1}`;
  for (const key of keys.split(/,\s*/)) if (!sources.has(key)) problems.push(`${where}: unknown source ${key}`);
  if (!links(implementation).length || !['Verified', 'Partial', 'Specific', 'Custom', 'Deviation', 'Pending'].includes(status)) {
    problems.push(`${where}: missing implementation or invalid status`);
  }
  for (const [field, group] of [[decision, 'decisions'], [evidence, 'evidence']]) {
    const ids = field?.match(/ADR-\d{4}|E\d{3}/g) ?? [];
    if (!ids.length) problems.push(`${where}: missing ${group}`);
    for (const id of ids) {
      if (!records.has(id) || !field.includes(`[${id}](../${group}/README.md#${id.toLowerCase()})`)) {
        problems.push(`${where}: invalid ${id} reference`);
      }
      referenced.add(id);
    }
  }
}
for (const id of records) if (!referenced.has(id)) problems.push(`${matrix}: missing ${id}`);

const hls = json('../player/package.json').dependencies['hls.js'];
const locked = json('../player/package-lock.json').packages['node_modules/hls.js'].version;
if (hls !== locked || sources.get('HJS') !== `${hls} implementation` || !read(register).includes(`/tree/v${hls}/src)`)) {
  problems.push(`${register}: review hls.js ${hls} (locked ${locked}) and ADR-0006`);
}
const vector = 'vectors/CTR-HMAC-V2-001.json';
if (createHash('sha256').update(read(vector)).digest('hex') !== '599aa788328f533de2148e193b08f09396378a7c97b3005f46ed61452e73e3ce') {
  problems.push(`${vector}: fixed vector changed`);
}
const data = json('evidence/observations.json');
const hashes = [data.clipSha256, ...[...data.memory, ...data.runtime.reports].map(r => r.sha256)];
if (hashes.some(h => !/^[a-f0-9]{64}$/.test(h)) || new Set(hashes).size !== hashes.length ||
    data.runtime.reports.length !== 3 || data.memory.length !== 4 ||
    data.memory.some(r => !(r.rendererPeakMiB > 0 && r.samples === 61 && r.ended))) {
  problems.push('evidence/observations.json: incomplete historical extracts');
}

if (process.argv.includes('--online')) {
  const queue = [...remote];
  await Promise.all(Array.from({ length: 4 }, async () => {
    while (queue.length) {
      const url = queue.shift();
      try {
        const response = await fetch(url, { signal: AbortSignal.timeout(15000) });
        await response.body?.cancel();
        if (!response.ok) problems.push(`${url}: HTTP ${response.status}`);
      } catch (error) {
        problems.push(`${url}: ${error.cause?.message ?? error.message}`);
      }
    }
  }));
}
if (problems.length) {
  console.error(problems.join('\n'));
  process.exitCode = 1;
} else console.log(`Checked ${sources.size} sources, ${records.size} records, hls.js ${hls} and V2 vector.`);
