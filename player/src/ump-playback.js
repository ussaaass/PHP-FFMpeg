import { PROFILE } from './ump-protection.js';
import { createUmpPlugin } from './ump-plugin.js';
import { clearVodAacConfig, vodAacConfig } from './vod-aac.js';

function validateGrant(grant, expected, origins) {
  const { profile, revision, releaseId, entryUrl, keyUrl, metaUrl, playlists, units } = grant;
  if (profile !== PROFILE || ![1, 2].includes(revision) || releaseId !== expected ||
      !Object.hasOwn(playlists, entryUrl) || !Array.isArray(units) || !units.length) {
    throw Error('Invalid playback grant');
  }
  function checkUrl(value) {
    const url = new URL(value);
    const local = url.protocol === 'http:' && ['127.0.0.1', '[::1]', 'localhost'].includes(url.hostname);
    if (url.href !== value || url.username || url.password || url.hash || !origins.has(url.origin) ||
        (url.protocol !== 'https:' && !local)) throw Error('Unapproved playback URL');
  }
  checkUrl(keyUrl);
  checkUrl(metaUrl);
  for (const url of Object.keys(playlists)) checkUrl(url);
  const seen = new Set();
  const scope = [];
  for (const unit of units) {
    if (!unit.object.startsWith(`${releaseId}/${unit.track}/`)) throw Error('Wrong release mapping');
    if (!seen.has(unit.url)) checkUrl(unit.url);
    seen.add(unit.url);
    scope.push([unit.track, unit.sequence, unit.object, unit.offset, unit.length, unit.total, unit.etag]);
  }
  // Renewal may rotate signed URLs and playlist digests, but keeps the ordered selection.
  const t = grant.timing;
  const trim = t?.tracks !== undefined ? [t.audioOnly ?? false, t.tracks.map(track => [track.sampleRate,
    track.primingSamples, track.validSamples, track.paddingSamples, track.lastSequence])] :
    t && [t.sampleRate, t.primingSamples, t.validSamples];
  return JSON.stringify([revision, trim, scope]);
}

const owners = new WeakSet();

function choices(hls) {
  return {
    levels: hls.levels.map(({ width, height, bitrate, videoCodec, audioCodec }) =>
      ({ width, height, bitrate, videoCodec, audioCodec })),
    audioTracks: hls.audioTracks.map(({ name, lang, groupId }) => ({ name, lang, groupId })),
  };
}

