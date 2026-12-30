import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

function generate(cwd, n, rate, packets, duration) {
  const samples = n * packets * 1024;
  const end = samples / rate;
  const tone = `aevalsrc='if(gte(n,${samples - 1024}),0.7*sin(2*PI*3000*t),` +
    `if(lt(t,0.4),0.7*sin(2*PI*750*t),if(between(t,${end - 8},${end - 7.6}),` +
    `0.7*sin(2*PI*1500*t),0.08*sin(2*PI*375*t))))':s=${rate}:d=${end}`;
  execFileSync('ffmpeg', ['-v', 'error', '-f', 'lavfi', '-i', tone, '-c:a', 'aac', '-b:a', '128k', 'input.mp4'], { cwd });
  execFileSync('php', ['-d', 'memory_limit=1G', fileURLToPath(new URL('./vod-eos-long.php', import.meta.url)), String(rate), String(duration)], { cwd });
}

async function play({ timing, seek }) {
  const { vodAacConfig } = await import('/player.js');
  const { validSamples, sampleRate } = timing.tracks[0];
  const end = validSamples / sampleRate;
  const media = document.querySelector('audio');
  const ctx = new AudioContext({ sampleRate: 48000 });
  const blocks = [], eos = [], errors = [];
  const code = `registerProcessor('markers', class extends AudioWorkletProcessor {
    process([input]) {
      const x = input[0];
      if (x) {
        let power = 0, count = 0;
        for (let i = 0; i < x.length; i++) {
          power += x[i] * x[i];
          if (i && x[i-1] < 0 && x[i] >= 0) count++;
        }
        if (power > 10) this.port.postMessage([currentFrame, count]);
      }
      return true;
    }
  })`;
  await ctx.audioWorklet.addModule(URL.createObjectURL(new Blob([code], { type: 'text/javascript' })));
  const tap = new AudioWorkletNode(ctx, 'markers');
  tap.port.onmessage = e => blocks.push(e.data);
  ctx.createMediaElementSource(media).connect(tap).connect(ctx.destination);
  await ctx.resume();
  const hls = new Hls(vodAacConfig(Hls, timing, { startPosition: seek ? 0 : end - 8, maxBufferLength: 5, maxMaxBufferLength: 8 }));
  let init, offset, ranges;
  hls.on(Hls.Events.INIT_PTS_FOUND, (_, d) => { init ??= [d.frag.sn, d.initPTS, d.timescale, d.frag.playlistOffset]; });
  hls.on(Hls.Events.BUFFER_APPENDING, (_, d) => { offset ??= d.offset; });
  hls.on(Hls.Events.BUFFER_APPENDED, (_, d) => {
    const r = d.timeRanges.audio;
    if (r) ranges = Array.from({ length: r.length }, (_, i) => [r.start(i), r.end(i)]);
  });
  hls.on(Hls.Events.BUFFER_EOS, (_, d) => eos.push(d.type));
  hls.on(Hls.Events.ERROR, (_, d) => errors.push(d.details));
  if (seek) media.ontimeupdate = () => {
    if (media.currentTime > 0.5) { media.ontimeupdate = null; media.currentTime = end - 8; }
  };
  const status = new Promise(done => {
    media.onended = () => done('ended');
    media.onerror = () => done('error');
    setTimeout(() => done('timeout'), 35000);
  });
  hls.attachMedia(media);
  hls.loadSource('/master.m3u8');
  await media.play();
  const result = { status: await status, ended: media.ended, time: media.currentTime, init, offset, ranges, eos, errors, blocks };
  hls.destroy();
  await ctx.close();
  return result;
}

function runLength(blocks, cycles) {
  let best = 0, run = 0, previous = -1;
  for (const [frame, count] of blocks) {
    run = count >= cycles - 1 && count <= cycles ? (frame === previous + 128 ? run + 1 : 1) : 0;
    best = Math.max(best, run);
    previous = frame;
  }
  return best;
}

