import assert from 'node:assert/strict';
import { test } from 'node:test';
import { EventEmitter, getEventListeners } from 'node:events';
import { setImmediate as tick } from 'node:timers/promises';
import { Facts } from '../src/qoe.js';
import { Observer } from '../src/qoe-observer.js';
import { HlsCtrPlayer } from '../src/index.js';
import { MediaRecovery } from '../src/media-recovery.js';

const secret = 'PRIVATE_SENTINEL';
const raw = { url: `https://invalid.test/?signature=${secret}`, masterKey: secret, cookie: secret,
  authorization: secret, token: secret, stack: secret, response: { body: secret }, media: new Uint8Array([95]) };
const events = { FRAG_CHANGED: 'active', FRAG_BUFFERED: 'buffer', LEVEL_SWITCHING: 'plan', AUDIO_TRACK_SWITCHED: 'audio' };
globalThis.document = Object.assign(new EventTarget(), { hidden: false });
globalThis.window = new EventTarget();

function fixture(callback, rvfc = true, ready = true) {
  const video = Object.assign(new EventTarget(), { readyState: 4, currentSrc: raw.url, currentTime: 0, paused: false,
    buffered: { length: 1, start: () => 0, end: () => 6 }, play: async () => {}, pause() { this.paused = true; } });
  if (rvfc) Object.assign(video, { requestVideoFrameCallback(fn) { this.frame = fn; return 0; },
    cancelVideoFrameCallback(id) { this.cancelled = id; } });
  const hls = Object.assign(new EventEmitter(), { levels: [{}], audioTrack: 1, loadLevel: 0, autoLevelEnabled: true, stopLoad() {} });
  const observer = new Observer(callback);
  const player = Object.assign(Object.create(HlsCtrPlayer.prototype), { observer, video, hls, metrics: { fatalErrors: 0 }, options: {} });
  const start = () => {
    const q = observer.start(video);
    player.recovery = new MediaRecovery(player);
    q.bind(video, hls, events, player.recovery);
    return q;
  };
  const q = start();
  const fire = name => video.dispatchEvent(new Event(name));
  const frag = { ...raw, sn: 1, type: 'main', level: 0 };
  q.request(frag); if (ready) fire('loadedmetadata');
  return { player, video, observer, hls, q, fire, start, frag };
}

test('snapshot only; playing, progress, frame submission and rejected play are independent', async () => {
  const { player, observer, video, fire } = fixture();
  await player.play(); fire('playing'); fire('timeupdate');
  assert.equal(player.getQoE().firstAdvanceMs, null);
  assert.equal(player.getQoE().firstFrame, null);
  video.currentTime = 1; fire('timeupdate');
  assert.equal(player.getQoE().ahead, 5);
  assert.ok(player.getQoE().firstAdvanceMs >= player.getQoE().firstPlayingMs);
  video.frame(0, { mediaTime: 0.04, presentationTime: performance.now(), ...raw });
  const frame = player.getQoE().firstFrame;
  assert.ok(frame.arrivalMs >= frame.submittedMs);
  frame.pts = 99; assert.equal(player.getQoE().firstFrame.pts, 0.04);
  assert.equal(player.getQoE().screenDisplayMs, null);
  video.play = async () => { throw Error(secret); };
  const seq = player.getQoE().seq;
  await assert.rejects(player.play()); assert.equal(player.getQoE().seq, seq + 2);
  assert.equal(observer.timer, null); observer.destroy();
});

test('waiting episodes, paused, hidden and recovery do not turn stalled into a stall duration', () => {
  const { player, observer, fire, video, q } = fixture(undefined, false);
  fire('playing'); fire('waiting'); fire('waiting'); fire('stalled');
  assert.equal(q.data.waits, 1); assert.equal(q.data.stalled, 1);
  player.pause('user'); fire('pause'); fire('waiting');
  assert.equal(q.data.pauseSource, 'user'); assert.equal(q.data.waiting, false);
  video.paused = false; fire('play'); player.pause(); fire('pause'); assert.equal(q.data.pauseSource, 'host');
  fire('pause'); assert.equal(q.data.pauseSource, 'unknown');
  video.paused = false; fire('playing'); document.hidden = true; document.dispatchEvent(new Event('visibilitychange'));
  fire('waiting'); fire('timeupdate'); assert.equal(q.data.waits, 1);
  document.hidden = false; document.dispatchEvent(new Event('visibilitychange'));
  q.record('recovery'); fire('waiting'); q.record('recovered', { pts: 2 }); assert.equal(q.data.waits, 1);
  fire('waiting'); fire('playing'); assert.equal(q.data.waits, 2); assert.equal(q.data.waiting, false);
  assert.equal(q.data.firstFrame, null); observer.destroy();
});

