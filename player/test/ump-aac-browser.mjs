import assert from 'node:assert/strict';

// Install only in an isolated test page, before BufferController captures offsets.
export function installTiming({ rate, count, delay }) {
  window.ProbeHls = class extends Hls {
    constructor(config) {
      super(config);
      this.on(Hls.Events.BUFFER_CREATED, (_, { tracks }) => {
        tracks.audio.buffer.timestampOffset = -delay / rate;
        tracks.audio.buffer.appendWindowEnd = count / rate;
      });
    }

    trigger(event, data) {
      if (event === Hls.Events.BUFFER_APPENDING && data.type === 'audio' && Number.isFinite(data.offset)) {
        data = { ...data, offset: data.offset - delay / rate };
      }
      return super.trigger(event, data);
    }
  };
}

async function play({ rate, count, delay, path, trim }) {
  const audio = document.body.appendChild(new Audio());
  const ctx = new AudioContext({ sampleRate: rate });
  // Only relative positions are observable: the audio clock starts before playback.
  const code = `registerProcessor('peaks', class extends AudioWorkletProcessor {
    constructor() {
      super();
      this.port.onmessage = () => { this.drain = currentFrame + sampleRate / 5; };
    }
    process([input]) {
      const channel = input[0];
      if (channel) for (let i = 0; i < channel.length; i++) {
        const amplitude = Math.abs(channel[i]);
        if (amplitude > 0.05) this.port.postMessage({ frame: currentFrame + i, amplitude });
      }
      if (currentFrame >= this.drain) { this.port.postMessage('done'); return false; }
      return true;
    }
  });`;
  const module = URL.createObjectURL(new Blob([code], { type: 'text/javascript' }));
  await ctx.audioWorklet.addModule(module);
  URL.revokeObjectURL(module);
  const meter = new AudioWorkletNode(ctx, 'peaks');
  const peaks = [];
  const drained = Promise.withResolvers();
  meter.port.onmessage = ({ data }) => {
    if (data === 'done') return drained.resolve();
    const prior = peaks.at(-1);
    if (!prior || data.frame - prior.frame > 2048) peaks.push(data);
    else if (data.amplitude > prior.amplitude) peaks[peaks.length - 1] = data;
  };
  ctx.createMediaElementSource(audio).connect(meter).connect(ctx.destination);
  await ctx.resume();
  const hls = new (window.ProbeHls ?? Hls)({ progressive: false, startPosition: trim === 'seek' ? delay / rate : 0 });
  let buffer;
  try {
    await new Promise((resolve, reject) => {
      const timeout = setTimeout(() => reject(Error(`playback timeout at ${audio.currentTime}`)), 20000);
      audio.onended = () => { clearTimeout(timeout); resolve(); };
      audio.onerror = () => reject(Error(audio.error.message));
      hls.on(Hls.Events.ERROR, (_, e) => { if (e.fatal) reject(Error(e.details)); });
      hls.on(Hls.Events.BUFFER_CREATED, (_, { tracks }) => {
        buffer = tracks.audio.buffer;
        if (trim !== 'raw' && trim !== 'append') {
          const keep = ['both', 'head'].includes(trim) ? 0 : delay;
          buffer.timestampOffset = (keep - delay) / rate;
          if (trim !== 'head') buffer.appendWindowEnd = (count + keep) / rate;
        }
      });
      hls.attachMedia(audio);
      hls.loadSource(path);
      audio.play().catch(reject);
    });
    meter.port.postMessage('drain');
    const timeout = setTimeout(() => drained.reject(Error('meter timeout')), 3000);
    await drained.promise.finally(() => clearTimeout(timeout));
    await ctx.close();
    return { rate: ctx.sampleRate, trim, duration: audio.duration, end: audio.currentTime,
      start: buffer.buffered.start(0), buffered: buffer.buffered.end(buffer.buffered.length - 1),
      offset: buffer.timestampOffset, spacing: peaks.slice(1).map((p, i) => p.frame - peaks[i].frame) };
  } finally {
    hls.destroy();
    if (ctx.state !== 'closed') await ctx.close();
  }
}

// Whole-file reference only. This cannot establish streaming or seek behavior.
async function offline({ url, rate, delay, count, positions }) {
  const ctx = new OfflineAudioContext(1, count, rate);
  const source = ctx.createBufferSource();
  source.buffer = await ctx.decodeAudioData(await (await fetch(url)).arrayBuffer());
  source.connect(ctx.destination);
  source.start(0, delay / rate);
  const pcm = (await ctx.startRendering()).getChannelData(0);
  const peaks = positions.map(position => {
    let best = position;
    for (let i = Math.max(0, position - 2048); i < Math.min(count, position + 2048); i++) {
      if (Math.abs(pcm[i]) > Math.abs(pcm[best])) best = i;
    }
    return Math.abs(pcm[best]) > 0.1 ? best : null;
  });
  return { decoded: source.buffer.length, rendered: pcm.length, peaks };
}

export async function measurePresentation(browser, origin, pulses) {
  const modes = ['raw', 'both', 'seek', 'tail', 'head', 'append'];
  const results = await Promise.all(pulses.flatMap(sample => modes.map(async trim => {
    const page = await browser.newPage();
    try {
      await page.goto(origin);
      if (trim === 'append') await page.evaluate(installTiming, sample);
      if (trim === 'raw') {
        const reference = await page.evaluate(offline, sample);
        console.log('AAC offline', sample.rate, reference);
        assert.deepEqual(reference, { decoded: sample.count + sample.delay, rendered: sample.count, peaks: sample.positions });
      }
      const result = await page.evaluate(play, { ...sample, trim });
      return { sample, result };
    } finally { await page.close(); }
  })));
  for (const { sample, result } of results) {
    assert.equal(result.rate, sample.rate);
    assert.ok(Math.abs(result.start * sample.rate) <= 1);
    const times = [result.duration, result.end, result.buffered];
    const matches = count => times.every(t => Math.abs(t * sample.rate - count) <= 1);
    const intact = result.spacing.length === 2 && result.spacing.every((d, i) => d === sample.spacing[i]);
    assert.ok(times.every(t => Number.isFinite(t) && Math.abs(t - sample.count / sample.rate) < 0.1));
    assert.ok(result.spacing.length >= 1, 'missing reference pulses');
    if (result.trim === 'raw' || result.trim === 'tail') {
      assert.deepEqual(result.spacing, sample.spacing);
      assert.ok(matches(result.trim === 'raw' ? sample.samples : sample.count + sample.delay));
      continue;
    }
    const pass = matches(sample.count) && intact;
    console.log(pass ? 'MATCH' : 'REJECT', result.rate, result.trim, times, 'offset', result.offset,
      'intervals', result.spacing, 'expected', sample.spacing);
    if (result.trim === 'append') {
      assert.ok(pass, `Per-append timing failed at ${sample.rate} Hz`);
      assert.ok(Math.abs(result.offset * sample.rate + sample.delay) <= 1);
    }
  }
}
