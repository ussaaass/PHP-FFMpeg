import { HlsCtrPlayer, type QoEFact, type QoESnapshot } from '../dist/index.js';
declare const video: HTMLVideoElement;
const facts: QoEFact[] = [];
const player = new HlsCtrPlayer(video, { qoe: { onEvent(event) {
  facts.push(event);
  // @ts-expect-error Raw objects must not be exposed.
  void event.url;
} } });
player.pause('user');
const snapshot: QoESnapshot | null = player.getQoE();
const unknownDisplay: null | undefined = snapshot?.screenDisplayMs;
new HlsCtrPlayer(video, { qoe: false });
new HlsCtrPlayer(video, { qoe: true });
