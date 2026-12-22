import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { decryptUmpUnit, encryptUmpUnit, openUmpMeta } from '../src/ump-protection.js';
import { makeIndex } from './ump-meta-fixtures.mjs';
import { readCompact } from '../src/ump-compact.js';

const script = fileURLToPath(new URL('./ump-protection.php', import.meta.url));
const profile = 'phpffmpeg-ump-experimental-aes256ctr-hmac256';
const header = Buffer.from(`["${profile}","v",[["video",65536,[2]]],["map",[["flag",true]]]]`);
const record = length => Buffer.concat([Buffer.from([length, 0, 0, 0]), Buffer.alloc(16, 0x22), Buffer.alloc(32, 0x33)]);
const compactVector = execFileSync('php', [script, 'compact-vector']);
assert.deepEqual(compactVector, Buffer.concat([Buffer.from([header.length, 0, 0, 0]), header, record(9), record(32)]));
const decodedVector = readCompact(compactVector, profile, 'v');
assert.equal(decodedVector.custom.flag, true);
assert.deepEqual(decodedVector.mapping.map(row => row.slice(0, 6)), [
  ['video', null, 'v/video/0.m4s', 0, 9, 41], ['video', 65536, 'v/video/0.m4s', 9, 32, 41],
]);
const raw = execFileSync('php', [script]);
assert.equal(createHash('sha256').update(raw).digest('hex'), 'cf3e15b70cdb1204b454bab9170efbc1789c0dac06901c86d31b69854079261e');
const vector = JSON.parse(raw);
const decode = value => Uint8Array.from(Buffer.from(value, 'base64'));
const master = decode(vector.master);
const ciphertext = decode(vector.ciphertext);
const nonce = decode(vector.nonce);
const tag = decode(vector.tag);
const clear = await decryptUmpUnit(ciphertext, vector.context, master, nonce, tag);
assert.deepEqual(clear, decode(vector.clear));
const encrypted = await encryptUmpUnit(clear, vector.context, master, nonce);
assert.deepEqual(encrypted.ciphertext, ciphertext);
assert.deepEqual(encrypted.tag, tag);
const meta = await openUmpMeta(decode(vector.meta), 'release-1', master);
assert.deepEqual(meta.mapping, { tracks: ['video'] });
assert.equal(meta.custom.title, '中文');
for (const custom of [{ ['__proto__']: [{ ok: true }] }, { x: Array(255).fill(null) },
  { x: 'a'.repeat(65528) }, { x: [[[[[[[true]]]]]]] }]) {
  const bytes = execFileSync('php', [script, 'custom'], { input: JSON.stringify(custom) });
  const decoded = await openUmpMeta(bytes, 'simulation', master);
  assert.deepEqual(decoded.custom, custom);
  assert.ok(Object.isFrozen(decoded.custom));
  if (Object.hasOwn(custom, '__proto__')) {
    assert.ok(Object.isFrozen(decoded.custom.__proto__));
    assert.ok(Object.isFrozen(decoded.custom.__proto__[0]));
  }
}
const bad = ciphertext.slice();
bad[0] ^= 1;
await assert.rejects(decryptUmpUnit(bad, vector.context, master, nonce, tag), /authentication/);
await assert.rejects(openUmpMeta(decode(vector.meta), 'old-release', master));
for (const i of [0, 3, 7, 8, 9, 13, 25, 41]) {
  const bytes = decode(vector.meta);
  bytes[i] ^= 1;
  await assert.rejects(openUmpMeta(bytes, 'release-1', master));
}
console.log('UMP PHP/JS vectors, equal-length CTR, metadata GCM and failures passed');

// Fixed-width stand-ins for nonce/tag only; no synthetic media is encrypted.
for (const group of [1, 100, 2250]) {
  const index = makeIndex(2250, group, 12);
  const sizes = new Map(index.objects.map(o => [o.objectId, o.lengthBytes]));
  const rows = index.tracks.flatMap(t => {
    let previous, number = -1;
    return [t.init, ...t.segments].map(u => {
      if (u.objectId !== previous) { number++; previous = u.objectId; }
      return [t.trackId, u.sequence ?? null, `simulation/${t.trackId}/${number}.m4s`, u.offsetBytes,
        u.lengthBytes, sizes.get(u.objectId), vector.nonce, vector.tag];
    });
  });
  const bytes = execFileSync('php', [script, 'capacity'], { input: JSON.stringify(rows), maxBuffer: 4194304 });
  const decoded = await openUmpMeta(bytes, 'simulation', master);
  assert.equal(decoded.mapping.length, 20259);
  assert.deepEqual(decoded.mapping, rows);
  assert.deepEqual(decoded.custom, {});
  const compact = execFileSync('php', [script, 'capacity', 'compact'], { input: JSON.stringify(rows), maxBuffer: 4194304 });
  await assert.rejects(openUmpMeta(compact, 'simulation', master));
  await assert.rejects(openUmpMeta(bytes, 'simulation', master, 2));
  const short = await openUmpMeta(compact, 'simulation', master, 2);
  assert.ok(Object.isFrozen(short.custom));
  assert.deepEqual(short.mapping.map(row => [...row.slice(0, 6), ...row.slice(6).map(v => Buffer.from(v).toString('base64'))]), rows);
  assert.ok(compact.length < bytes.length / 2);
  console.log('Segments per object', group, 'original', bytes.length, 'compact', compact.length);
}
