// Experimental: the embedding session supplies a trusted snapshot and owns its Worker.
export function createUmpLoaders(Hls, { playlists, units, expiresAt, decrypt, fail }) {
  if (Hls.version !== '1.7.3' || !Number.isSafeInteger(expiresAt) || expiresAt <= Date.now()) {
    throw Error('Invalid playback authorization');
  }
  const digests = new Map(Object.entries(playlists));
  const ranges = new Map();
  const objects = new Map();
  for (const unit of units) {
    if (typeof unit.etag !== 'string' || !/^"[\x21\x23-\x7e\x80-\xff]*"$/.test(unit.etag)) throw Error('Strong ETag required');
    if (!Number.isSafeInteger(unit.offset) || unit.offset < 0 || !Number.isSafeInteger(unit.length) || unit.length <= 0 ||
        unit.length > (unit.sequence === null ? 1048576 : 67108864) ||
        !Number.isSafeInteger(unit.total) || unit.offset + unit.length > unit.total) throw Error('Invalid media range');
    const previous = objects.get(unit.url);
    if (previous && (previous.etag !== unit.etag || previous.total !== unit.total || previous.object !== unit.object)) {
      throw Error('Inconsistent media object');
    }
    objects.set(unit.url, unit);
    const key = JSON.stringify([unit.url, unit.offset]);
    if (ranges.has(key)) throw Error('Ambiguous media range');
    ranges.set(key, Object.freeze({ ...unit }));
  }
  let closed = false;
  const active = new Set();
  function dispose() {
    if (closed) return;
    closed = true;
    for (const loader of active) loader.abort();
    active.clear();
    ranges.clear();
    digests.clear();
  }
  function reject(error) {
    if (closed) return;
    dispose();
    fail(error);
  }
  function checkTime() {
    if (closed || Date.now() >= expiresAt) throw Error('Expired playback authorization');
  }
  function loader(playlist) {
    return class extends Hls.DefaultConfig.loader {
      abort() { this.stopped = true; active.delete(this); super.abort(); }
      destroy() { this.stopped = true; active.delete(this); super.destroy(); }
      load(context, config, callbacks) {
        const { url, rangeStart = 0, rangeEnd = 0 } = context;
        const unit = ranges.get(JSON.stringify([url, rangeStart]));
        try {
          checkTime();
          if (playlist) {
            if (!digests.has(url)) throw Error('Unknown playlist');
          } else if (!unit || !Number.isSafeInteger(rangeStart) || !Number.isSafeInteger(rangeEnd) || (unit.sequence ?? 'initSegment') !== context.frag.sn ||
            (rangeEnd ? rangeEnd !== unit.offset + unit.length : unit.offset !== 0 || unit.length !== unit.total)) {
            throw Error('Unknown media range');
          }
        } catch (error) { return reject(error); }
        active.add(this);
        super.load(context, config, { ...callbacks, onProgress: undefined,
          onTimeout: (...args) => {
            if (!closed && !this.stopped) callbacks.onTimeout?.(...args);
          },
          onError: (response, ...args) => {
            if (closed || this.stopped) return;
            // A rejected immutable range must not trigger rendition fallback.
            if (!playlist && response.code === 416) return reject(Error('Range mismatch'));
            callbacks.onError(response, ...args);
          },
          onSuccess: async (response, stats, ctx, xhr) => {
            if (closed || this.stopped) return;
            try {
              checkTime();
              if (xhr.responseURL !== url || ctx.url !== url) throw Error('Unexpected response URL');
              let data = response.data;
              if (playlist) {
                const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(data));
                if (digests.get(url) !== btoa(String.fromCharCode(...new Uint8Array(digest)))) throw Error('Playlist mismatch');
              } else {
                const encoding = xhr.getResponseHeader('Content-Encoding');
                const length = xhr.getResponseHeader('Content-Length');
                const range = xhr.getResponseHeader('Content-Range');
                if (!(data instanceof ArrayBuffer) || data.byteLength !== unit.length || xhr.getResponseHeader('ETag') !== unit.etag ||
                    (encoding !== null && encoding.toLowerCase() !== 'identity') || (length !== null && Number(length) !== unit.length) ||
                    (rangeEnd ? response.code !== 206 || range !== `bytes ${unit.offset}-${rangeEnd - 1}/${unit.total}` :
                      response.code !== 200 || range !== null)) throw Error('Range mismatch');
                data = await decrypt(unit, data, response.code);
              }
              if (closed || this.stopped) return;
              checkTime();
              callbacks.onSuccess({ ...response, data }, stats, ctx, xhr);
            } catch (error) { if (!this.stopped) reject(error); }
          } });
      }
    };
  }
  return { fLoader: loader(false), pLoader: loader(true), dispose };
}
