import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';

// Test the built entry point with real MSE. No tracker hooks or manual EOS.
async function play({ timing, mixed, missing }) {
  const { vodAacConfig } = await import('/player.js');
  const video = document.body.appendChild(document.createElement('video'));
  const ctx = new AudioContext({ sampleRate: 48000 });
  const blocks = [], frames = [], eos = [], errors = [];
  const processor = `registerProcessor('tone', class extends AudioWorkletProcessor {
    process([input]) {
      const x = input[0];
      if (x) {
        let count = 0, power = 0;
        for (let i = 0; i < x.length; i++) {
          power += x[i] * x[i];
          if (i && x[i-1] < 0 && x[i] >= 0) count++;
        }
        if (power > 0.01) this.port.postMessage([currentFrame, count, power]);
      }
      return true;
    }
  })`;
  await ctx.audioWorklet.addModule(URL.createObjectURL(new Blob([processor], { type: 'text/javascript' })));
  const tap = new AudioWorkletNode(ctx, 'tone');
  tap.port.onmessage = e => blocks.push(e.data);
  ctx.createMediaElementSource(video).connect(tap).connect(ctx.destination);
  await ctx.resume();
  const canvas = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
  function frame(_, meta) {
    canvas.drawImage(video, 0, 0, 1, 1);
    frames.push([Math.round(meta.mediaTime * 25), canvas.getImageData(0, 0, 1, 1).data[0]]);
    video.requestVideoFrameCallback(frame);
  }
  if (!timing.audioOnly) video.requestVideoFrameCallback(frame);
  const hls = new Hls(vodAacConfig(Hls, timing, { maxBufferLength: 4, maxMaxBufferLength: 5 }));
  hls.on(Hls.Events.BUFFER_EOS, (_, data) => eos.push(data.type));
  hls.on(Hls.Events.ERROR, (_, data) => errors.push(data.details));
  if (mixed) video.ontimeupdate = () => {
    if (video.currentTime > 2) { video.ontimeupdate = null; hls.audioTrack = 1; }
  };
  const outcome = new Promise(resolve => {
    video.onended = () => resolve('ended');
    video.onerror = () => resolve('error');
    setTimeout(() => resolve('timeout'), missing ? 21000 : 35000);
  });
  hls.attachMedia(video);
  hls.loadSource('/master.m3u8');
  video.play().catch(e => errors.push(e.message));
  const status = await outcome;
  await ctx.close();
  // 3 kHz gives eight cycles per 128 samples; crossings at block boundaries may be missed.
  let run = 0, tailBlocks = 0, previous = -1;
  for (const [frame, cycles, power] of blocks.slice(-10)) {
    const tone = cycles >= 7 && cycles <= 9 && power > 10;
    run = tone ? (frame === previous + 128 ? run + 1 : 1) : 0;
    tailBlocks = Math.max(tailBlocks, run);
    previous = frame;
  }
  const result = { status, ended: video.ended, time: video.currentTime, eos, errors,
    track: hls.audioTrack, frames: frames.slice(-2), tailBlocks };
  hls.destroy();
  return result;
}

const cwd = mkdtempSync(join(tmpdir(), 'vod-eos-'));
let browser;
try {
  // The last two frames are gray and white. Only the last AAC frame carries 3 kHz.
  const tone = hz => `aevalsrc='if(gte(n,766976),0.7*sin(2*PI*3000*t),0.15*sin(2*PI*${hz}*t))':s=48000:d=16`;
  execFileSync('ffmpeg', ['-v', 'error', '-f', 'lavfi', '-i',
    "color=black:s=320x180:r=25:d=16,drawbox=color=gray:t=fill:enable='eq(n,398)',drawbox=color=white:t=fill:enable='eq(n,399)'",
    '-f', 'lavfi', '-i', tone(440), '-f', 'lavfi', '-i', tone(880), '-map', '0:v', '-map', '1:a', '-map', '2:a',
    '-c:v', 'libx264', '-c:a', 'aac', '-b:a', '128k', 'input.mp4'], { cwd });
  execFileSync('php', [fileURLToPath(new URL('./vod-eos.php', import.meta.url))], { cwd });
  browser = await chromium.launch({ channel: 'chrome', args: ['--autoplay-policy=no-user-gesture-required'] });
  console.log('Chrome', browser.version());
  const tests = process.argv.slice(2);
  const results = await Promise.allSettled((tests.length ? tests : ['single', 'copy', 'mixed', 'audio', 'video', 'missing']).map(async name => {
    const missing = name === 'missing', mixed = name === 'mixed';
    const dir = join(cwd, missing ? 'single' : name);
    const [timing, tails] = JSON.parse(readFileSync(join(dir, 'timing.json')));
    if (mixed) assert.ok(tails.ja > 0 && tails.ja < 0.004);
    if (name === 'video') assert.equal(tails.lo, 0.04);
    else assert.equal(tails.en, 1024 / 48000);
    const tail = readFileSync(join(dir, 'en.m3u8'), 'utf8').trim().split('\n').at(-2);
    const page = await browser.newPage();
    try {
      await page.route('**/*', route => {
        const path = new URL(route.request().url()).pathname.slice(1);
        if (!path) return route.fulfill({ contentType: 'text/html', body: '<body><script src="/hls.js"></script>' });
        if (path === 'player.js' || path === 'hls.js') {
          const lib = path === 'player.js' ? '../dist/index.js' : '../node_modules/hls.js/dist/hls.min.js';
          return route.fulfill({ contentType: 'text/javascript', body: readFileSync(new URL(lib, import.meta.url)) });
        }
        if ((missing && path === tail) || !/^(?:[a-z]+\.m3u8|[a-f0-9]{64}\.mp4)$/.test(path)) return route.fulfill({ status: 404 });
        return route.fulfill({ path: join(dir, path) });
      });
      await page.goto('http://127.0.0.1/');
      const r = await page.evaluate(play, { timing, mixed, missing });
      console.log(name, JSON.stringify(r));
      if (missing) {
        assert.ok(r.errors.includes('fragLoadError') && !r.ended && !r.eos.includes('audio') && r.time < 16);
        return;
      }
      assert.ok(r.status === 'ended' && r.ended && Math.abs(r.time - 16) < 0.001);
      assert.ok(r.tailBlocks >= 5, 'missing 3 kHz tail');
      if (mixed) assert.equal(r.track, 1);
      if (timing.audioOnly) assert.ok(r.eos.includes(null)); // all active buffers, here only audio
      else {
        assert.ok(r.eos.includes('video') && r.eos.includes('audio'));
        assert.deepEqual(r.frames.map(f => f[0]), [398, 399]);
        assert.ok(r.frames[0][1] > 90 && r.frames[0][1] < 170 && r.frames[1][1] > 220);
      }
    } finally { await page.close(); }
  }));
  for (const result of results) if (result.status === 'rejected') { console.error(result.reason); process.exitCode = 1; }
} finally {
  await browser?.close();
  rmSync(cwd, { recursive: true, force: true });
}
