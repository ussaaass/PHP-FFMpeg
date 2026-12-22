import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { grantFor } from './ump-grants.mjs';

async function setup(grants) {
  const { createUmpPlayback } = await import('/pkg/experimental.js');
  const video = document.body.appendChild(document.createElement('video'));
  video.muted = true;
  const errors = window.errors = [];
  let epoch = 0;
  const player = window.player = createUmpPlayback(Hls, video, {
    allowedOrigins: [location.origin], onError: e => errors.push(e.message),
    authorize: () => ({ ...grants[epoch++], expiresAt: Date.now() + (epoch <= 3 ? 1000 : 120000) }),
  });
  window.frame = target => new Promise((resolve, reject) => {
    const timeout = setTimeout(() => reject(Error(`Frame timeout at ${target}: ${video.currentTime} ${errors}`)), 10000);
    function next(_, data) {
      if (Math.abs(data.mediaTime - target) > 0.4 || video.seeking) return video.requestVideoFrameCallback(next);
      clearTimeout(timeout);
      resolve(data.mediaTime);
    }
    video.requestVideoFrameCallback(next);
  });
}

export async function checkStress(browser, origin, root, files) {
  execFileSync('ffmpeg', ['-v', 'error', '-f', 'lavfi', '-i',
    'color=size=640x360:rate=25,drawbox=x=10:y=10:w=100:h=100:color=white:t=fill:enable=lt(mod(t\\,2)\\,1)',
    '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000', '-f', 'lavfi', '-i', 'sine=frequency=880:sample_rate=44100',
    '-map', '0:v', '-map', '1:a', '-map', '2:a', '-t', '302.36', '-c:v', 'libx264', '-threads', '2', '-c:a', 'aac', 'source.mp4'], { cwd: root });
  const script = fileURLToPath(new URL('./vod-transcode.php', import.meta.url));
  const release = JSON.parse(execFileSync('php', [script, 'lab'], { cwd: root, maxBuffer: 128 * 1024 ** 2 }));
  for (const [id, bytes] of Object.entries(release.objects)) files.set(`/object/${id}`, Buffer.from(bytes, 'base64'));
  const grants = [1, 2, 3, 4, 5, 6].map(i => ({ ...grantFor(origin, files, release, i), timing: release.timing }));
  const page = await browser.newPage();
  const requests = [];
  page.on('request', req => requests.push(req.url()));
  try {
    await page.goto(origin);
    await page.evaluate(setup, grants);
    for (const [i, url] of [grants[0].keyUrl, grants[1].metaUrl, grants[2].entryUrl].entries()) {
      let unblock;
      const blocked = new Promise(resolve => { unblock = resolve; });
      await page.route(url, async route => { await blocked; await route.continue().catch(() => {}); });
      try {
        const pending = page.waitForRequest(url, { timeout: 5000 });
        await page.evaluate(() => { window.attempt = player.replace('release').catch(e => e.message); });
        await pending;
        await page.waitForFunction(n => errors.length === n, i + 1, { timeout: 5000 });
        assert.equal(await page.evaluate(() => errors.at(-1)), 'Playback authorization expired');
        assert.ok(await page.evaluate(() => !player.selection && !document.querySelector('video').hasAttribute('src')));
      } finally { unblock(); }
    }
    await page.evaluate(async () => {
      await player.replace('release');
      await document.querySelector('video').play();
    });
    const cdp = await page.context().newCDPSession(page);
    await cdp.send('Network.enable');
    const network = (offline, latency, mbps) => cdp.send('Network.emulateNetworkConditions', {
      offline, latency, downloadThroughput: mbps * 125000, uploadThroughput: -1,
    });
    await network(true, 0, 0);
    const failed = page.waitForEvent('requestfailed', { predicate: r => r.url().includes('/object/') &&
      r.failure()?.errorText.includes('INTERNET_DISCONNECTED'), timeout: 5000 });
    await page.evaluate(() => { document.querySelector('video').currentTime = 285; });
    await failed;
    await network(false, 30, 5);
    const recovered = await page.evaluate(() => window.frame(285));
    const frames = [];
    let seed = 77;
    for (let i = 0; i < 20; i++) {
      seed = (seed * 16807) % 2147483647;
      const target = 1 + seed % 298;
      await network(false, seed % 90, i % 2 ? 1 : 6);
      frames.push(await page.evaluate(({ target, i }) => {
        const video = document.querySelector('video');
        player.selectAudio(i % 2);
        player.selectAudio(1 - i % 2);
        player.selectLevel(i % 2);
        video.currentTime = target;
        return window.frame(target).then(time => {
          if (player.selection.audioTrack !== 1 - i % 2 || player.selection.manualLevel !== i % 2) throw Error('Selection mismatch');
          return time;
        });
      }, { target, i }));
    }
    await network(false, 0, 6);
    const burst = await page.evaluate(async () => {
      const video = document.querySelector('video');
      let seed = 20261222, maxError = 0, maxBurstMs = 0;
      for (let round = 0; round < 10; ++round) {
        const start = performance.now();
        let target;
        for (let i = 0; i < 10; ++i) {
          seed = seed * 16807 % 2147483647;
          target = 1 + seed % 298;
          if (i === 4) player.selectAudio(round % 2);
          if (i === 7) player.selectLevel(round % 2);
          video.currentTime = target;
          if (i < 9) await new Promise(resolve => setTimeout(resolve, 25));
        }
        maxBurstMs = Math.max(maxBurstMs, performance.now() - start);
        const frame = await window.frame(target);
        maxError = Math.max(maxError, Math.abs(frame - target));
        if (player.selection.audioTrack !== round % 2 || player.selection.manualLevel !== round % 2 ||
            video.videoHeight !== player.selection.levels[round % 2].height) throw Error('Burst selection mismatch');
      }
      return { maxError, maxBurstMs };
    });
    console.log('Ten bursts of ten seeks', burst);
    assert.ok(burst.maxError <= 0.12 && burst.maxBurstMs < 1000);
    let releaseResponse;
    const hold = new Promise(resolve => { releaseResponse = resolve; });
    await page.route(grants[4].metaUrl, async route => { await hold; await route.continue().catch(() => {}); });
    try {
      const pending = page.waitForRequest(grants[4].metaUrl, { timeout: 5000 });
      await page.evaluate(() => { window.renewal = player.renew().then(() => 'unexpected', e => e.name); });
      await pending;
      await page.evaluate(() => player.revoke());
      assert.equal(await page.evaluate(() => window.renewal), 'AbortError');
      await page.evaluate(() => player.replace('release', 60));
    } finally { releaseResponse(); }
    await page.evaluate(async () => { await document.querySelector('video').play(); await window.frame(60); });
    assert.ok(!requests.includes(grants[4].entryUrl));
    await page.evaluate(() => player.dispose());
    const objects = new Set(requests.filter(u => u.includes('/object/')));
    assert.ok(objects.size > 20);
    for (const grant of grants.slice(0, 3)) assert.ok(!grant.units.some(unit => objects.has(unit.url)));
    assert.equal(await page.evaluate(() => errors.length), 3);
    assert.equal(requests.filter(u => u === grants[3].keyUrl).length, 1);
    assert.equal(requests.filter(u => u === grants[3].metaUrl).length, 1);
    console.log('Expired at key, descriptor and master; offline recovery and seeks', { recovered, frames, objects: objects.size });
  } finally { await page.close(); }
}
