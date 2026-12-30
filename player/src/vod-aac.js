import { trimTail } from './vod-aac-tail.js';

// PlaylistRenderer writes nine decimals per EXTINF. SN counts preceding
// segments in this zero-based VOD profile. Bound rounding and binary sums
// separately from measured timestamps and SourceBuffer coverage.
function playlistError(frag) {
  const n = frag.sn;
  if (!Number.isSafeInteger(n) || n < 0 || n > 500000) return 0;
  return n * (0.5e-9 + Number.EPSILON * frag.playlistOffset);
}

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
  const primingFor = delayFor ?? (() => delay);
  const end = validSamples / sampleRate;
  class TimedBufferController extends Hls.DefaultConfig.bufferController {
    constructor(hls, tracker) {
      const tails = new WeakMap();
      const prealigned = new WeakSet();
      // For audio-only fMP4 started mid-playlist, hls.js can already map
      // tfdt to the priming-adjusted playlist time. Remember the original
      // mapping across subsequent appends, including seeks within this CC.
      let mapping;
      const remember = (_, { frag, initPTS, timescale }) => {
        mapping = undefined;
        if (frag.type !== 'main' || !(frag.sn > 0) || !(timescale > 0)) return;
        const seconds = initPTS / timescale;
        const error = playlistError(frag) + Number.EPSILON * frag.playlistOffset;
        if (seconds > error) mapping = { cc: frag.cc, seconds, error };
      };
      // The default controller captures offset in its own listener during dispatch.
      const adjust = (_, data) => {
        tails.delete(data.frag);
        prealigned.delete(data.frag);
        if (data.type !== 'audio' || !Number.isFinite(data.offset)) return;
        const priming = primingFor(data.frag);
        const mapped = mapping && data.frag.type === 'main' && mapping.cc === data.frag.cc &&
          data.offset === -mapping.seconds && Math.abs(mapping.seconds - priming) <= mapping.error;
        data.offset = mapped ? -priming : data.offset - priming;
        if (mapped) prealigned.add(data.frag);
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
        const bufferedEnd = ranges.end(last);
        if (!close(bufferedEnd, end)) return;
        // Video edit lists can remove the composition delay. Require the DTS
        // span, playlist and actual presentation end to agree independently.
        const shift = type === 'video' ? frag.startPTS - frag.startDTS :
          (prealigned.has(frag) ? 0 : primingFor(frag));
        const presented = frag.startPTS - shift;
        // For cumulative drift, independently verify the last EXTINF against
        // the measured tail. frag.duration may already have been remapped.
        const listed = Number(frag.tagList?.find(tag => tag[0] === 'INF')?.[1]);
        const matchesPlaylist = close(presented, frag.playlistOffset) ||
          (Math.abs(presented - frag.playlistOffset) <= playlistError(frag) &&
           close(listed, end - presented));
        // Below 4 ms hls.js requires the entire duration. A microsecond-
        // truncated MSE endpoint can clip that intersection by a fraction
        // of a sample even when no priming shift remains.
        if (type === 'audio' && shift === 0 && frag.duration > 0 && frag.duration < 0.004 &&
            matchesPlaylist && close(listed, frag.duration) && close(frag.endPTS, end) &&
            bufferedEnd === Math.floor(end * 1e6) / 1e6 && bufferedEnd < frag.endPTS) {
          const start = bufferedEnd - frag.duration;
          if (start >= ranges.start(last) && close(start, presented)) frag.setStart(start);
        }
        if (shift > 0 && presented >= 0 && presented < end && ranges.start(last) <= presented + 1e-6 &&
            matchesPlaylist && close(frag.endPTS - shift, end) &&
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
      hls.on(Hls.Events.INIT_PTS_FOUND, remember);
      super(hls, tracker);
      hls.on(Hls.Events.LEVEL_PTS_UPDATED, alignTail);
      hls.on(Hls.Events.BUFFER_APPENDED, alignTail);
      hls.on(Hls.Events.BUFFER_CREATED, configure);
      this.removeTiming = () => {
        hls.off(Hls.Events.BUFFER_APPENDING, adjust);
        hls.off(Hls.Events.INIT_PTS_FOUND, remember);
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