test('seek replacement, settling and subsequent advancement', async () => {
  const facts = [];
  const { player, observer, fire, video } = fixture(e => facts.push(e));
  player.seek(1); assert.notEqual(player.getQoE().state, 'seeking');
  video.seeking = true; fire('seeking'); assert.equal(player.getQoE().state, 'seeking');
  player.seek(3); video.seeking = false; fire('seeked');
  assert.equal(player.getQoE().seek.settledMs, null);
  video.seeking = true; fire('seeking');
  fire('seeked'); assert.equal(player.getQoE().seek.settledMs, null);
  video.seeking = false; fire('seeked'); fire('timeupdate');
  assert.equal(player.getQoE().seek.advanceMs, null);
  video.currentTime = 4; fire('timeupdate');
  const seek = player.getQoE().seek;
  assert.equal(seek.id, 2); assert.equal(seek.target, 3); assert.ok(seek.advanceMs >= seek.settledMs);
  assert.ok(seek.requestedMs !== null && seek.seekingMs !== null && seek.settledMs !== null);
  observer.destroy(); await tick(); assert.equal(facts.find(f => f.kind === 'superseded').seek, 1);
});

for (const recovering of [true, false]) test(`unconfirmed seek ${recovering ? 'during recovery' : 'before metadata'} permits progress`, async () => {
  const facts = [];
  const { player, observer, fire, video, q } = fixture(f => facts.push(f), true, recovering);
  const oldFrame = video.frame;
  if (recovering) { player.recovery.pending = {}; q.record('recovery'); }
  player.seek(2);
  if (recovering) {
    video.seeking = true; fire('seeking'); video.seeking = false; fire('seeked');
    player.recovery.pending = null; q.record('recovered', { pts: 2.1 });
  } else fire('loadedmetadata');
  fire('playing'); assert.equal(player.getQoE().state, 'playing');
  assert.notEqual(video.frame, oldFrame);
  video.frame(0, { mediaTime: 2.1, presentationTime: performance.now() });
  for (const pts of [2.2, 2.5]) { video.currentTime = pts; fire('timeupdate'); }
  fire('waiting');
  const s = player.getQoE();
  assert.equal(s.state, 'waiting'); assert.equal(s.lastPts, 2.5); assert.equal(s.waits, 1);
  assert.ok(s.firstAdvanceMs !== null && s.firstFrame !== null && s.seek.requestedMs !== null);
  assert.equal(s.seek.seekingMs, null); assert.equal(s.seek.settledMs, null); assert.equal(s.seek.advanceMs, null);
  observer.destroy(); await tick();
  assert.ok(!facts.some(f => f.kind === 'seeking' || f.kind === 'seeked'));
  assert.equal(facts.find(f => f.kind === 'advance').seek, null);
});

test('quality and audio observations require independent evidence', () => {
  const { player, observer, q, hls, frag } = fixture();
  player.setLevel(-1); assert.equal(q.data.automatic, true); assert.equal(q.data.selected, null);
  player.setLevel(0); assert.equal(q.data.automatic, false); assert.equal(q.data.planned, null);
  hls.emit('plan', '', { level: 0 }); assert.equal(q.data.planned, 0);
  hls.emit('buffer', '', { frag: { ...frag } }); assert.equal(q.data.buffered, null);
  hls.emit('buffer', '', { frag }); hls.emit('active', '', { frag });
  assert.equal(q.data.buffered, 0); assert.equal(q.data.activeFragment, 0); assert.equal(q.data.presented, null);
  hls.emit('audio', '', { id: 1 }); assert.equal(q.data.audioSwitched, null);
  q.request({ type: 'audio', level: 1, sn: 2 }); hls.emit('audio', '', { id: 1 });
  assert.equal(q.data.audioSwitched, 1); assert.equal(q.data.audioSelected, null); observer.destroy();
});

