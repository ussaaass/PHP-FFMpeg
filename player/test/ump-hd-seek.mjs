import assert from 'node:assert/strict';

export function seekTargets(index, height, cs) {
  const { video, low, en } = index.tracks;
  const seconds = cs / 100;
  const targets = [];
  function add(time, track = 'video') {
    const at = t => t.segments.find(s => time * t.timescale >= s.presentationStartTicks &&
      time * t.timescale < s.presentationStartTicks + s.durationTicks).sequence;
    targets.push({ time, track, height: track === 'video' ? height : 360,
      sequence: at(track === 'video' ? video : low), audio: at(en) });
  }
  add(0.4);
  const step = 2 ** 32;
  const total = index.objects[video.init.objectId];
  if (cs === 720236) assert.ok(total > (height === 2160 ? 3 : 1) * step);
  for (let boundary = step; boundary < total; boundary += step) {
    const part = video.segments.find(s => s.offsetBytes < boundary && s.offsetBytes + s.lengthBytes > boundary);
    assert.ok(part);
    add((part.presentationStartTicks + part.durationTicks / 2) / video.timescale);
    targets.at(-1).boundary = boundary;
    console.log('Browser boundary target', { boundary, sequence: part.sequence, offset: part.offsetBytes, time: targets.at(-1).time });
  }
  let seed = 20261222;
  for (let i = 0; i < 6; ++i) {
    seed = (Math.imul(seed, 1664525) + 1013904223) >>> 0;
    add(1 + (seconds - 3) * seed / step, i % 2 ? 'video' : 'low');
  }
  add(seconds - 0.8);
  return targets;
}