async function check(browser, dir, seek) {
  const timing = JSON.parse(readFileSync(join(dir, 'timing.json')));
  const { sampleRate, validSamples, primingSamples, lastSequence } = timing.tracks[0];
  const segments = JSON.parse(readFileSync(join(dir, 'index.json'))).tracks.en.segments;
  const end = validSamples / sampleRate;
  const page = await browser.newPage();
  try {
    await page.route('**/*', route => {
      const file = new URL(route.request().url()).pathname.slice(1);
      if (!file) return route.fulfill({ contentType: 'text/html', body: '<audio></audio><script src="/hls.js"></script>' });
      if (file === 'player.js' || file === 'hls.js') {
        const lib = file === 'player.js' ? '../dist/index.js' : '../node_modules/hls.js/dist/hls.js';
        return route.fulfill({ contentType: 'text/javascript', body: readFileSync(new URL(lib, import.meta.url)) });
      }
      if (!/^(?:(?:master|en)\.m3u8|[a-f0-9]{64}\.mp4)$/.test(file)) return route.fulfill({ status: 404 });
      return route.fulfill({ path: join(dir, file) });
    });
    await page.goto('http://127.0.0.1/');
    const { blocks, ...r } = await page.evaluate(play, { timing, seek });
    const markers = [runLength(blocks, 2), runLength(blocks, 4), runLength(blocks.slice(-10), 8)];
    console.log(JSON.stringify({ sampleRate, lastSequence, seek, ...r, markers }));
    assert.equal(r.status, 'ended');
    assert.ok(r.ended && Math.abs(r.time - end) < 0.001);
    assert.deepEqual(r.eos, [null]);
    const [sn, init, scale, start] = r.init;
    assert.equal(sn === 0, seek);
    assert.ok(Math.abs((init / scale + start) * sampleRate - segments[sn].startTicks) < 0.001);
    assert.ok(Math.abs(r.offset * sampleRate + primingSamples) < 0.001);
    assert.ok(Math.abs(r.ranges.at(-1)[1] - end) < 1e-6);
    assert.ok((seek ? markers[0] > 50 : markers[0] === 0) && markers[1] > 50 && markers[2] >= 5);
  } finally { await page.close(); }
}

const supplied = process.argv.slice(2);
// Regular runs of 76 and 77 AAC packets round in opposite directions.
const cases = supplied.length ? supplied.map(dir => [resolve(dir)]) : [
  [null, 2925, 48000, 76, 1.61], [null, 3075, 48000, 76, 1.61],
  [null, 3300, 48000, 77, 1.63], [null, 4116, 44100, 69, 1.6],
];
const browser = await chromium.launch({ channel: 'chrome', args: ['--autoplay-policy=no-user-gesture-required'] });
try {
  for (const [dir, n, rate, packets, duration] of cases) {
    const cwd = dir ?? mkdtempSync(join(tmpdir(), 'vod-eos-long-'));
    try {
      if (!dir) {
        generate(cwd, n, rate, packets, duration);
        const { tracks: { en } } = JSON.parse(readFileSync(join(cwd, 'index.json')));
        const list = readFileSync(join(cwd, 'en.m3u8'), 'utf8');
        const spans = Array.from(list.matchAll(/#EXTINF:([\d.]+),/g), m => Number(m[1]));
        const drift = spans.slice(0, -1).reduce((a, b) => a + b, 0) - en.segments.at(-1).presentationStartTicks / rate;
        assert.equal(en.segments.at(-1).sequence, n);
        assert.equal(en.segments.at(-1).durationTicks, 1024);
        if (rate === 48000) assert.ok(n === 2925 ? Math.abs(drift) < 1e-6 : packets === 76 ? drift < -1e-6 : drift > 1e-6);
      }
      const results = await Promise.allSettled([false, true].map(seek => check(browser, cwd, seek)));
      for (const r of results) if (r.status === 'rejected') { console.error(r.reason); process.exitCode = 1; }
    } finally { if (!dir) rmSync(cwd, { recursive: true, force: true }); }
  }
} finally { await browser.close(); }