// Experimental. The application owns authentication and supplies a fresh grant per call.
export function createUmpPlayback(Hls, media, { workerUrl, allowedOrigins, authorize, onError }) {
  const origins = new Set(allowedOrigins);
  if (owners.has(media)) throw Error('Media element already owned');
  owners.add(media);
  let active, generation = 0, disposed = false;
  function stop(state, reason) {
    if (!state || active !== state) return;
    active = undefined;
    state.cancelSwitch?.();
    state.controller.abort(reason);
    state.plugin?.dispose();
    if (state.hls) {
      media.pause();
      state.hls.destroy();
      media.removeAttribute('src');
      media.load();
    }
  }
  async function replace(releaseId, position, previousScope, preferences = {}) {
    if (disposed) throw Error('Playback disposed');
    if (!Number.isFinite(position) || position < 0) throw RangeError('Invalid start position');
    const id = ++generation;
    stop(active, new DOMException('Playback replaced', 'AbortError'));
    if (disposed || generation !== id) throw new DOMException('Playback replaced', 'AbortError');
    const state = active = { releaseId, controller: new AbortController(), preferences };
    const { signal } = state.controller;
    const fail = error => {
      if (active !== state) return;
      stop(state, error);
      onError?.(error);
    };
    try {
      // A provider may ignore cancellation or resolve after a newer grant.
      const cancelled = new Promise((_, reject) => signal.addEventListener('abort', () => reject(signal.reason), { once: true }));
      const grant = await Promise.race([authorize({ releaseId, signal, renewal: previousScope !== undefined }), cancelled]);
      signal.throwIfAborted();
      state.scope = validateGrant(grant, releaseId, origins);
      if (previousScope !== undefined && previousScope !== state.scope) throw Error('Renewal changed media selection');
      const { entryUrl, expiresAt } = grant;
      const timing = structuredClone(grant.timing);
      const plugin = state.plugin = createUmpPlugin(Hls, { ...grant, workerUrl, generation: id }, { onError: fail });
      const custom = await plugin.ready;
      signal.throwIfAborted();
      if (Date.now() >= expiresAt) throw Error('Playback authorization expired');
      const config = timing ? (timing.tracks === undefined ? clearVodAacConfig : vodAacConfig)(Hls, timing, plugin.config) : plugin.config;
      const { level, audio } = preferences;
      const hls = state.hls = new Hls({ ...config, startPosition: position,
        ...(level && { startLevel: level.index }), ...(audio && { audioPreference: audio.value }) });
      hls.on(Hls.Events.ERROR, (_, event) => { if (event.fatal) fail(Error(event.details)); });
      hls.once(Hls.Events.MANIFEST_PARSED, (_, manifest) => {
        if (active !== state) return;
        // The active group may still be empty until the first level switch.
        const available = choices(manifest);
        if ((level && JSON.stringify(available.levels[level.index]) !== JSON.stringify(level.value)) ||
            (audio && JSON.stringify(available.audioTracks[audio.index]) !== JSON.stringify(audio.value))) {
          return fail(Error('Renewal changed manual selection'));
        }
        if (level) hls.loadLevel = level.index;
        if (audio && hls.audioTracks.length) hls.audioTrack = audio.index;
        state.parsed = true;
      });
      hls.attachMedia(media);
      signal.throwIfAborted();
      hls.loadSource(entryUrl);
      signal.throwIfAborted();
      return { releaseId, generation: id, custom };
    } catch (error) {
      fail(error);
      throw signal.reason ?? error;
    }
  }
  function select(kind, index) {
    if (!active?.parsed) throw Error('No parsed manifest');
    const { hls, preferences } = active;
    const values = choices(hls)[kind === 'level' ? 'levels' : 'audioTracks'];
    if (!Number.isInteger(index) || (index < 0 && !(kind === 'level' && index === -1)) || index >= values.length) {
      throw RangeError('Invalid rendition index');
    }
    preferences[kind] = index === -1 ? undefined : { index, value: values[index] };
    if (kind === 'audio') { hls.audioTrack = index; return; }
    const state = active;
    state.cancelSwitch?.();
    // A paused seek can display the next GOP while the old rendition is being flushed.
    // Re-seek only the latest position once its new video fragment is buffered.
    if (index >= 0 && media.paused && media.readyState >= 1) {
      let target;
      const seeking = () => { target = media.currentTime; };
      const cancel = state.cancelSwitch = () => {
        media.removeEventListener('seeking', seeking);
        media.removeEventListener('play', cancel);
        hls.off(Hls.Events.FRAG_BUFFERED, buffered);
        state.cancelSwitch = undefined;
      };
      const buffered = (_, { frag }) => {
        if (active !== state || state.cancelSwitch !== cancel || frag.type !== 'main' || frag.level !== index || !Number.isInteger(frag.sn)) return;
        if (target !== undefined && (target < frag.start || target >= frag.start + frag.duration)) return;
        cancel();
        if (media.paused && target === media.currentTime) media.currentTime = target;
      };
      media.addEventListener('seeking', seeking);
      media.addEventListener('play', cancel);
      hls.on(Hls.Events.FRAG_BUFFERED, buffered);
    }
    hls.currentLevel = index;
  }
  return {
    get selection() {
      if (!active?.parsed) return null;
      const { hls } = active;
      return { ...choices(hls), audioTrack: hls.audioTrack, manualLevel: hls.manualLevel, currentLevel: hls.currentLevel };
    },
    selectLevel(index) { select('level', index); },
    selectAudio(index) { select('audio', index); },
    replace(releaseId, position = 0) { return replace(releaseId, position); },
    async renew() {
      if (!active?.hls) throw Error('No active playback');
      const resume = !media.paused && !media.ended;
      const result = await replace(active.releaseId, media.currentTime, active.scope, active.preferences);
      if (generation !== result.generation || !active) throw new DOMException('Playback replaced', 'AbortError');
      if (resume) await media.play();
      if (generation !== result.generation || !active) throw new DOMException('Playback replaced', 'AbortError');
      return result;
    },
    revoke() {
      ++generation;
      stop(active, new DOMException('Playback revoked', 'AbortError'));
    },
    dispose() {
      if (disposed) return;
      disposed = true;
      try { stop(active, new DOMException('Playback disposed', 'AbortError')); }
      finally { owners.delete(media); }
    },
  };
}
