import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { makeTrack } from './ump-clear-fixtures.mjs';
import { exerciseIndex, master } from './ump-media-index.mjs';
import { installTiming } from './ump-aac-browser.mjs';
import { clearVodAacConfig } from '../src/vod-aac.js';

export function fixtures(root, files, centiseconds = 4236, reorder = false, mixed = false) {
  const count = centiseconds * 480;
  const tail = count - 7680;
  const frame = tail / 1920;
  const controls = [];
  const measured = ['video', 'zh', 'en', 'high', 'hevc'].map(id => {
    const audio = id === 'zh' || id === 'en';
    const size = id === 'video' ? '320x180' : '640x360';
    const rate = mixed && id === 'en' ? 44100 : 48000;
    const lead = rate === 44100 ? 256 : 0;
    const valid = centiseconds * rate / 100;
    const last = valid - rate * 0.16 + lead;
    const extra = id === 'en' ? `+eq(mod(n,${2 * rate}),${rate + rate * 0.12 + lead})+eq(n,${last + rate * 0.12})` : '';
    const source = audio ? `aevalsrc='0.9*(eq(mod(n,${2 * rate}),${rate + lead})+eq(n,${last})${extra})':s=${rate}` :
      `testsrc2=size=${size}:rate=25,drawbox=x=0:y=0:w=64:h=64:color=black:t=fill,` +
      `drawbox=x=0:y=0:w=64:h=64:color=white:t=fill:enable='between(mod(n,50),25,27)+between(n,${frame},${frame + 2})'`;
    const track = makeTrack(root, id, audio ? rate : 0, 3.2, audio, source, (valid + lead) / rate, reorder && !audio);
    if (audio) {
      const pcm = execFileSync('ffmpeg', ['-v', 'error', '-i', `${id}.m3u8`, '-f', 'f32le', 'pipe:1'],
        { cwd: root, maxBuffer: (count + 8192) * 4 });
      const samples = new Float32Array(pcm.buffer, pcm.byteOffset, pcm.length / 4);
      let peak = rate;
      for (let i = rate; i < rate + 4096; i++) if (Math.abs(samples[i]) > Math.abs(samples[peak])) peak = i;
      assert.ok(samples[peak] > 0.05);
      const delay = peak - rate;
      const control = { rate, delay, count: valid, padding: samples.length - delay - valid };
      if (controls.length && !mixed) assert.deepEqual(control, controls[0]);
      if (mixed) assert.equal(delay, 1024 + lead);
      controls.push(control);
    }
    const entries = [track.init, ...track.segments.map(s => s.data)].map((data, i) => {
      const objectId = `${id}-${Math.floor(Math.max(0, i - 1) / 2)}`;
      const url = `/grouped/${objectId}.m4s`;
      const prior = files.get(url) ?? Buffer.alloc(0);
      files.set(url, Buffer.concat([prior, data]));
      return { objectId, url, data, offset: prior.length };
    });
    return { ...track, entries };
  });
  const index = exerciseIndex('grouped', measured, files, controls, { centiseconds, presentation: true });
  files.set('/grouped/avc.m3u8', master(index, v => v.videoTrackId !== 'hevc'));
  files.set('/grouped/hevc-master.m3u8', master(index, v => v.videoTrackId === 'hevc'));
  console.log('AAC control', controls[0]);
  return { control: controls[0], index };
}

