import { Facts } from './qoe.js';

let instances = 0;

// One bounded FIFO across loads. Promise settlements update only the originating ledger.
export class Observer {
  instance = ++instances;
  generation = 0;
  queue = [];
  timer = null;
  busy = 0;

  constructor(callback) { this.callback = callback; }

  start(video) {
    if (this.destroyed) return;
    this.current?.record('replaced');
    const q = this.current = new Observation(this.instance, ++this.generation, (fact, ledger) => {
      if (!this.callback) return;
      if (this.queue.length >= 256) { ledger.lost++; return; }
      this.queue.push({ fact, ledger });
      ledger.pending++;
      if (this.timer === null) this.timer = setTimeout(() => this.drain(), 0);
    });
    q.record('load', { hidden: document.hidden, rvfc: typeof video.requestVideoFrameCallback === 'function' });
    return q;
  }

  drain() {
    const callback = this.callback;
    for (const { fact, ledger } of this.queue.splice(0, 16)) {
      ledger.pending--;
      if (this.busy >= 16) { ledger.lost++; continue; }
      try {
        const result = callback(fact);
        if (result?.then) {
          this.busy++; ledger.inFlight++;
          Promise.resolve(result).catch(() => ledger.errors++).finally(() => { this.busy--; ledger.inFlight--; });
        }
      } catch { ledger.errors++; }
    }
    this.timer = null;
    if (this.queue.length) {
      if (this.destroyed) queueMicrotask(() => this.drain());
      else this.timer = setTimeout(() => this.drain(), 0);
    } else if (this.destroyed) this.callback = null;
  }

  destroy() {
    if (this.destroyed) return;
    this.destroyed = true;
    this.current?.record('destroy');
    clearTimeout(this.timer);
    this.timer = null;
    if (this.queue.length) queueMicrotask(() => this.drain());
    else this.callback = null;
  }
}

class Observation extends Facts {
  remove = [];
  fragments = new WeakSet();
  epoch = 0;
  intents = 0;
  seeks = 0;
  frameId = null;

  cleanup() {
    this.reset();
    for (const off of this.remove.splice(0)) off();
    this.video = null;
  }

  reset() {
    this.previous = null;
    this.epoch++;
    if (this.frameId !== null) {
      try { this.video.cancelVideoFrameCallback?.(this.frameId); } catch { this.data.partial = true; }
      this.frameId = null;
    }
  }

  request(frag) {
    if (this.data.terminal || !Number.isSafeInteger(frag?.sn)) return;
    this.fragments.add(frag);
    if (frag.type === 'main') this.record('request', { level: frag.level });
    if (frag.type === 'audio') this.record('audioRequest', { track: frag.level });
  }

  requestSeek(target) {
    if (this.data.terminal) return;
    this.reset();
    if (this.data.seek && this.data.seek.advanceMs === null) this.record('superseded', { seek: this.seeks });
    this.record('seek', { seek: ++this.seeks, target });
  }

  arm() {
    const video = this.video;
    const d = this.data;
    if (!video || !this.ready || !d.rvfc || d.firstFrame || d.hidden || d.frozen || d.recovering ||
        this.frameId !== null || video.seeking || this.seeking || d.terminal) return;
    const epoch = this.epoch, src = video.currentSrc, registered = this.clock();
    try {
      this.frameId = video.requestVideoFrameCallback((_, meta) => {
        if (epoch !== this.epoch || d.terminal) return;
        this.frameId = null;
        if (video.currentSrc !== src || video.seeking || video.error || video.readyState < 2) return;
        const submitted = meta.presentationTime;
        this.record('frame', { pts: meta.mediaTime, seek: d.seek?.settledMs != null ? d.seek.id : null,
          submittedMs: Number.isFinite(submitted) && submitted >= registered && submitted <= this.clock() ? submitted - this.origin : null });
      });
    } catch { d.partial = true; }
  }

