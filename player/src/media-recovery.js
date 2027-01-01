import { classifyMediaError } from './error-classification.js';

// One pipeline reset and one AVC fallback per load, even if errors recur after a new frame.
export class MediaRecovery {
  constructor(player) {
    this.player = player;
    this.observation = player.observer?.current;
    this.attempts = 0;
    this.terminal = false;
    this.pending = null;
  }

  clear() {
    clearTimeout(this.pausedResetTimer);
    clearTimeout(this.timer);
    if (this.frameId != null) this.player.video.cancelVideoFrameCallback(this.frameId);
    this.frameId = null;
    this.pending = null;
  }

  dispose() {
    this.terminal = true;
    this.clear();
    const { rebufferStartedAt, metrics } = this.player;
    if (rebufferStartedAt != null) {
      metrics.rebufferMilliseconds += performance.now() - rebufferStartedAt;
      this.player.rebufferStartedAt = null;
    }
  }

  fail(error) {
    if (this.terminal) return;
    this.observation?.record('error');
    this.dispose();
    const { hls, options, metrics } = this.player;
    metrics.fatalErrors++;
    hls.stopLoad();
    options.onError?.({ ...error, fatal: true });
  }

  nativeError() {
    const { video, hls, metrics, options } = this.player;
    const error = video.error;
    if (!error || this.terminal || this.lastError === error) return;
    this.lastError = error;
    const level = hls.currentLevel >= 0 ? hls.currentLevel : hls.loadLevel;
    const detail = {
      source: 'media', code: classifyMediaError(error.code), mediaCode: error.code,
      level, codec: hls.levels[level]?.videoCodec, position: video.currentTime,
      manual: !hls.autoLevelEnabled,
    };
    metrics.nativeErrors++;
    if (error.code === 1) {
      this.observation?.record('warning');
      options.onError?.({ ...detail, fatal: false });
      return;
    }
    if (error.code !== 3) return this.fail(detail);
    // Capture intent immediately, but honor synchronous changes before the reset.
    const intent = this.pending ??= { detail, position: detail.position, resume: !video.paused };
    const src = video.src;
    queueMicrotask(() => {
      if (this.terminal || this.lastError !== error || this.pending !== intent) return;
      // A pipeline reset can pause the element without a user pause.
      if (src === video.src && video.error === error) {
        if (video.paused) intent.resume = false;
        if (!intent.action && intent.position === detail.position) intent.position = video.currentTime;
      }
      const reset = () => {
        if (!this.terminal && this.lastError === error && this.pending === intent) this.retry(intent.detail, src !== video.src);
      };
      // Let hls.js observe the queued pause before detaching its media listeners.
      if (!intent.resume) this.pausedResetTimer = setTimeout(reset, 0);
      else reset();
    });
  }

  retry(detail, alreadyReset = false) {
    if (this.terminal) return;
    const { video, hls, metrics, options } = this.player;
    const position = this.pending?.position ?? detail.position;
    const resume = this.pending?.resume ?? !video.paused;
    this.clear();
    const fallback = this.attempts > 0;
    if (this.attempts >= 2 || (fallback && (!/^hvc1/i.test(detail.codec) ||
        !hls.levels.some(l => /^avc1/i.test(l.videoCodec))))) {
      return this.fail({ ...detail, outcome: 'exhausted' });
    }
    this.attempts++;
    metrics.recoveryAttempts++;
    this.observation?.reset();
    this.observation?.record('recovery');
    const state = this.pending = { detail, position, resume, action: fallback ? 'avc' : 'reset' };
    try {
      if (fallback) {
        hls.stopLoad();
        hls.loadLevel = -1;
        for (let i = hls.levels.length - 1; i >= 0; i--) {
          if (!/^avc1/i.test(hls.levels[i].videoCodec)) hls.removeLevel(i);
        }
        hls.startLevel = 0;
      }
      if (!alreadyReset) hls.recoverMediaError();
      if (!hls.loadingEnabled || position !== detail.position) hls.startLoad(position);
      video.currentTime = position;
      this.watch();
      if (resume) this.resume();
    } catch {
      if (!fallback && /^hvc1/i.test(detail.codec)) return this.retry(detail);
      return this.fail({ ...detail, outcome: 'reset-failed' });
    }
    options.onEvent?.({ type: 'media-recovery', ...detail, action: state.action });
  }

  resume() {
    const state = this.pending;
    this.player.video.play().catch(error => {
      if (this.pending !== state || !state.resume) return;
      if (this.player.video.error) return this.nativeError();
      if (error.name !== 'AbortError') this.fail({ ...state.detail, outcome: 'play-rejected' });
    });
  }

  watch() {
    const state = this.pending;
    clearTimeout(this.timer);
    if (!state?.resume || !state.action) return;
    this.timer = setTimeout(() => {
      if (this.pending === state && state.resume) this.retry(state.detail);
    }, 10000);
    const { video } = this.player;
    if (!video.requestVideoFrameCallback || this.frameId != null) return;
    const frame = (_, metadata) => {
      this.frameId = null;
      if (state !== this.pending) return;
      this.progress(metadata.mediaTime);
      if (state === this.pending) this.frameId = video.requestVideoFrameCallback(frame);
    };
    this.frameId = video.requestVideoFrameCallback(frame);
  }

  progress(time) {
    const state = this.pending;
    const { video, metrics, options } = this.player;
    if (!state?.resume || !state.action || video.paused || video.seeking || video.error || video.readyState < 2 ||
        time <= state.position || video.currentTime <= state.position) return;
    this.clear();
    metrics.recoveries++;
    this.observation?.record('recovered', { pts: time });
    options.onEvent?.({ type: 'media-recovered', ...state.detail, action: state.action, resumedAt: time });
  }
}