export async function play({ codec, interactive, control, mode, protectedUrl }) {
  const video = document.body.appendChild(document.createElement('video'));
  const canvas = document.createElement('canvas');
  canvas.width = canvas.height = 1;
  const pixels = canvas.getContext('2d', { willReadFrequently: true });
  const pulses = [], flashes = [], switches = [], seeks = [], trace = [], waits = [];
  let ctx;
  async function monitor() {
    ctx = new AudioContext({ sampleRate: 48000 });
    const module = URL.createObjectURL(new Blob([`registerProcessor('pulse', class extends AudioWorkletProcessor {
      process([input]) {
        const samples = input[0];
        if (samples) for (let i = 0; i < samples.length; i++) {
          if (Math.abs(samples[i]) > 0.05 && (!this.last || currentFrame + i - this.last > 2000)) {
            this.last = currentFrame + i;
            this.port.postMessage(this.last / sampleRate);
          }
        }
        return true;
      }
    })`], { type: 'text/javascript' }));
    await ctx.audioWorklet.addModule(module);
    URL.revokeObjectURL(module);
    const meter = new AudioWorkletNode(ctx, 'pulse');
    ctx.createMediaElementSource(video).connect(meter).connect(ctx.destination);
    await ctx.resume();
    meter.port.onmessage = ({ data }) => {
      const stamp = ctx.getOutputTimestamp();
      pulses.push({ output: stamp.performanceTime + (data - stamp.contextTime) * 1000,
        graph: performance.now() + (data - ctx.currentTime) * 1000, data });
    };
  }
  if (mode !== 'native') await monitor();
  const config = { progressive: false, startLevel: 0, maxBufferLength: 3, maxMaxBufferLength: 4, ...window.protectedConfig };
  let corrections = 0;
  const hls = control ? new Hls(window.clearVodAacConfig(Hls, {
    sampleRate: control.rate, primingSamples: control.delay, validSamples: control.count,
  }, config)) : new ProbeHls(config);
  if (control) hls.on(Hls.Events.BUFFER_APPENDING, (_, data) => {
    if (data.type === 'audio' && data.offset === -control.delay / control.rate) corrections++;
  });
  if (mode !== 'abr') hls.on(Hls.Events.MANIFEST_PARSED, () => { hls.currentLevel = 0; });
  hls.on(Hls.Events.AUDIO_TRACK_SWITCHED, (_, e) => switches.push(e.id));
  let white = false, step = 0, tracks;
  hls.on(Hls.Events.BUFFER_CREATED, (_, event) => { tracks = event.tracks; });
  const recoveries = [];
  let waitingSince;
  video.onwaiting = () => {
    if (video.currentTime > 0) {
      waits.push(video.currentTime);
      waitingSince ??= performance.now();
      window.onBufferWait?.(video.currentTime);
    }
  };
  video.onplaying = () => {
    if (waitingSince !== undefined) recoveries.push(performance.now() - waitingSince);
    waitingSince = undefined;
  };
  video.onseeked = () => seeks.push(video.currentTime);
  function frame(now, info) {
    pixels.drawImage(video, 16, 16, 8, 8, 0, 0, 1, 1);
    const lit = pixels.getImageData(0, 0, 1, 1).data[0] > 200;
    if (info.mediaTime >= 4.9 && info.mediaTime <= 5.2) trace.push([info.mediaTime, info.width, lit]);
    if (lit && !white) flashes.push({ time: info.mediaTime, display: info.expectedDisplayTime, width: info.width,
      clock: (video.currentTime - info.mediaTime) * 1000 + info.expectedDisplayTime - now });
    white = lit;
    if (interactive && !video.seeking) {
      const triggers = [1.5, 3.5, 7.5, 21.5, 9.5];
      if (info.mediaTime >= triggers[step]) {
        if (step === 0) hls.audioTrack = 1;
        else if (step === 1) { if (codec === 'avc') hls.nextLevel = 1; }
        else video.currentTime = [20, 8, 40][step - 2];
        step++;
      }
    }
    if (!video.ended) video.requestVideoFrameCallback(frame);
  }
  let timeout;
  try {
    await new Promise((resolve, reject) => {
      timeout = setTimeout(() => reject(Error(`timeout ${video.currentTime} step ${step}`)), 30000 + 1000 * (control ? control.count / control.rate : 42.36));
      hls.on(Hls.Events.ERROR, (_, e) => { if (e.fatal) reject(Error(e.details)); });
      video.onerror = () => reject(Error(video.error.message));
      video.onended = resolve;
      video.requestVideoFrameCallback(frame);
      hls.attachMedia(video);
      if (protectedUrl) window.rejectPlayback = reject;
      hls.loadSource(protectedUrl ?? `/grouped/${codec}.m3u8`);
      video.play().catch(reject);
    });
    const end = type => { const b = tracks[type].buffer.buffered; return b.end(b.length - 1); };
    return { flashes, pulses, switches, seeks, trace, end: video.currentTime, audio: end('audio'), video: end('video'),
      waits, recoveries, corrections, auto: hls.autoLevelEnabled, offset: tracks.audio.buffer.timestampOffset,
      latency: ctx && [ctx.baseLatency, ctx.outputLatency] };
  } finally { clearTimeout(timeout); hls.destroy(); await ctx?.close(); }
}

