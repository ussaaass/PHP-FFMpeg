import { execFileSync } from 'node:child_process';

export async function monitorHd(page, test) {
  const cdp = await page.context().newCDPSession(page);
  if (test === 'abr') {
    await cdp.send('Network.enable');
    const rate = async mbps => {
      await cdp.send('Network.emulateNetworkConditions', { offline: !mbps, latency: 15,
        downloadThroughput: mbps * 125000, uploadThroughput: -1 });
      console.log('Mbps', mbps);
    };
    await page.exposeFunction('rate', rate);
    await page.exposeFunction('interrupt', async () => {
      await rate(0);
      const failed = page.waitForEvent('requestfailed', { predicate: r => r.url().includes('.m4s') &&
        r.failure()?.errorText.includes('INTERNET_DISCONNECTED'), timeout: 5000 });
      await page.evaluate(() => { document.querySelector('video').currentTime = 45; });
      try { await failed; } finally { await rate(30); }
    });
  }
  const processes = await page.context().browser().newBrowserCDPSession();
  const peak = {}, first = {};
  let samples = 0, sampling = false, workerSession, workerSamples = 0;
  // Dedicated workers have their own isolate and no window.performance.memory.
  processes.on('Target.receivedMessageFromTarget', ({ sessionId, message }) => {
    if (sessionId !== workerSession) return;
    const { result } = JSON.parse(message);
    if (!result?.usedSize) return;
    workerSamples++;
    first.workerHeap ??= result.usedSize;
    peak.workerHeap = Math.max(peak.workerHeap ?? 0, result.usedSize);
    peak.workerBuffers = Math.max(peak.workerBuffers ?? 0, result.backingStorageSize);
  });
  const timer = setInterval(async () => {
    if (sampling) return;
    sampling = true;
    try {
      const { processInfo } = await processes.send('SystemInfo.getProcessInfo');
      const rssKiB = execFileSync('ps', ['-o', 'rss=', '-p', processInfo.map(p => p.id).join(',')], { encoding: 'utf8' })
        .trim().split(/\s+/).reduce((s, n) => s + Number(n), 0);
      const heap = await cdp.send('Runtime.getHeapUsage');
      const worker = page.workers().find(w => w.url().endsWith('/worker.js'));
      const stats = await page.evaluate(() => window.hdStats);
      if (!stats || !worker) return;
      if (!workerSession) {
        const { targetInfos } = await processes.send('Target.getTargets');
        const target = targetInfos.find(t => t.type === 'worker' && t.url === worker.url());
        if (target) workerSession = (await processes.send('Target.attachToTarget', { targetId: target.targetId })).sessionId;
      }
      if (workerSession) await processes.send('Target.sendMessageToTarget', { sessionId: workerSession,
        message: JSON.stringify({ id: samples + 1, method: 'Runtime.getHeapUsage' }) });
      const sample = { ...stats, rssKiB, heap: heap.usedSize, buffers: heap.backingStorageSize,
        cpuSeconds: processInfo.reduce((s, p) => s + p.cpuTime, 0) };
      for (const [k, v] of Object.entries(sample)) if (Number.isFinite(v)) {
        first[k] ??= v;
        peak[k] = Math.max(peak[k] ?? 0, v);
      }
      if (++samples % 60 === 0) console.log('HD checkpoint', sample);
    } catch (error) { if (!page.isClosed()) console.warn('Skipped resource sample', error.name); }
    finally { sampling = false; }
  }, 5000);
  return {
    check(seconds) {
      if (samples < Math.floor(seconds / 10) || workerSamples < Math.floor(seconds / 10)) {
        throw Error('Insufficient page or Worker samples');
      }
    },
    async close() {
      clearInterval(timer);
      await processes.detach();
      console.log('Chrome resource samples', { samples, workerSamples, first, peak });
    },
  };
}