test('late frames, old fragments, queued facts and terminal states stay with their load', async () => {
  const facts = [];
  const { player, video, observer, hls, q, start, frag } = fixture(e => facts.push(e));
  const other = fixture(); assert.notEqual(other.q.data.instance, q.data.instance);
  const late = video.frame, old = new Event('waiting');
  const next = start(); assert.equal(q.data.terminal, 'replaced'); assert.equal(video.cancelled, 0);
  late(0, { mediaTime: 5, presentationTime: performance.now() }); q.request(frag);
  video.dispatchEvent(old); hls.emit('active', '', { frag });
  assert.equal(next.data.seq, 1); assert.equal(next.data.generation, 2);
  player.recovery.fail(raw); observer.destroy(); observer.destroy();
  assert.equal(next.data.terminal, 'error'); assert.equal(other.q.data.terminal, null);
  other.video.ended = true; other.fire('ended'); other.fire('waiting'); other.observer.destroy();
  assert.equal(other.q.data.terminal, 'ended'); await tick();
  assert.deepEqual(facts.slice(-3).map(f => [f.kind, f.generation]), [['replaced', 1], ['load', 2], ['error', 2]]);
  assert.equal(hls.eventNames().length, 0); assert.equal(getEventListeners(video, 'waiting').length, 0);
  assert.equal(getEventListeners(document, 'visibilitychange').length, 0); assert.equal(getEventListeners(window, 'pagehide').length, 0);
  assert.equal(observer.timer, null); assert.equal(next.video, null);
});

test('closed scalar allowlist, mutation, synchronous and asynchronous callback failures', async () => {
  const facts = [];
  const { q, observer, video, player } = fixture(f => {
    facts.push({ ...f }); f.level = 999;
    if (f.seq === 1) throw Error(secret);
    if (f.seq === 2) return Promise.reject(Error(secret));
  });
  q.record('warning', raw); q.record('request', { level: raw }); q.record('pause', { source: secret });
  q.record('frame', { pts: raw, submittedMs: secret }); q.record(secret, raw);
  video.play = () => Promise.reject(Error(secret)); await assert.rejects(player.play());
  observer.destroy(); observer.destroy(); await tick();
  assert.equal(q.data.requested, null); assert.equal(q.delivery.errors, 2);
  assert.equal(facts.filter(f => f.kind === 'destroy').length, 1);
  assert.ok(facts.some(f => f.kind === 'rejected'));
  assert.doesNotMatch(JSON.stringify([facts, q.snapshot()]), /PRIVATE_SENTINEL|https?:|cookie|masterKey|authorization|stack|response|token/i);
});

test('rolling frequency limit and generation hard limit include terminal slot', () => {
  let now = 0;
  const rate = new Facts(1, 1, () => {}, () => now);
  for (let i = 0; i < 600; i++) { now = i; rate.record('waiting'); }
  assert.equal(rate.data.seq, 512); assert.equal(rate.data.budget, 'rate');
  const total = new Facts(1, 2, () => {}, () => now);
  for (let i = 0; i < 100001; i++) { now += 3; total.record('stalled'); }
  assert.equal(total.data.seq, 100000); assert.equal(total.data.budget, 'generation');
  assert.equal(total.data.terminal, 'overflow'); assert.equal(total.recent.length, 0);
});

test('queue overflow and slow promises bound work, playback calls continue', async () => {
  let calls = 0, plays = 0;
  const { observer, player, q, video } = fixture(() => { calls++; return new Promise(() => {}); });
  video.play = async () => { plays++; };
  for (let i = 0; i < 300; i++) q.record('stalled');
  assert.equal(q.delivery.pending, 256); assert.equal(q.delivery.lost, 47);
  await player.play(); assert.equal(plays, 1);
  observer.destroy(); await tick();
  assert.equal(calls, 16); assert.equal(q.delivery.inFlight, 16); assert.equal(q.delivery.pending, 0);
  assert.equal(q.delivery.lost, q.data.seq - 16); assert.equal(q.snapshot().partial, true);
  assert.equal(observer.timer, null); assert.equal(observer.queue.length, 0);
});
