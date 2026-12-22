import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import { appendFileSync, copyFileSync, linkSync, mkdtempSync, readdirSync, readFileSync, rmSync, symlinkSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { decryptUmpUnit, openUmpMeta } from '../src/ump-protection.js';

const cwd = mkdtempSync(join(tmpdir(), 'vod-long-'));
const cs = process.argv.includes('--full') ? 720236 : 3236;
try {
  execFileSync('ffmpeg', ['-nostdin', '-v', 'error', '-f', 'lavfi', '-i',
    'color=size=320x180:rate=25,drawbox=x=20:y=20:w=60:h=60:color=white:t=fill:enable=lt(mod(t\\,2)\\,1)',
    '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000', '-f', 'lavfi', '-i', 'sine=frequency=880:sample_rate=48000',
    '-map', '0:v', '-map', '1:a', '-map', '2:a', '-t', String(cs / 100), '-c:v', 'libx264', '-threads', '2',
    '-preset', 'ultrafast', '-c:a', 'alac', 'source.mp4'], { cwd });
  const input = randomBytes(32);
  const script = fileURLToPath(new URL('./vod-long.php', import.meta.url));
  const mode = process.argv.includes('--seek') ? 'seek' : process.argv.includes('--resume') ? 'resume' : 'replay';
  const recover = mode !== 'replay' || process.argv.includes('--recover');
  const retained = cs === 720236 ? 4000 : 8;
  if (recover) {
    for (const [before, after] of [[0, 3], [3, retained]]) {
      const run = spawnSync('php', [script, String(after - before), String(before), mode], { input, cwd, encoding: 'utf8' });
      assert.notEqual(run.status, 0);
      assert.match(run.stderr + run.stdout, /Injected checkpoint interruption/);
      assert.equal(readFileSync(join(cwd, 'journal'), 'utf8').trim().split('\n').length, after);
    }
    const wrong = spawnSync('php', [script, '0', String(retained)], { input: randomBytes(32), cwd, encoding: 'utf8' });
    assert.notEqual(wrong.status, 0);
    assert.match(wrong.stderr + wrong.stdout, /authentication failed/);
  }
  let reference;
  if (process.argv.includes('--compare')) {
    assert.equal(mode, 'seek');
    const control = mkdtempSync(join(cwd, 'control-'));
    symlinkSync(join(cwd, 'source.mp4'), join(control, 'source.mp4'));
    copyFileSync(join(cwd, 'journal'), join(control, 'journal'));
    for (const name of readdirSync(cwd).filter(name => name.endsWith('.m4s'))) linkSync(join(cwd, name), join(control, name));
    reference = JSON.parse(execFileSync('php', [script, '0', String(retained), 'resume'], { input, cwd: control, maxBuffer: 16777216 }));
  }
  const { index, receipts, stats } = JSON.parse(execFileSync('php', recover ? [script, '0', String(retained), mode] : [script], { input, cwd, maxBuffer: 16777216 }));
  if (reference) {
    assert.deepEqual(reference.stats.skipped, stats.skipped);
    assert.deepEqual(reference.index, index);
    console.log('Same checkpoint, no input seek', { seconds: reference.stats.seconds, childCpu: reference.stats.childCpu });
  }
  if (mode !== 'replay') assert.ok(Object.values(stats.skipped).reduce((a, b) => a + b, 0) >= retained);
  else assert.equal(stats.processes, 2);
  if (mode === 'seek' && stats.skipped.high > 1 && stats.skipped.high < stats.segments.high) {
    assert.deepEqual(stats.seek, { high: Math.floor((stats.skipped.high - 1) * 16 / 5) });
  }
  assert.deepEqual(stats.resources.encoderThreads, { low: 1, high: 1, zh: 1, en: 1 });
  assert.ok((recover || stats.waits > 0) && stats.peakStaging <= 16777216);
  const read = id => {
    const bytes = readFileSync(join(cwd, id.replaceAll('/', '-')));
    assert.deepEqual(receipts[id], { lengthBytes: bytes.length, sha256: createHash('sha256').update(bytes).digest('hex') });
    return bytes;
  };
  const meta = read('long/meta.bin');
  const { mapping } = await openUmpMeta(meta, 'long', input, 2);
  let row = 0, previous, data, objects = 0;
  assert.deepEqual(Object.keys(index.tracks), ['low', 'high', 'zh', 'en']);
  for (const [track, t] of Object.entries(index.tracks)) {
    const file = join(cwd, 'track.mp4');
    let ticks = 0;
    for (const u of [t.init, ...t.segments]) {
      const [id, sequence, object, offset, length, total, nonce, tag] = mapping[row++];
      assert.deepEqual([id, sequence, object, offset, length], [track, u.sequence ?? null, u.objectId, u.offsetBytes, u.lengthBytes]);
      if (previous !== object) { data = read(object); previous = object; objects++; }
      assert.equal(data.length, total);
      const kind = sequence === null ? 'init' : 'media';
      const clear = await decryptUmpUnit(data.subarray(offset, offset + length),
        { release: 'long', track, kind, sequence, object, offset, length }, input, nonce, tag);
      assert.equal(Buffer.from(clear.subarray(4, 8)).toString(), sequence === null ? 'ftyp' : 'moof');
      appendFileSync(file, clear);
      if (sequence !== null) {
        assert.equal(u.presentationStartTicks, ticks);
        ticks += u.durationTicks;
      }
    }
    assert.equal(ticks * 100, cs * t.timescale);
    execFileSync('ffmpeg', ['-nostdin', '-v', 'error', '-xerror', '-threads', '2', '-i', file, '-f', 'null', '-']);
    rmSync(file);
  }
  assert.equal(row, mapping.length);
  assert.equal(objects + 1, Object.keys(receipts).length);
  if (recover) assert.equal(readFileSync(join(cwd, 'journal'), 'utf8').trim().split('\n').length, objects);
  console.log({ duration: cs / 100, objects, units: row, descriptorBytes: meta.length, ...stats });
} finally { rmSync(cwd, { recursive: true, force: true }); }
