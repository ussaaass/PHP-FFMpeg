import { createUmpPlayback as playback } from './ump-playback.js';
import { createUmpPlugin as plugin } from './ump-plugin.js';

export { PROFILE } from './ump-protection.js';
export { vodAacConfig } from './vod-aac.js';

export function umpWorkerUrl() {
  return new URL('./ump-record-worker.js', import.meta.url);
}

export function createUmpPlayback(Hls, media, options) {
  return playback(Hls, media, { ...options, workerUrl: options.workerUrl ?? umpWorkerUrl() });
}

export function createUmpPlugin(Hls, grant, options) {
  return plugin(Hls, { ...grant, workerUrl: grant.workerUrl ?? umpWorkerUrl() }, options);
}
