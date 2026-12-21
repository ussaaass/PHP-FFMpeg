import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { appendFileSync, mkdirSync, mkdtempSync, readFileSync, rmSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const dir = process.argv[2];
const playlist = readFileSync(join(dir, 'index.m3u8'), 'utf8');
const names = playlist.split(/\r?\n/).filter(line => /^seg-\d+\.m4s$/.test(line));
assert.ok(names.length && names.length === playlist.match(/^#EXTINF:/gm).length);
const root = mkdtempSync(join(tmpdir(), 'v2-slice-'));
try {
  const input = join(root, 'source.mp4');
  const output = join(root, 'sliced');
  for (const name of ['init.mp4', ...names]) appendFileSync(input, readFileSync(join(dir, name)));
  const summary = JSON.parse(execFileSync('php', ['-d', 'memory_limit=64M', join(import.meta.dirname, 'slice-fmp4-hls.php'), input, output]));
  assert.equal(summary.segments, names.length);
  assert.equal(summary.allIndependent, true);
  for (const name of ['init.mp4', ...names]) {
    assert.ok(readFileSync(join(dir, name)).equals(readFileSync(join(output, name))), name);
  }
  console.log({ bytes: statSync(input).size, ...summary });
  const longGop = join(root, 'long-gop.mp4');
  execFileSync('ffmpeg', ['-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=160x90:rate=25', '-t', '9',
    '-c:v', 'libx264', '-g', '999', '-sc_threshold', '0', '-movflags', 'empty_moov+default_base_moof', '-frag_duration', '500000', longGop]);
  const slice = target => spawnSync('php', [join(import.meta.dirname, 'slice-fmp4-hls.php'), longGop, target], { encoding: 'utf8' });
  const invalid = slice(join(root, 'invalid'));
  assert.equal(invalid.status, 2, invalid.stderr);
  assert.match(JSON.parse(invalid.stdout).errors.join(' '), /duration .* exceeds target/);
  for (const name of ['index.m3u8', 'fragment-report.json']) {
    const target = join(root, `blocked-${name}`);
    mkdirSync(join(target, name), { recursive: true });
    const blocked = slice(target);
    assert.notEqual(blocked.status, 0);
    assert.ok((blocked.stdout + blocked.stderr).includes(`Failed writing ${name}`));
  }
} finally {
  rmSync(root, { recursive: true, force: true });
}
