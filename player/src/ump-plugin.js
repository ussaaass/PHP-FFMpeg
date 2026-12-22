import { createUmpLoaders } from './ump-loaders.js';
import { createUmpSession } from './ump-session.js';

// Experimental entry point. One trusted grant, one Worker and one Hls instance.
export function createUmpPlugin(Hls, grant, { onError, prepareMedia } = {}) {
  const { playlists, units, expiresAt, ...identity } = grant;
  let session, closed = false;
  function dispose() {
    if (closed) return;
    closed = true;
    loaders.dispose();
    session?.dispose();
  }
  function fail(error) {
    if (closed) return;
    dispose();
    onError?.(error);
  }
  const loaders = createUmpLoaders(Hls, {
    playlists, units, expiresAt, fail,
    async decrypt(unit, bytes, code) {
      const clear = await session.decrypt(unit, bytes);
      if (closed) throw Error('Playback stopped');
      return prepareMedia ? prepareMedia(unit, clear, code) : clear;
    },
  });
  try {
    session = createUmpSession({ ...identity, expiresAt, onClose: fail });
  } catch (error) {
    dispose();
    throw error;
  }
  const config = Object.freeze({ progressive: false, fLoader: loaders.fLoader, pLoader: loaders.pLoader });
  return { ready: session.ready, config, dispose };
}
