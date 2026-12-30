import { trimTail } from './vod-aac-tail.js';

/** Timing for a clear VOD selection whose AAC renditions share one measured trim. */
export function clearVodAacConfig(Hls, { sampleRate, primingSamples, validSamples }, config = {}, delayFor = null) {
  if (Hls.version !== '1.7.3' || typeof Hls.DefaultConfig?.bufferController !== 'function') {
    throw new TypeError('Unsupported hls.js timing adapter version');
  }
  if (config.bufferController !== undefined || config.progressive === true) {
    throw new TypeError('Conflicting buffer controller or progressive delivery');
  }
  if (![sampleRate, primingSamples, validSamples].every(Number.isSafeInteger) || sampleRate <= 0 ||
      primingSamples < 0 || validSamples <= 0) throw new RangeError('Invalid AAC timing');
  const delay = primingSamples / sampleRate;
  const end = validSamples / sampleRate;
  class TimedBufferController extends Hls.DefaultConfig.bufferController {
    constructor(hls, tracker) {
      const tails = new WeakMap();
      // The default controller captures offset in its own listener during dispatch.
      const adjust = (_, data) => {
        tails.delete(data.frag);
        if (data.type === 'audio' && Number.isFinite(data.offset)) data.offset -= delayFor ? delayFor(data.frag) : delay;
      };
      // In 1.7.3 a tail with <4 ms of raw PTS overlap can be marked as a gap.
      // Parsing and appending can finish in either order. Only align a complete
      // buffered tail, leaving packet timestamps and the media bytes untouched.
      const close = (a, b) => Math.abs(a - b) < 1e-6;
      const alignTail = (_, { frag, type, timeRanges }) => {
        if (!frag.endList || frag.gap || (type !== 'audio' && type !== 'video')) return;
        if (timeRanges) tails.set(frag, timeRanges[type]);
        const ranges = tails.get(frag);
        if (!ranges?.length || !(frag.startPTS >= end - 0.004)) return;
        const last = ranges.length - 1;
        if (!close(ranges.end(last), end)) return;
        // Video edit lists can remove the composition delay. Require the DTS
        // span, playlist and actual presentation end to agree independently.
        const shift = type === 'audio' ? (delayFor ? delayFor(frag) : delay) : frag.startPTS - frag.startDTS;
        const presented = frag.startPTS - shift;
        if (shift > 0 && presented >= 0 && presented < end && ranges.start(last) <= presented + 1e-6 &&
            close(presented, frag.playlistOffset) && close(frag.endPTS - shift, end) &&
            (type === 'audio' || close(frag.endDTS, end))) frag.setStart(presented);
      };
      const configure = (_, { tracks }) => {
        const buffer = tracks.audio?.buffer;
        if (buffer) {
          buffer.timestampOffset = -delay;
          buffer.appendWindowEnd = end;
        }
      };
      hls.on(Hls.Events.BUFFER_APPENDING, adjust);
      super(hls, tracker);
      hls.on(Hls.Events.LEVEL_PTS_UPDATED, alignTail);
      hls.on(Hls.Events.BUFFER_APPENDED, alignTail);
      hls.on(Hls.Events.BUFFER_CREATED, configure);
      this.removeTiming = () => {
        hls.off(Hls.Events.BUFFER_APPENDING, adjust);
        hls.off(Hls.Events.LEVEL_PTS_UPDATED, alignTail);
        hls.off(Hls.Events.BUFFER_APPENDED, alignTail);
        hls.off(Hls.Events.BUFFER_CREATED, configure);
      };
    }
    destroy() {
      this.removeTiming();
      super.destroy();
    }
  }
  return { ...config, progressive: false, bufferController: TimedBufferController };
}

/** One stable HLS audio group, ordered like EXT-X-MEDIA, or audio-only variants in level order. */
export function vodAacConfig(Hls, { tracks, audioOnly = false }, config = {}) {
  if (!Array.isArray(tracks) || !tracks.length || tracks.length > 64 || typeof audioOnly !== 'boolean') {
    throw new TypeError('Invalid AAC selection');
  }
  const timings = Array.from(tracks, ({ sampleRate, validSamples, primingSamples, paddingSamples, lastSequence }) => {
    if (![sampleRate, validSamples, primingSamples, paddingSamples, lastSequence].every(Number.isSafeInteger) ||
        sampleRate <= 0 || validSamples <= 0 || primingSamples < 0 || paddingSamples < 0 || lastSequence < 0 ||
        !Number.isSafeInteger(validSamples + primingSamples + paddingSamples) ||
        (paddingSamples > 0 && (validSamples + primingSamples + paddingSamples) % 1024 !== 0)) throw new RangeError('Invalid AAC rendition');
    return { sampleRate, validSamples, primingSamples, paddingSamples, lastSequence };
  });
  const first = timings[0];
  for (const t of timings) {
    if (BigInt(t.validSamples) * BigInt(first.sampleRate) !== BigInt(first.validSamples) * BigInt(t.sampleRate)) {
      throw new RangeError('AAC renditions must have equal presentation durations');
    }
  }
  const timingFor = frag => timings[frag.level];
  const base = clearVodAacConfig(Hls, first, config, frag => {
    const t = timingFor(frag);
    return t.primingSamples / t.sampleRate;
  });
  const Loader = config.fLoader ?? config.loader ?? Hls.DefaultConfig.loader;
  // The upstream loader owns Range, retry, cancellation and (when configured) authentication.
  class AacLoader extends Loader {
    load(context, options, callbacks) {
      const { frag } = context;
      if (frag.type !== (audioOnly ? 'main' : 'audio')) return super.load(context, options, callbacks);
      const timing = timingFor(frag);
      const reject = (xhr, stats) => callbacks.onError({ code: 0, text: 'Invalid AAC timing or tail' }, context, xhr, stats);
      if (!timing || (frag.sn !== 'initSegment' && (!Number.isSafeInteger(frag.sn) || frag.sn < 0 || frag.sn > timing.lastSequence))) {
        return reject(null, this.stats);
      }
      if (frag.sn !== timing.lastSequence || !timing.paddingSamples) return super.load(context, options, callbacks);
      super.load(context, options, { ...callbacks, onProgress: undefined, onSuccess(response, stats, ctx, xhr) {
        let data;
        try { data = trimTail(response.data, timing); }
        catch { return reject(xhr, stats); }
        callbacks.onSuccess({ ...response, data }, stats, ctx, xhr);
      } });
    }
  }
  return { ...base, fLoader: AacLoader };
}