// Serialized into the loopback page. Only return numeric measurements and track names.
export async function seekHd({ rows, timing, targets, digests, metaUrl, releaseId, revision, profile }) {
  const video = document.createElement('video');
  video.muted = true;
  document.body.append(video);
  const delivered = new Set(), statuses = new Set(), crossings = [];
  let fail, timer, hls, player, frames = 0, maxError = 0, last = 0;
  const failure = new Promise((_, reject) => { fail = reject; });
  const plugin = window.Ump.createUmpPlugin(Hls, {
    workerUrl: window.workerUrl, keyUrl: '/key.bin', metaUrl, releaseId, revision, generation: 1,
    playlists: digests, units: rows, expiresAt: Date.now() + 210000,
  }, {
    onError: () => fail(Error(`plugin failure at ${frames}`)),
    prepareMedia(unit, clear, status) {
      if (status !== 206) throw Error('Expected range');
      statuses.add(status);
      delivered.add(`${unit.track}.${unit.sequence}`);
      return clear;
    },
  });
  async function bounded(action) {
    try {
      return await Promise.race([action, failure, new Promise((_, reject) => {
        timer = setTimeout(() => reject(Error(`timeout at ${frames} time ${video.currentTime} height ${video.videoHeight} frame ${last} units ${[...delivered].slice(-8).join(' ')}`)), 15000);
      })]);
    } finally { clearTimeout(timer); }
  }
  try {
    await bounded(plugin.ready);
    hls = new Hls({ ...window.aac(Hls, timing, plugin.config), startLevel: 1, maxBufferLength: 6,
      maxMaxBufferLength: 10, backBufferLength: 3 });
    hls.on(Hls.Events.ERROR, (_, e) => { if (e.fatal) fail(Error(`${e.details} at ${frames}`)); });
    const loaded = new Promise(resolve => hls.once(Hls.Events.MANIFEST_PARSED, resolve));
    hls.once(Hls.Events.MEDIA_ATTACHED, () => hls.loadSource(`${location.origin}/protected.m3u8`));
    hls.attachMedia(video);
    await bounded(loaded);
    if (hls.levels.length !== 2) throw Error('Missing rendition');
    for (const target of targets) {
      const level = hls.levels.findIndex(l => l.height === target.height);
      if (level < 0) throw Error('Wrong resolution');
      video.pause();
      if (hls.manualLevel !== level) {
        await bounded(new Promise(resolve => {
          const ready = (_, { frag }) => {
            if (frag.type !== 'main' || frag.level !== level || !Number.isInteger(frag.sn)) return;
            hls.off(Hls.Events.FRAG_BUFFERED, ready);
            resolve();
          };
          hls.on(Hls.Events.FRAG_BUFFERED, ready);
          hls.currentLevel = level;
        }));
      }
      if (!frames) { await bounded(video.play()); video.pause(); }
      await bounded(new Promise(resolve => {
        const check = (_, frame) => {
          last = frame.mediaTime;
          const delta = Math.abs(frame.mediaTime - target.time);
          if (frame.height === target.height && delta <= 0.12 &&
              delivered.has(`${target.track}.${target.sequence}`) && delivered.has(`en.${target.audio}`)) {
            maxError = Math.max(maxError, delta);
            if (target.boundary) crossings.push([target.boundary, target.sequence, frame.mediaTime]);
            frames++;
            resolve();
          } else video.requestVideoFrameCallback(check);
        };
        video.requestVideoFrameCallback(check);
        video.currentTime = target.time;
      }));
      await bounded(video.play());
      await bounded(new Promise(resolve => {
        const next = (_, frame) => {
          if (frame.mediaTime >= target.time + 0.2 && frame.height === target.height && !video.seeking) resolve();
          else video.requestVideoFrameCallback(next);
        };
        video.requestVideoFrameCallback(next);
      }));
    }
    if (!video.ended) await bounded(new Promise(resolve => { video.onended = resolve; }));
    const sample = { frames, maxError, statuses: [...statuses], crossings: JSON.stringify(crossings), unique: delivered.size, end: video.currentTime,
      duration: video.duration, buffered: video.buffered.end(video.buffered.length - 1) };
    plugin.dispose(); hls.destroy(); hls = null;

    // Exercise the public controller independently of the raw plugin above.
    let issued = 0, controllerError = 0;
    const buffered = new Set();
    class ObservedHls extends Hls {
      constructor(config) {
        super(config);
        const epoch = issued;
        this.on(Hls.Events.FRAG_BUFFERED, (_, { frag }) => {
          if (frag.type === 'main') buffered.add(`${epoch}.${frag.level}.${frag.sn}`);
        });
      }
    }
    player = window.Playback.createUmpPlayback(ObservedHls, video, {
      workerUrl: window.workerUrl, allowedOrigins: [location.origin, new URL(metaUrl).origin, new URL(rows[0].url).origin],
      onError: () => fail(Error(`controller failure ${issued}`)),
      authorize: ({ renewal }) => {
        if (renewal !== Boolean(issued)) throw Error('Wrong authorization state');
        return { profile, releaseId, revision, timing, units: rows, playlists: digests, metaUrl,
          entryUrl: `${location.origin}/protected.m3u8`, keyUrl: `${location.origin}/key.bin?epoch=${++issued}`,
          expiresAt: Date.now() + 210000 };
      },
    });
    await bounded(player.replace(releaseId));
    await bounded(video.play());
    const boundaries = targets.filter(t => t.boundary);
    for (const target of targets) {
      video.pause();
      const level = player.selection.levels.findIndex(l => l.height === target.height);
      const present = () => bounded(new Promise(resolve => {
        const check = (_, frame) => {
          last = frame.mediaTime;
          const delta = Math.abs(last - target.time);
          if (frame.height === target.height && delta <= 0.12 && buffered.has(`${issued}.${level}.${target.sequence}`)) {
            controllerError = Math.max(controllerError, delta);
            resolve();
          } else video.requestVideoFrameCallback(check);
        };
        video.requestVideoFrameCallback(check);
      }));
      if (player.selection.manualLevel !== level) player.selectLevel(level);
      video.currentTime = target.time;
      await present();
      if (target.boundary || (!boundaries.length && target === targets[1])) {
        const result = await bounded(player.renew());
        await present();
        if (result.generation !== issued || !video.paused || player.selection.manualLevel !== level) throw Error('Renewal drift');
      }
    }
    return { ...sample, renewals: issued - 1, controllerError };
  } finally { player?.dispose(); plugin.dispose(); hls?.destroy(); video.remove(); }
}
