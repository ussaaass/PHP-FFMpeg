import assert from 'node:assert/strict';
import { makeIndex } from './ump-meta-fixtures.mjs';
import { writeDescriptor } from './ump-meta-contract.mjs';
import { readDescriptor } from './ump-meta-read.mjs';

// The long cases measure the cost of a startup prerequisite only. Never use
// synthetic ranges to access the short FFmpeg control clip.
async function firstFrame({ path, version, workerSource, expected }) {
  const video = document.body.appendChild(document.createElement('video'));
  video.muted = true;
  const start = performance.now();
  let ready = 0, download = 0;
  if (path) {
    const url = URL.createObjectURL(new Blob([workerSource], { type: 'text/javascript' }));
    const worker = new Worker(url);
    try {
      const result = new Promise((resolve, reject) => {
        worker.onmessage = e => resolve(e.data);
        worker.onerror = e => reject(Error(e.message));
      });
      const response = await fetch(path, { cache: 'no-store' });
      if (!response.ok) throw Error('descriptor HTTP error');
      const bytes = await response.arrayBuffer();
      download = performance.now() - start;
      worker.postMessage({ bytes, version }, [bytes]);
      if (await result !== expected) throw Error('unexpected mapping');
      ready = performance.now() - start;
    } finally {
      worker.terminate();
      URL.revokeObjectURL(url);
    }
  }
  const hls = new Hls({ progressive: false });
  try {
    return await new Promise((resolve, reject) => {
      video.requestVideoFrameCallback((now, frame) => resolve({ ready, download, frame: now - start, width: frame.width }));
      video.onerror = () => reject(Error(video.error.message));
      hls.on(Hls.Events.ERROR, (_, e) => { if (e.fatal) reject(Error(e.details)); });
      hls.attachMedia(video);
      hls.loadSource('/grouped/video.m3u8');
      video.play().catch(reject);
    });
  } finally { hls.destroy(); }
}

export async function measureStartup(browser, origin, files, short) {
  const workerSource = `${readDescriptor}\nself.onmessage = ({data}) => {
    const {tracks} = readDescriptor(new Uint8Array(data.bytes), data.version);
    self.postMessage([...tracks.values()].reduce((sum, t) => sum + t.ids.length, 0));
  };`;
  const inputs = [{ name: 'baseline', size: 0 }];
  for (const [name, index] of [['short', short], ['grouped', makeIndex(2250, 100)], ['separate36', makeIndex(2250, 1, 36)]]) {
    const path = `/${name}.bin`;
    const bytes = writeDescriptor(index);
    files.set(path, bytes);
    inputs.push({ name, size: bytes.length, path, version: index.versionId,
      expected: index.tracks.reduce((n, t) => n + t.segments.length + 1, 0) });
  }
  for (const [mbps, latency] of [[10, 40], [2, 100]]) {
    const samples = new Map(inputs.map(input => [input, []]));
    for (let round = 0; round < 3; round++) {
      for (const input of inputs) {
        const page = await browser.newPage();
        let timer;
        try {
          await page.goto(origin);
          const cdp = await page.context().newCDPSession(page);
          await cdp.send('Network.enable');
          const rate = mbps * 125000;
          await cdp.send('Network.emulateNetworkConditions', { offline: false, latency, downloadThroughput: rate, uploadThroughput: rate });
          let requests = 0, ranges = 0;
          page.on('response', res => {
            if (res.url().endsWith('.bin')) requests++;
            if (res.status() === 206 && res.url().endsWith('.m4s')) ranges++;
          });
          const result = await Promise.race([page.evaluate(firstFrame, { ...input, workerSource }),
            new Promise((_, reject) => { timer = setTimeout(() => reject(Error(`timeout ${input.name}`)), 20000); })]);
          assert.equal(requests, input.path ? 1 : 0);
          assert.ok(ranges >= 2 && result.width === 320 && result.frame > result.ready);
          assert.ok(result.download >= input.size / rate * 800, 'throttle missing');
          samples.get(input).push(result);
        } finally { clearTimeout(timer); await page.close(); }
      }
      inputs.push(inputs.shift());
    }
    for (const [input, rows] of samples) {
      const median = key => Math.round(rows.map(row => row[key]).sort((a, b) => a - b)[1]);
      console.log(mbps, latency, input.name, input.size, 'download/ready/frame ms', median('download'), median('ready'), median('frame'));
    }
  }
}