  bind(video, hls, events, recovery) {
    if (this.data.terminal) return;
    this.video = video;
    const d = this.data;
    const since = this.clock();
    const listen = (target, name, fn) => {
      const guard = event => { if (!d.terminal && event.timeStamp >= since) fn(); };
      target.addEventListener(name, guard);
      this.remove.push(() => target.removeEventListener(name, guard));
    };
    const on = (name, fn) => {
      const guard = (_, data) => { if (!d.terminal) fn(data); };
      hls.on(name, guard);
      this.remove.push(() => hls.off(name, guard));
    };
    for (const [event, kind] of [[events.FRAG_BUFFERED, 'buffered'], [events.FRAG_CHANGED, 'activeFragment']]) {
      on(event, ({ frag }) => {
        if (frag?.type === 'main' && this.fragments.has(frag)) this.record(kind, { level: frag.level });
      });
    }
    // These two HLS notices carry no fragment identity. Do not attribute them after reuse.
    if (d.generation === 1) on(events.LEVEL_SWITCHING, ({ level }) => {
      if (hls.levels[level] && hls.loadLevel === level) this.record('plan', { level, auto: hls.autoLevelEnabled });
    });
    if (d.generation === 1) on(events.AUDIO_TRACK_SWITCHED, ({ id }) => {
      if (d.audioRequested === id && hls.audioTrack === id) this.record('audioSwitched', { track: id });
    });
    const boundary = kind => { this.reset(); this.record(kind); this.arm(); };
    listen(document, 'visibilitychange', () => boundary(document.hidden ? 'hide' : 'show'));
    listen(document, 'freeze', () => boundary('freeze'));
    listen(document, 'resume', () => boundary('resume'));
    listen(window, 'pagehide', () => boundary('freeze'));
    listen(window, 'pageshow', () => boundary('resume'));
    if (d.hidden !== document.hidden) boundary(document.hidden ? 'hide' : 'show');
    listen(video, 'loadedmetadata', () => {
      if (d.requested === null || !video.readyState) return;
      this.ready = true;
      this.record('ready'); this.arm();
    });
    listen(video, 'play', () => {
      if (d.generation > 1 && !this.ready) return;
      if (!video.paused) { this.pauseSource = null; this.record('play'); }
    });
    listen(video, 'pause', () => {
      if (!video.paused || video.ended || (!this.ready && d.generation > 1)) return;
      this.reset();
      this.record('pause', { source: this.pauseSource ?? (recovery.pending ? 'recovery' : video.seeking ? 'seek' : 'unknown') });
      this.pauseSource = null;
    });
    listen(video, 'playing', () => { if (this.ready && !video.paused) { this.record('playing'); this.arm(); } });
    listen(video, 'waiting', () => { if ((this.ready || d.generation === 1) && !video.paused && !video.seeking && !recovery.pending) this.record('waiting'); });
    listen(video, 'stalled', () => { if (this.ready || d.generation === 1) this.record('stalled'); });
    listen(video, 'seeking', () => {
      if (!this.ready || !video.seeking || recovery.pending) return;
      this.reset();
      if (!this.seeking && !this.awaitingSeek) ++this.seeks;
      this.record('seeking', { seek: this.seeks, target: video.currentTime });
    });
    listen(video, 'seeked', () => {
      if (!this.ready || !this.seeking || video.seeking || recovery.pending || d.seek?.seekingMs == null) return;
      this.reset(); this.record('seeked', { seek: this.seeks, pts: video.currentTime }); this.arm();
    });
    listen(video, 'timeupdate', () => {
      const pts = video.currentTime;
      if (!this.ready || video.paused || video.seeking || video.ended || video.error || video.readyState < 2 ||
          this.seeking || d.hidden || d.frozen || recovery.pending || !Number.isFinite(pts) || pts < 0) {
        this.previous = null; return;
      }
      // Ordinary playback can resume without a matching DOM seeking/seeked pair.
      this.awaitingSeek = false;
      if (d.seek && d.seek.settledMs === null && !this.previous) this.arm();
      const advancing = this.previous && this.previous.src === video.currentSrc && pts > this.previous.pts;
      this.previous = { src: video.currentSrc, pts };
      let ahead = null;
      try {
        const ranges = video.buffered;
        for (let i = 0; i < Math.min(ranges.length, 32); i++) {
          if (ranges.start(i) <= pts && pts < ranges.end(i)) { ahead = ranges.end(i) - pts; break; }
        }
      } catch { d.partial = true; }
      this.record(advancing ? 'advance' : 'progress', { pts, seek: d.seek?.settledMs != null ? d.seek.id : null, ahead });
    });
    listen(video, 'ended', () => { if (this.ready && video.ended) this.record('ended'); });
  }
}
