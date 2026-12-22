import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import { mkdtempSync, readFileSync, rmSync, statSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { hdSource } from './vod-hd-source.mjs';

const overlap = process.argv.includes('--overlap');
const hardware = process.argv.includes('--videotoolbox');
const ladder = process.argv.includes('--ladder'), quality = process.argv.includes('--quality');
const scaled = process.argv.includes('--scaled');
const sweep = process.argv.includes('--sweep');
const concurrent = process.argv.includes('--concurrent') || sweep;
const extended = process.argv.includes('--extended');
if ((sweep && process.argv.includes('--concurrent')) || (extended && !concurrent) || (concurrent && !ladder) || (scaled && !quality) || (ladder && quality) ||
    ((ladder || quality || process.argv.includes('--hevc')) && !hardware) ||
    (hardware && process.argv.slice(2).some(arg => !['--videotoolbox', '--hevc', '--ladder', '--quality', '--scaled', '--concurrent', '--extended', '--sweep'].includes(arg)))) {
  throw Error('Invalid hardware benchmark options');
}
if (overlap && process.argv.length !== 3) throw Error('Use --overlap alone');
const cwd = mkdtempSync(join(tmpdir(), 'vod-benchmark-'));
const compare = overlap || process.argv.includes('--copy');
const long = compare && process.argv.includes('--long');
const hdLong = compare && !long && process.argv.includes('--hd-long');
const duration = concurrent ? (extended ? 302.36 : 60.36) : compare ? (long || hdLong || process.argv.includes('--full') ? 7202.36 : 60.36) : 10.36;
function metrics(height) {
  const model = !scaled && height === 2160 ? 'vmaf_4k_v0.6.1' : 'vmaf_v0.6.1';
  const reference = scaled ? 'scale=1280:720:flags=lanczos,' : '';
  const filter = `[0:v]setpts=PTS-STARTPTS[d];[1:v]${reference}setpts=PTS-STARTPTS[r];[d][r]libvmaf=model=version=${model}:` +
    'feature=name=psnr|name=float_ssim:log_fmt=json:log_path=metrics.json:n_threads=4:shortest=1:repeatlast=0';
  execFileSync('ffmpeg', ['-v', 'error', '-xerror', '-i', 'top.mp4', '-i', 'source.mp4', '-filter_complex', filter, '-an', '-f', 'null', '-'], { cwd });
  const { frames, pooled_metrics: scores } = JSON.parse(readFileSync(join(cwd, 'metrics.json'), 'utf8'));
  assert.equal(frames.length, Math.round(duration * 25));
  const output = { model, outputHeight: scaled ? 720 : height, frames: frames.length, kbps: Math.round(statSync(join(cwd, 'top.mp4')).size * 8 / duration / 1000) };
  for (const key of ['vmaf', 'psnr_y', 'float_ssim']) {
    assert.ok(Number.isFinite(scores[key]?.mean), `Missing ${key}`);
    output[key] = +scores[key].mean.toFixed(4);
  }
  return output;
}

async function measure(height, mode, backend = mode === 'videotoolbox' ? mode : 'software', batch) {
  if (quality) rmSync(join(cwd, 'top.mp4'), { force: true });
  const script = fileURLToPath(new URL('./vod-benchmark.php', import.meta.url));
  const child = spawn('php', [script, String(height), mode, String(duration), hardware && process.argv.includes('--hevc') ? 'hevc' : 'h264', backend],
    { cwd, stdio: ['ignore', 'pipe', 'inherit'] });
  let output = '', peakKiB = 0, samples = 0, failure;
  child.stdout.on('data', bytes => { output += bytes; });
  if (batch) {
    batch.add(child.pid);
    try {
      const [code] = await once(child, 'close');
      assert.equal(code, 0);
      return JSON.parse(output);
    } finally { batch.delete(child.pid); }
  }
  const timer = setInterval(() => {
    try {
      // Numeric columns only. Sum the encoder and probe processes at the same instant.
      const rows = execFileSync('ps', ['-axo', 'ppid=,rss='], { encoding: 'utf8' }).trim().split('\n');
      let sum = 0;
      for (const row of rows) {
        const [parent, rss] = row.trim().split(/\s+/).map(Number);
        if (parent === child.pid) sum += rss;
      }
      peakKiB = Math.max(peakKiB, sum);
      samples++;
    } catch (error) { failure = error; }
  }, 100);
  try {
    const [code] = await once(child, 'close');
    assert.equal(code, 0);
    if (failure) throw failure;
    assert.ok(peakKiB > 0);
    const { digest, ...stats } = JSON.parse(output);
    clearInterval(timer);
    console.log({ height, mode, backend, peakKiB, samples, ...stats, ...(quality ? metrics(height) : {}) });
    return digest;
  } finally { clearInterval(timer); }
}
async function measureBatch(count) {
  const active = new Set();
  let samples = 0, peakKiB = 0, childPeakKiB = 0, failure;
  const start = performance.now();
  const timer = setInterval(() => {
    try {
      const rows = execFileSync('ps', ['-axo', 'pid=,ppid=,rss='], { encoding: 'utf8' }).trim().split('\n');
      let php = 0, children = 0;
      for (const row of rows) {
        const [pid, parent, rss] = row.trim().split(/\s+/).map(Number);
        if (active.has(pid)) php += rss;
        else if (active.has(parent)) children += rss;
      }
      peakKiB = Math.max(peakKiB, php + children);
      childPeakKiB = Math.max(childPeakKiB, children);
      samples++;
    } catch (error) { failure = error; }
  }, 100);
  try {
    const results = await Promise.allSettled(Array.from({ length: count }, () => measure(2160, 'ladder', 'videotoolbox-lanczos', active)));
    const elapsedMs = Math.round(performance.now() - start);
    for (const result of results) if (result.status === 'rejected') throw result.reason;
    if (failure) throw failure;
    assert.ok(childPeakKiB > 0);
    const jobs = results.map(r => r.value);
    for (const job of jobs) assert.equal(job.digest, jobs[0].digest);
    console.log('Concurrency', { count, duration, elapsedMs, samples, peakKiB, childPeakKiB,
      throughput: +(count * duration * 1000 / elapsedMs).toFixed(3), slowestMs: Math.max(...jobs.map(j => j.elapsedMs)),
      firstVideoMs: jobs.map(j => j.firstVideoMs), cpuMs: jobs.reduce((sum, j) => sum + j.childCpuMs, 0),
      maxStagingBytes: Math.max(...jobs.map(j => j.staging)) });
    return jobs[0].digest;
  } finally { clearInterval(timer); }
}
try {
  for (const height of long ? [180] : concurrent ? [2160] : [1080, 2160]) {
    const source = long ? 'color=size=320x180:rate=25,drawbox=x=20:y=20:w=60:h=60:color=white:t=fill:enable=lt(mod(t\\,2)\\,1)'
      : `testsrc2=size=${height * 16 / 9}x${height}:rate=25`;
    if (hdLong || overlap || concurrent) {
      hdSource(cwd, height, duration);
    } else execFileSync('ffmpeg', ['-y', '-v', 'error', '-f', 'lavfi', '-i', source,
      '-f', 'lavfi', '-i', 'sine=sample_rate=48000', '-t', String(duration), '-c:v', 'libx264', '-threads', '2',
      ...(compare ? ['-g', '80', '-sc_threshold', '0', '-b:v', long ? '250k' : height === 1080 ? '5M' : '16M'] : []),
      '-preset', 'ultrafast', '-c:a', 'aac', 'source.mp4'], { cwd });
    console.log('Source bytes', statSync(join(cwd, 'source.mp4')).size);
    if (sweep) {
      const expected = await measureBatch(1);
      for (const count of [2, 3, 4]) assert.equal(await measureBatch(count), expected);
      continue;
    }
    if (concurrent) {
      const start = performance.now();
      const run = () => measure(height, 'ladder', 'videotoolbox-lanczos');
      const results = await Promise.allSettled([run(), run()]);
      for (const result of results) if (result.status === 'rejected') throw result.reason;
      assert.equal(results[0].value, results[1].value);
      console.log('Concurrent pair', { duration, elapsedMs: Math.round(performance.now() - start) });
      continue;
    }
    if (ladder || quality) {
      const mode = ladder ? 'ladder' : scaled ? 'scaled' : 'quality';
      const expected = await measure(height, mode, 'videotoolbox');
      assert.equal(await measure(height, mode, 'videotoolbox-pipeline'), expected);
      assert.equal(await measure(height, mode, 'videotoolbox-lanczos'), expected);
      if (quality) assert.equal(await measure(height, mode, 'software'), expected);
      continue;
    }
    if (hardware) {
      const expected = await measure(height, 'software');
      assert.equal(await measure(height, 'videotoolbox'), expected);
      continue;
    }
    if (overlap) {
      const expected = await measure(height, 'serial');
      for (const mode of ['overlap', 'overlap', 'serial']) assert.equal(await measure(height, mode), expected);
      continue;
    }
    if (compare) {
      const copy = await measure(height, 'copy');
      if (!hdLong) assert.equal(await measure(height, 'encode'), copy);
      continue;
    }
    const modes = height === 1080 ? ['shared', 'independent'] : ['independent', 'shared'];
    const expected = await measure(height, modes[0]);
    assert.equal(await measure(height, 'hybrid'), expected);
    assert.equal(await measure(height, 'hybrid-memory'), expected);
    assert.equal(await measure(height, modes[1]), expected);
  }
} finally { rmSync(cwd, { recursive: true, force: true }); }
