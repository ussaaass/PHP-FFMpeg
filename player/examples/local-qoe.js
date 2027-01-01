import { HlsCtrPlayer } from '../dist/index.js';

// The authorized host supplies its existing PlaybackInfo and playback options.
export async function startLocalPlayback(video, playbackInfo, playbackOptions, onFact) {
  const player = new HlsCtrPlayer(video, { ...playbackOptions, qoe: onFact ? { onEvent: onFact } : true });
  try {
    await player.load(playbackInfo);
    await player.play();
    return {
      snapshot: () => player.getQoE(),
      pauseFromButton: () => player.pause('user'),
      resume: () => player.play(),
      seek: seconds => player.seek(seconds),
      selectLevel: index => player.setLevel(index),
      close() { player.destroy(); return player.getQoE(); },
    };
  } catch (error) {
    player.destroy();
    throw error;
  }
}
