import Hls from './hls.mjs';
import { attachSubtitles, vodAacConfig } from './player.js';

const video = document.querySelector('video');
const [start, audio, quality, captions, status, picture, problem] =
  ['start', 'audio', 'quality', 'captions', 'status', 'picture', 'problem'].map(id => document.getElementById(id));
const preferred = new URLSearchParams(location.search).get('lang')?.toLowerCase();
let current;

function choose(tracks, lang) {
  const selected = tracks.find(t => t.lang.toLowerCase() === lang) ?? tracks.find(t => t.default) ?? tracks[0];
  if (!selected) throw new Error('No authorized audio');
  return selected;
}

function close() {
  const old = current;
  current = undefined;
  old?.dispose();
  audio.disabled = quality.disabled = captions.disabled = true;
  picture.textContent = '';
}

// One owner per source. No recovery handler is allowed to invoke play().
function open() {
  close();
  const owner = new AbortController();
  const { signal } = owner;
  let hls, subs, frame, timer, errors = 0, intent = false, revision = 0;
  current = { dispose() {
    owner.abort();
    clearTimeout(timer);
    if (frame !== undefined) video.cancelVideoFrameCallback(frame);
    subs?.dispose();
    video.pause();
    hls?.stopLoad();
    hls?.destroy();
  }};
  function fail(message) {
    if (signal.aborted) return;
    close();
    problem.textContent = message;
    status.textContent = 'Stopped';
    start.textContent = 'Retry';
    start.disabled = false;
  }
  function watch() {
    clearTimeout(timer);
    if (intent) timer = setTimeout(() => fail('Playback made no progress'), 30000);
  }
  function play() {
    const token = ++revision;
    intent = true;
    watch();
    video.play().catch(error => {
      if (token === revision && intent && error.name !== 'AbortError') fail(error.message);
    });
  }
  problem.textContent = '';
  status.textContent = 'Loading';
  start.disabled = true;
  try {
    const selected = choose(media.audio, preferred);
    if (media.audio.length !== media.timing.tracks.length) throw new Error('AAC track mismatch');
    hls = new Hls(vodAacConfig(Hls, media.timing, {
      autoStartLoad: false, startLevel: 0, maxBufferLength: 4, maxMaxBufferLength: 5,
      audioPreference: { lang: selected.lang, name: selected.name },
    }));
    subs = attachSubtitles(video, media.subtitles, async (_, cancel) => {
      const response = await fetch('captions.vtt', { signal: AbortSignal.any([cancel, AbortSignal.timeout(10000)]) });
      if (!response.ok) throw new Error('Caption request failed');
      return response.text();
    });
    captions.replaceChildren(new Option('Off', ''), ...media.subtitles.map(t => new Option(t.label, t.id)));
    captions.disabled = !media.subtitles.length;
    captions.onchange = () => subs.select(captions.value || null).catch(error => {
      if (!signal.aborted) { captions.value = ''; problem.textContent = error.message; }
    });
    let requested = -1, sent, shown;
    const label = i => i === -1 ? 'Auto' : i == null ? 'Unknown' : `${hls.levels[i].height}p (${i + 1})`;
    function report() {
      const pending = requested !== -1 && shown !== requested;
      picture.textContent = `Selected: ${label(requested)} | Mode: ${hls.autoLevelEnabled ? 'Auto' : 'Manual'} | Last request: ${label(sent)} | Presented: ${label(shown)}${pending ? ' | Switching' : ''}`;
    }
    function present(_, { width, height }) {
      if (signal.aborted) return;
      const matches = hls.levels.filter(l => l.width === width && l.height === height);
      const actual = matches.length === 1 ? hls.levels.indexOf(matches[0]) : undefined;
      if (actual !== shown) { shown = actual; report(); }
      frame = video.requestVideoFrameCallback(present);
    }
    hls.on(Hls.Events.FRAG_LOADING, (_, { frag }) => {
      if (frag.type === 'main' && Number.isInteger(frag.sn)) { sent = frag.level; report(); }
    });
    hls.on(Hls.Events.MANIFEST_PARSED, () => {
      const tracks = hls.allAudioTracks;
      if (tracks.length !== media.audio.length || media.audio.some((t, i) => {
        const entry = tracks[i];
        return entry.lang !== t.lang || entry.name !== t.name || entry.default !== t.default ||
          entry.url !== new URL(`${t.id}.m3u8`, location.href).href;
      })) return fail('Manifest does not match authorized tracks');
      audio.replaceChildren(...tracks.map((t, i) => new Option(t.name, i)));
      audio.value = media.audio.indexOf(selected);
      audio.onchange = () => { hls.audioTrack = Number(audio.value); };
      quality.replaceChildren(new Option('Auto', -1), ...hls.levels.map((_, i) => new Option(label(i), i)));
      quality.onchange = () => {
        requested = Number(quality.value);
        hls.nextLevel = requested;
        report();
      };
      audio.disabled = quality.disabled = false;
      report();
      frame = video.requestVideoFrameCallback(present);
      hls.startLoad();
    });
    hls.on(Hls.Events.ERROR, (_, error) => {
      const message = `${error.type}: ${error.details}`;
      const networkFailure = error.type === Hls.ErrorTypes.NETWORK_ERROR && error.details !== 'aborted';
      if (error.fatal || (networkFailure && ++errors >= 4)) return fail(message);
      problem.textContent = message;
    });
    let lastTime = 0;
    const on = (name, handler) => video.addEventListener(name, handler, { signal });
    on('error', () => fail(video.error?.message || 'Media error'));
    on('play', () => { if (!video.paused) { intent = true; watch(); } });
    on('playing', () => { status.textContent = 'Playing'; });
    on('timeupdate', () => {
      if (intent && video.currentTime > lastTime && !video.seeking) watch();
      lastTime = video.currentTime;
    });
    on('seeking', () => { shown = undefined; report(); });
    on('pause', () => {
      if (!video.paused) return;
      revision++; intent = false; watch(); status.textContent = 'Paused';
    });
    on('ended', () => { intent = false; watch(); status.textContent = 'Ended'; });
    hls.attachMedia(video);
    hls.loadSource('master.m3u8');
    play();
  } catch (error) { fail(error.message); }
}

let media;
async function prepare() {
  start.disabled = true;
  try {
    if (!Hls.isSupported() || !video.requestVideoFrameCallback) throw new Error('Unsupported browser');
    const response = await fetch('media.json', { signal: AbortSignal.timeout(10000) });
    if (!response.ok) throw new Error('Cannot load media catalog');
    media = await response.json();
    start.onclick = open;
  } catch (error) {
    problem.textContent = error.message;
    start.onclick = prepare;
  }
  start.disabled = false;
}
window.addEventListener('pagehide', close);
window.addEventListener('pageshow', event => {
  if (event.persisted) { status.textContent = 'Stopped'; start.disabled = false; }
});
prepare();