export async function measurePlayback(browser, origin, root, files) {
  let { control } = fixtures(root, files);
  const span = values => [Math.min(...values), Math.max(...values)].map(Math.round);
  for (const mode of ['abr', 'native', 'graph', 'long']) {
    if (mode === 'long') {
      files.clear();
      control = fixtures(root, files, 12236).control;
    }
    const page = await browser.newPage();
    try {
      await page.goto(origin);
      await page.addScriptTag({ content: `window.clearVodAacConfig = ${clearVodAacConfig};` });
      if (mode === 'abr') {
        await page.route(/\/(video|high)-1\.m4s$/, async route => {
          await new Promise(resolve => setTimeout(resolve, 5200));
          await route.continue();
        }, { times: 1 });
      }
      const r = await page.evaluate(play, { codec: 'avc', control, mode });
      const duration = control.count / control.rate;
      const times = Array.from({ length: Math.floor(duration / 2) }, (_, i) => 2 * i + 1).concat(duration - 0.16);
      const widths = [...new Set(r.flashes.map(f => f.width))];
      console.log(mode, JSON.stringify({ widths, waits: r.waits, auto: r.auto, latency: r.latency, corrections: r.corrections,
        offset: r.offset, ends: [r.end, r.audio, r.video], markers: r.flashes.length, pulses: r.pulses.length,
        clock: span(r.flashes.map(f => f.clock)) }));
      assert.ok(r.corrections > 0 && Math.abs(r.offset + control.delay / control.rate) < 1e-6);
      for (const end of [r.end, r.audio, r.video]) assert.ok(Math.abs(end - duration) < 1 / control.rate);
      assert.equal(r.flashes.length, times.length);
      assert.ok(r.flashes.every((f, i) => Math.abs(f.time - times[i]) < 0.041));
      if (mode === 'abr') {
        assert.ok(r.auto && widths.includes(320) && widths.includes(640));
        assert.ok(r.waits.some(t => Math.abs(t - 6.4) < 0.2));
      }
      if (mode === 'native') continue;
      assert.equal(r.pulses.length, times.length);
      const offsets = key => r.flashes.map((f, i) => r.pulses[i][key] - f.display);
      const output = offsets('output');
      console.log(mode, 'graph', span(offsets('graph')), 'output', span(output), 'change', span(output.map(n => n - output[0])),
        'last', Math.round(output.at(-1) - output[0]));
    } finally { await page.close(); }
  }
}

export async function measureSync(browser, origin, root, files) {
  const { control } = fixtures(root, files);
  for (const [codec, interactive] of [['avc', true], ['hevc-master', true], ['avc', false]]) {
    const page = await browser.newPage();
    try {
      await page.goto(origin);
      if (codec !== 'avc' && !await page.evaluate(() => MediaSource.isTypeSupported('video/mp4; codecs="hvc1.1.6.L93.90"'))) {
        console.log('SKIP HEVC: MSE unavailable');
        continue;
      }
      const objects = new Set();
      page.on('response', res => { if (res.status() === 206) objects.add(new URL(res.url()).pathname); });
      await page.evaluate(installTiming, control);
      const r = await page.evaluate(play, { codec, interactive });
      const times = interactive ? [1, 3, 5, 7, 21, 9, 41, 42.2] : [...Array.from({ length: 21 }, (_, i) => i * 2 + 1), 42.2];
      const primary = r.pulses.filter((p, i) => !i || p.data - r.pulses[i - 1].data > 0.3);
      const offsets = r.flashes.map((f, i) => Math.round(primary[i]?.output - f.display));
      const graph = r.flashes.map((f, i) => Math.round(primary[i]?.graph - f.display));
      console.log('trace', r.trace, 'graph', graph, 'widths', r.flashes.map(f => f.width));
      console.log(codec, interactive, 'ends', r.end, r.audio, r.video, 'switches', r.switches, 'seeks', r.seeks,
        'markers', r.flashes.map(f => f.time), 'pulses', r.pulses.length, 'offset ms', offsets, 'objects', objects.size);
      assert.equal(r.flashes.length, times.length);
      assert.ok(r.flashes.every((f, i) => Math.abs(f.time - times[i]) < 0.041));
      for (const end of [r.end, r.audio, r.video]) assert.ok(Math.abs(end - 42.36) < 1 / 48000);
      assert.equal(primary.length, times.length);
      assert.ok(graph.every(n => Math.abs(n) <= 40));
      assert.ok(offsets.every(n => Math.abs(n - offsets[0]) <= 40));
      if (interactive) {
        assert.ok(r.switches.includes(1));
        for (const t of [20, 8, 40]) assert.ok(r.seeks.some(s => Math.abs(s - t) < 0.3));
        if (codec === 'avc') assert.ok(r.flashes[0].width === 320 && r.flashes.slice(3).every(f => f.width === 640));
        assert.equal(r.pulses.length, 2 * times.length - 1);
        for (const [i, pulse] of primary.entries()) {
          if (i) assert.ok(Math.abs(r.pulses[2 * i].data - pulse.data - 0.12) < 0.001);
        }
        for (const group of [3, 1, 6]) {
          for (const id of ['en', codec === 'avc' ? 'high' : 'hevc']) {
            assert.ok(objects.has(`/grouped/${id}-${group}.m4s`), `${id} group ${group}`);
          }
        }
      } else {
        assert.equal(r.pulses.length, times.length);
        assert.ok(Math.abs(offsets.at(-1) - offsets[0]) <= 40);
      }
    } finally { await page.close(); }
  }
}
