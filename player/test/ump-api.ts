import Hls from 'hls.js';
import * as stable from '@php-ffmpeg/hls-ctr-player';
import { createUmpPlayback, createUmpPlugin, PROFILE, type UmpGrant } from '@php-ffmpeg/hls-ctr-player/experimental';

declare const media: HTMLVideoElement;
declare const grant: UmpGrant;
const playback = createUmpPlayback(Hls, media, {
  allowedOrigins: [location.origin],
  authorize: ({ releaseId, signal }) => {
    signal.throwIfAborted();
    return { ...grant, releaseId, profile: PROFILE };
  },
});
const result = await playback.replace(grant.releaseId, 1);
const plugin = createUmpPlugin(Hls, { ...grant, generation: result.generation });
new Hls(plugin.config).destroy();
plugin.dispose();
playback.dispose();
// @ts-expect-error Experimental playback is absent from the root entry.
stable.createUmpPlayback;
// @ts-expect-error Unknown descriptor revisions require a new contract.
createUmpPlugin(Hls, { ...grant, generation: 1, revision: 3 });