// Serialized into a disposable loopback page. Never report URLs or grant contents.
export async function playHd({ rows, timing, digests, metaUrl, releaseId, revision, test, seconds, drop }) {
  const video = document.body.appendChild(document.createElement('video'));
  video.muted = true;
  video.playsInline = true;
  const heights = [], units = new Set(), roundTrips = [], starts = new Map(), waits = [], switches = [];
  const soak = test === 'soak', safari = !window.rate && !soak;
  let fatal, hls, phase = 0, manualAt, auto = false, aborts = 0, recovered = false;
  const failure = new Promise((_, reject) => { fatal = reject; });
  const Native = window.Worker;
  window.Worker = class extends Native {
    constructor(...args) {
      super(...args);
      if (args[0] === window.workerUrl) {
        const send = this.postMessage.bind(this);
        this.postMessage = (data, transfer) => {
          if (data.type === 'decrypt') starts.set(data.id, performance.now());
          send(data, transfer);
        };
        this.addEventListener('message', ({ data }) => {
          if (!starts.has(data.id)) return;
          roundTrips.push(performance.now() - starts.get(data.id));
          starts.delete(data.id);
        });
      }
    }
  };
  const plugin = window.Ump.createUmpPlugin(Hls, {
    workerUrl: window.workerUrl, keyUrl: '/key.bin', metaUrl, releaseId, revision, generation: 1,
    playlists: digests, units: rows, expiresAt: Date.now() + (seconds + 180) * 1000,
  }, { onError: () => fatal(Error('plugin failed')), prepareMedia(unit, clear, status) {
    if (status !== 206) throw Error('Expected range');
    units.add(`${unit.track}.${unit.sequence}`);
    return clear;
  } });
  try {
    if (window.rate) await window.rate(30);
    await Promise.race([plugin.ready, failure]);
    hls = new Hls({ ...window.aac(Hls, timing, plugin.config), startLevel: soak ? 0 : 3,
      maxBufferLength: 10, maxMaxBufferLength: 14, backBufferLength: 8 });
    hls.on(Hls.Events.ERROR, (_, e) => { if (e.fatal) fatal(Error(`${e.details} at ${video.currentTime}`)); });
    hls.on(Hls.Events.FRAG_LOAD_EMERGENCY_ABORTED, () => ++aborts);
    video.onwaiting = () => { if (video.currentTime > 0) waits.push(video.currentTime); };
    const schedule = [[10, 8], [22, 3], [36, 1], [58, 5], [70, 12], [82, 30], [104, 60]];
    const frame = (_, info) => {
      if (heights.at(-1) !== info.height || switches.at(-1)?.[2] !== hls.autoLevelEnabled) {
        heights.push(info.height);
        switches.push([info.height, +info.mediaTime.toFixed(2), hls.autoLevelEnabled, Math.round(hls.bandwidthEstimate / 1000)]);
      }
      video.requestVideoFrameCallback(frame);
    };
    video.requestVideoFrameCallback(frame);
    video.ontimeupdate = () => {
      const time = video.currentTime, b = video.buffered;
      window.hdStats = { time, behind: b.length ? time - b.start(0) : 0, ahead: b.length ? b.end(b.length - 1) - time : 0 };
      if (soak) return;
      if (drop) {
        if (phase === 0 && time >= 4) { phase++; window.rate(1).catch(fatal); }
        if (phase === 1 && time >= 24) { phase++; window.interrupt().then(() => { recovered = true; }, fatal); }
        return;
      }
      if (!safari && phase < schedule.length && time >= schedule[phase][0]) window.rate(schedule[phase++][1]).catch(fatal);
      if (manualAt === undefined && heights.at(-1) === 2160 && (safari ? time >= 6 : heights.includes(360))) {
        manualAt = time;
        hls.currentLevel = 2;
      } else if (!auto && time >= manualAt + 10 && heights.at(-1) === 1080) {
        hls.currentLevel = -1;
        auto = hls.autoLevelEnabled;
      }
    };
    const ended = new Promise(resolve => { video.onended = resolve; });
    hls.once(Hls.Events.MEDIA_ATTACHED, () => hls.loadSource(`${location.origin}/protected.m3u8`));
    hls.attachMedia(video);
    await Promise.race([video.play(), failure]);
    await Promise.race([ended, failure]);
    const quality = video.getVideoPlaybackQuality();
    roundTrips.sort((a, b) => a - b);
    if (!roundTrips.length || !units.has('en.0')) throw Error('Missing samples');
    return { heights: JSON.stringify(heights), switches: JSON.stringify(switches), auto, aborts, recovered, waits: waits.length, units: units.size, statuses: [206],
      dropped: quality.droppedVideoFrames, frames: quality.totalVideoFrames, end: video.currentTime,
      duration: video.duration, buffered: video.buffered.end(video.buffered.length - 1),
      workerMs: [0.5, 0.95, 0.99, 1].map(p => roundTrips[Math.ceil(p * roundTrips.length) - 1].toFixed(2)) };
  } finally { window.Worker = Native; plugin.dispose(); hls?.destroy(); video.remove(); }
}
