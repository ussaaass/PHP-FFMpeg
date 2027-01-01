import Hls from 'hls.js';
export { attachStoryboard } from './storyboard.js';
export { attachMotionPreview } from './motion-preview.js';
export { clearVodAacConfig, vodAacConfig } from './vod-aac.js';
export { attachSubtitles } from './subtitles.js';
import { V2CtrFragmentLoader, validateMaxBufferedSegmentBytes, validateMaxIncompleteMediaUnitBytes } from './v2-fragment-loader.js';
import { KeyRequestTimeout, MediaUnitBuffer, PlaybackProfile, PlayerErrorCode, RequestPurpose } from './constants.js';
import { startPlaybackSession } from './playback-session.js';
import { HlsCtrPlayerError } from './errors.js';
import { classifyHlsError, redactDiagnostic } from './error-classification.js';
import { MediaRecovery } from './media-recovery.js';
import { Observer } from './qoe-observer.js';

export class HlsCtrPlayer {
  constructor(video, options = {}) {
    if (!(video instanceof HTMLMediaElement)) throw new TypeError('HlsCtrPlayer requires an HTMLMediaElement');
    const keyRequestTimeoutMilliseconds = options.keyRequestTimeoutMilliseconds ?? KeyRequestTimeout.DEFAULT_MILLISECONDS;
    if (!Number.isInteger(keyRequestTimeoutMilliseconds) || keyRequestTimeoutMilliseconds < 1 || keyRequestTimeoutMilliseconds > KeyRequestTimeout.MAXIMUM_MILLISECONDS) {
      throw new RangeError(`keyRequestTimeoutMilliseconds must be an integer from 1 to ${KeyRequestTimeout.MAXIMUM_MILLISECONDS}`);
    }
    const maxIncompleteMediaUnitBytes = validateMaxIncompleteMediaUnitBytes(options.maxIncompleteMediaUnitBytes);
    const maxBufferedSegmentBytes = validateMaxBufferedSegmentBytes(options.maxBufferedSegmentBytes);
    if (options.resolveMediaObjectId !== undefined && typeof options.resolveMediaObjectId !== 'function') {
      throw new TypeError('resolveMediaObjectId must be a function');
    }
    if (!HlsCtrPlayer.isSupported()) throw new HlsCtrPlayerError(PlayerErrorCode.RUNTIME_UNSUPPORTED, 'Secure context, Web Crypto, Workers, streaming fetch, BigInt and MSE are required');
    if (options.initialVariant && !['hevc', 'h264'].includes(options.initialVariant.codec)) throw new TypeError('Invalid initial codec');
    const height = options.initialVariant?.height;
    if (height !== undefined && (!Number.isSafeInteger(height) || height <= 0)) throw new RangeError('Invalid initial height');

    if (options.qoe === true) this.observer = new Observer();
    else if (typeof options.qoe?.onEvent === 'function') this.observer = new Observer(options.qoe.onEvent);
    this.video = video;
    this.options = options;
    this.session = null;
    this.sessionAbortController = null;
    this.unsupportedVideoCodec = null;
    this.metrics = { startedAt: performance.now(), levelSwitches: 0, automaticLevelSwitches: 0, manualLevelSwitches: 0, rebufferCount: 0, rebufferMilliseconds: 0, bufferedSegments: 0, fatalErrors: 0, nativeErrors: 0, recoveryAttempts: 0, recoveries: 0, completed: false };
    this.playbackStarted = false;
    this.rebufferStartedAt = null;
    const requestOptions = options.requestOptions || (() => ({}));
    const thisPlayer = this;
    this.hls = new Hls({
      // Use short VOD EWMA half-lives so bandwidth changes can affect short
      // HLS assets within a few segments; callers may override either value.
      abrEwmaFastVoD: 1,
      abrEwmaSlowVoD: 3,
      abrBandWidthUpFactor: 0.85,
      maxBufferLength: 16,
      maxMaxBufferLength: 24,
      maxBufferSize: 4_000_000,
      backBufferLength: 30,
      // hls.js 1.7.3 progressive fMP4 demuxing drops buffered ranges and shrinks
      // frag.duration on multi-moof segments (even unencrypted); deliver each
      // authenticated segment once in onSuccess while streaming decryption.
      progressive: false,
      ...(options.hlsConfig || {}),
      fLoader: class extends V2CtrFragmentLoader {
        constructor() {
          const session = thisPlayer.session;
          if (!session) throw new HlsCtrPlayerError(PlayerErrorCode.PLAYBACK_INFO_INVALID, 'Playback information and Key must load before HLS media requests');
          super({
            playbackInfo: session.playbackInfo,
            masterKey: session.masterKey,
            requestOptions,
            maxIncompleteMediaUnitBytes,
            maxBufferedSegmentBytes,
            resolveMediaObjectId: options.resolveMediaObjectId ?? null,
            objectVersions: session.objectVersions,
            observation: session.observation,
            onSegmentAuthenticated: result => {
              if (session === thisPlayer.session && !thisPlayer.recovery.terminal) options.onEvent?.({ type: 'segment-authenticated', ...result });
            },
          });
        }
      },
      fetchSetup: (context, initParams) => {
        const requestInit = requestOptions({ url: context.url, purpose: RequestPurpose.HLS, context, signal: initParams.signal }) || {};
        if (typeof requestInit.then === 'function') throw new TypeError('requestOptions must return RequestInit synchronously');
        return new Request(context.url, { ...initParams, ...requestInit });
      },
    });
    const reportedTimeouts = new WeakSet();
    this.hls.on(Hls.Events.ERROR, (_event, data) => {
      if (!this.session || this.recovery.terminal) return;
      // hls.js 1.7.3 can propagate the same init timeout via both init and media promises.
      if (!data.fatal && data.details === Hls.ErrorDetails.FRAG_LOAD_TIMEOUT) {
        if (reportedTimeouts.has(data)) return;
        reportedTimeouts.add(data);
      }
      const hlsErrorMessage = data.error?.message || data.response?.text || '';
      const classification = classifyHlsError(data);
      if (data.details === Hls.ErrorDetails.MANIFEST_INCOMPATIBLE_CODECS_ERROR) {
        const message = data.error?.message || 'No browser MSE codec is compatible with the declared HLS variants';
        const codec = message.match(/CODECS[^\[]*\["([^\"]+)/)?.[1];
        this.unsupportedVideoCodec = codec || 'unknown';
        this.recovery.fail({
          source: 'capability',
          code: PlayerErrorCode.CODEC_UNSUPPORTED,
          type: 'unsupported-codec',
          details: 'No declared HLS video codec can be added to this browser MSE pipeline',
          codec: this.unsupportedVideoCodec,
          fatal: true,
        });
        return;
      }
      if (data.type === Hls.ErrorTypes.MEDIA_ERROR && this.video.error && ['mse', 'hls'].includes(classification.source)) {
        this.recovery.nativeError();
        return;
      }
      const error = { ...classification, type: data.type, details: data.details, fatal: data.fatal, error: redactDiagnostic(hlsErrorMessage) };
      if (data.fatal || classification.code === PlayerErrorCode.RUNTIME_UNSUPPORTED) this.recovery.fail(error);
      else {
        this.session.observation?.record('warning');
        options.onError?.(error);
      }
    });
    this.hls.on(Hls.Events.MANIFEST_PARSED, (_event, data) => {
      if (!this.session || this.recovery.terminal) return;
      // Hls.getMediaSource() prefers MMS, but the instance can prefer standard MSE.
      const mediaSource = this.hls.config.preferManagedMediaSource
        ? Hls.getMediaSource()
        : globalThis.MediaSource ?? Hls.getMediaSource();
      const unsupported = (data.levels || []).find(level => {
        const codec = level.videoCodec;
        return codec && !mediaSource?.isTypeSupported(`video/mp4; codecs="${codec}"`);
      });
      if (unsupported) {
        this.unsupportedVideoCodec = unsupported.videoCodec;
        this.recovery.fail({
          source: 'capability',
          code: PlayerErrorCode.CODEC_UNSUPPORTED,
          type: 'unsupported-codec',
          details: 'This browser cannot create an MSE SourceBuffer for a declared video codec',
          codec: unsupported.videoCodec,
          fatal: true,
        });
        return;
      }
      // PlaylistLoader checks autoStartLoad immediately after this event returns.
      const target = options.initialVariant;
      if (target) {
        const prefix = target.codec === 'hevc' ? 'hvc1' : 'avc1';
        const index = data.levels.findIndex(l => l.videoCodec?.startsWith(prefix) && (!target.height || l.height === target.height));
        if (index >= 0) {
          this.hls.startLevel = index;
          if (target.manual) this.hls.loadLevel = index;
        } else options.onEvent?.({ type: 'initial-variant-unavailable', codec: target.codec, height: target.height });
      }
    });
    this.hls.on(Hls.Events.LEVEL_SWITCHED, (_event, data) => {
      if (!this.session || this.recovery.terminal) return;
      const level = this.hls.levels[data.level];
      const automatic = this.hls.autoLevelEnabled;
      this.metrics.levelSwitches += 1;
      if (automatic) this.metrics.automaticLevelSwitches += 1;
      else this.metrics.manualLevelSwitches += 1;
      options.onEvent?.({ type: 'level-switched', level: data.level, codec: level?.videoCodec, width: level?.width, height: level?.height, automatic, atMilliseconds: performance.now() - this.metrics.startedAt });
    });
    this.hls.on(Hls.Events.FRAG_BUFFERED, (_event, data) => {
      if (!this.session || this.recovery.terminal) return;
      const stats = data.frag.stats;
      this.metrics.bufferedSegments += 1;
      options.onEvent?.({
        type: 'segment-buffered',
        level: data.frag.level,
        sequence: data.frag.sn,
        duration: data.frag.duration,
        bytes: stats?.loaded,
        bandwidthEstimate: stats?.bwEstimate,
        loadMilliseconds: stats?.loading?.end && stats?.loading?.start ? stats.loading.end - stats.loading.start : undefined,
        processingMilliseconds: stats?.parsing?.end && stats?.parsing?.start ? stats.parsing.end - stats.parsing.start : undefined,
      });
    });
    // Capture playback intent before the browser pauses on a decode error.
    this.captureMediaError = event => {
      if (event.target === video) this.recovery?.nativeError();
    };
    video.addEventListener('error', this.captureMediaError, true);
    this.videoEventHandlers = {
      timeupdate: () => {
        if (!video.requestVideoFrameCallback) this.recovery?.progress(video.currentTime);
      },
      play: () => {
        if (this.recovery?.pending && !this.recovery.pending.resume) {
          this.recovery.pending.resume = true;
          this.recovery.watch();
        }
      },
      pause: () => {
        if (this.recovery?.pending && video.paused && !video.error) {
          this.recovery.pending.resume = false;
          this.recovery.watch();
        }
      },
      playing: () => {
        if (!this.session || this.recovery.terminal || video.paused) return;
        this.playbackStarted = true;
        if (this.rebufferStartedAt !== null) {
          const duration = performance.now() - this.rebufferStartedAt;
          this.metrics.rebufferMilliseconds += duration;
          this.rebufferStartedAt = null;
          options.onEvent?.({ type: 'rebuffer-ended', durationMilliseconds: duration, atMilliseconds: performance.now() - this.metrics.startedAt });
        }
      },
      waiting: () => {
        if (!this.playbackStarted || this.video.ended || this.video.error || this.recovery?.terminal || this.recovery?.pending || this.rebufferStartedAt !== null) return;
        this.rebufferStartedAt = performance.now();
        this.metrics.rebufferCount += 1;
        options.onEvent?.({ type: 'rebuffer-started', atMilliseconds: this.rebufferStartedAt - this.metrics.startedAt });
      },
      ended: () => {
        if (!this.video.ended || !this.session || this.recovery.terminal) return;
        this.recovery.clear();
        this.metrics.completed = true;
        options.onEvent?.({ type: 'playback-completed', ...this.getMetrics() });
      },
    };
    for (const [name, handler] of Object.entries(this.videoEventHandlers)) this.video.addEventListener(name, handler);
    this.hls.attachMedia(video);
  }

  static isSupported() {
    return Boolean(globalThis.isSecureContext && globalThis.crypto?.subtle && globalThis.Worker &&
      globalThis.BigInt && globalThis.fetch && globalThis.AbortController && globalThis.ReadableStream?.prototype.getReader &&
      globalThis.Response && 'body' in Response.prototype && Hls.isSupported());
  }

  async load(playbackInfo) {
    const observation = this.observer?.start(this.video);
    this.sessionAbortController?.abort();
    this.recovery?.dispose();
    this.recovery = null;
    if (this.session) {
      this.session.masterKey.fill(0);
      this.session = null;
      this.hls.stopLoad();
      this.hls.detachMedia();
      this.hls.attachMedia(this.video);
    }
    this.unsupportedVideoCodec = null;
    this.playbackStarted = false;
    this.rebufferStartedAt = null;
    this.metrics.completed = false;
    const controller = this.sessionAbortController = new AbortController();
    const requestOptions = this.options.requestOptions || (() => ({}));
    const loading = startPlaybackSession(playbackInfo, {
      requestOptions,
      signal: this.sessionAbortController.signal,
      timeoutMilliseconds: this.options.keyRequestTimeoutMilliseconds ?? KeyRequestTimeout.DEFAULT_MILLISECONDS,
      abortKeyRequest: () => controller.abort(),
      allowInsecureHttp: this.options.allowInsecureHttp === true,
      onKeyReady: (info, masterKey) => {
        if (controller.signal.aborted) throw new HlsCtrPlayerError(PlayerErrorCode.PLAYBACK_CANCELLED, 'Playback cancelled');
        this.recovery = new MediaRecovery(this);
        this.session = { playbackInfo: info, masterKey, objectVersions: new Map() };
        if (observation) {
          this.session.observation = observation;
          observation.bind(this.video, this.hls, Hls.Events, this.recovery);
        }
        this.masterPlaylistUrl = info.masterPlaylistUri;
        this.hls.loadSource(this.masterPlaylistUrl);
      },
    });
    let session;
    try { session = await loading; } catch (error) {
      observation?.record('error');
      throw error;
    }
    if (controller.signal.aborted) throw new HlsCtrPlayerError(PlayerErrorCode.PLAYBACK_CANCELLED, 'Playback cancelled');
    this.options.onEvent?.({ type: 'playback-key-loaded', profile: PlaybackProfile.CTR_HMAC_V2, assetId: session.playbackInfo.assetId, keyId: session.playbackInfo.keyId });
    return session.playbackInfo;
  }

  play() {
    const q = this.observer?.current;
    if (!q || q.data.terminal) return this.video.play();
    const intent = ++q.intents;
    q.record('intent', { intent });
    try {
      const result = this.video.play();
      result?.then(() => q.record('resolved', { intent }), () => q.record('rejected', { intent }));
      return result;
    } catch (error) {
      q.record('rejected', { intent });
      throw error;
    }
  }

  pause(source = 'host') {
    const q = this.observer?.current;
    if (q && !q.data.terminal) {
      q.pauseSource = source === 'user' ? 'user' : 'host';
      q.record('pauseRequest', { source: q.pauseSource });
    }
    if (this.recovery?.pending) {
      this.recovery.pending.resume = false;
      this.recovery.watch();
    }
    this.video.pause();
  }

  getLevels() {
    return this.hls.levels.map((level, index) => ({ index, width: level.width, height: level.height, bitrate: level.bitrate, videoCodec: level.videoCodec, audioCodec: level.audioCodec }));
  }

  setLevel(level) {
    if (!Number.isInteger(level) || level < -1 || level >= this.hls.levels.length) throw new RangeError('Invalid hls.js level index');
    this.observer?.current?.record('select', { level, auto: level === -1 });
    this.hls.currentLevel = level;
  }

  getQoE() { return this.observer?.current?.snapshot() ?? null; }

  getMetrics() {
    const activeRebuffer = this.rebufferStartedAt === null ? 0 : performance.now() - this.rebufferStartedAt;
    return { ...this.metrics, rebufferMilliseconds: this.metrics.rebufferMilliseconds + activeRebuffer, elapsedMilliseconds: performance.now() - this.metrics.startedAt };
  }

  seek(time) {
    if (!Number.isFinite(time) || time < 0) throw new RangeError('Seek time must be a non-negative finite number');
    if (this.recovery?.pending) this.recovery.pending.position = time;
    this.observer?.current?.requestSeek(time);
    this.video.currentTime = time;
  }

  destroy() {
    this.observer?.destroy();
    this.recovery?.dispose();
    this.sessionAbortController?.abort();
    this.hls.destroy();
    this.session?.masterKey.fill(0);
    this.session = null;
    this.video.removeEventListener('error', this.captureMediaError, true);
    for (const [name, handler] of Object.entries(this.videoEventHandlers)) this.video.removeEventListener(name, handler);
    this.video.pause();
    this.video.removeAttribute('src');
    this.video.load();
  }
}

export { HlsCtrPlayerError } from './errors.js';
export { HttpCredentials, KeyRequestTimeout, MediaUnitBuffer, PlaybackProfile, PlayerErrorCode, RequestPurpose } from './constants.js';
export { validatePlaybackInfo } from './playback-info.js';
