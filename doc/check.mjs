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
const files = [
  'README.md', '../README.md', '../CONTRIBUTING.md', '../AGENTS.md',
  'features.md', 'feature-feasibility.md', 'specs/SDD-20261221-fork-releases.md',
  'specs/SDD-20261221-standards-evidence-and-traceability.md',
  'specs/SDD-20261222-f01-runtime-capabilities.md',
];
for (const dir of ['standards', 'decisions', 'evidence', 'compliance']) {
  for (const name of readdirSync(resolve(root, dir))) if (name.endsWith('.md')) files.push(`${dir}/${name}`);
}

const han = /\p{Script=Han}/u;
const links = line => Array.from(line.matchAll(/\]\(([^)]+)\)/g), m => m[1]);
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
    if (file === '../README.md' && !line.includes('doc/compliance/') && !line.startsWith('**Development:**')) continue;
    if (file === 'README.md' && i >= navigationEnd && !line.includes('SDD-20261221-')) continue;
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

// Both tables retain IDs in allocation order, even for rejected proposals.
function featureRows(file, width) {
  const rows = new Map();
  for (const [i, line] of read(file).split('\n').entries()) {
    if (!line.startsWith('|') || /^\| (ID |---)/.test(line)) continue;
    const cells = line.slice(1, -1).split('|').map(x => x.trim());
    const id = cells[0];
    if (!line.endsWith('|') || cells.length !== width || cells.some(x => !x)
      || id !== `F${String(rows.size + 1).padStart(2, '0')}` || rows.has(id)) {
      problems.push(`${file}:${i + 1}: malformed, duplicate or out-of-order feature ${id}`);
    }
    rows.set(id, cells);
  }
  return rows;
}
const candidates = featureRows('feature-feasibility.md', 5);
const features = featureRows('features.md', 7);
const specified = new Set(['Approved', 'Implementing', 'Review', 'Merged', 'Released']);
const states = new Set(['Proposed', 'Research', 'Blocked', 'Deferred', 'Rejected', ...specified]);
if (features.size < 33 || features.size !== candidates.size) problems.push('Feature registers differ or lost baseline entries');
for (const [id, [, , state, owner, references = '', , tag]] of features) {
  if (!candidates.has(id) || !states.has(state)) problems.push(`${id}: unknown feature or state`);
  const refs = links(references);
  if (state !== 'Proposed' && (owner === '-' || !refs.length)) problems.push(`${id}: missing owner or reference`);
  if (specified.has(state) && !refs.some(url => /^specs\/SDD-.*\.md$/.test(url))) problems.push(`${id}: missing local SDD`);
  if (['Merged', 'Released'].includes(state) && !refs.some(url => /\/commit\/[a-f0-9]{7,40}$/.test(url))) {
    problems.push(`${id}: missing merge commit link`);
  }
  if (state === 'Released' ? !/^v\d+\.\d+\.\d+(?:-rc\.[1-9]\d*)?$/.test(tag) : tag !== '-') {
    problems.push(`${id}: inconsistent first tag`);
  }
}
for (const file of ['features.md', 'feature-feasibility.md']) {
  for (const [id] of read(file).matchAll(/\bF\d+\b/g)) {
    if (!features.has(id)) problems.push(`${file}: unknown feature reference ${id}`);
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
} else console.log(`Checked ${features.size} features, ${sources.size} sources, ${records.size} records, hls.js ${hls} and V2 vector.`);
