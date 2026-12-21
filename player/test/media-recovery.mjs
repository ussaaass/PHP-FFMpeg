import assert from 'node:assert/strict';
import { test } from 'node:test';
import { MediaRecovery } from '../src/media-recovery.js';
import { HlsCtrPlayer } from '../src/index.js';

function fixture(code, levels = ['avc1', 'hvc1']) {
  const errors = [];
  const video = { currentTime: 45, paused: false, error: { code, message: 'private' }, play: async () => {} };
  const hls = {
    currentLevel: levels.length - 1, levels: levels.map(videoCodec => ({ videoCodec })),
    loadingEnabled: true, stopLoad() {}, removeLevel(i) { this.levels.splice(i, 1); },
    recoverMediaError() { video.error = null; },
  };
  const metrics = { nativeErrors: 0, fatalErrors: 0, recoveryAttempts: 0 };
  const recovery = new MediaRecovery({ video, hls, metrics, options: { onError: e => errors.push(e) } });
  return { recovery, metrics, video, errors, hls };
}

test('native abort is not fatal; network and source errors terminate once without retries or private messages', () => {
  for (const [code, expected] of [[1, 'MEDIA_ABORTED'], [2, 'MEDIA_NETWORK'], [4, 'MEDIA_SOURCE_UNSUPPORTED']]) {
    const { recovery, metrics, errors } = fixture(code);
    recovery.nativeError();
    recovery.nativeError();
    assert.equal(errors.length, 1);
    assert.equal(errors[0].code, `PLAYER_${expected}`);
    assert.ok(!JSON.stringify(errors).includes('private'));
    assert.equal(metrics.fatalErrors, Number(code !== 1));
    assert.equal(metrics.recoveryAttempts, 0);
  }
});

test('terminal errors close active waiting time exactly once', () => {
  const { recovery, metrics } = fixture(2);
  metrics.rebufferMilliseconds = 10;
  recovery.player.rebufferStartedAt = performance.now() - 100;
  recovery.nativeError();
  const elapsed = metrics.rebufferMilliseconds;
  assert.ok(elapsed >= 110);
  assert.equal(recovery.player.rebufferStartedAt, null);
  recovery.dispose();
  assert.equal(metrics.rebufferMilliseconds, elapsed);
});

test('timeout excludes HEVC once, then reports one failure even with duplicate notifications', async t => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const { recovery, hls, metrics, errors } = fixture(3);
  recovery.nativeError();
  recovery.nativeError();
  await Promise.resolve();
  assert.equal(metrics.recoveryAttempts, 1);
  t.mock.timers.tick(10000);
  assert.deepEqual(hls.levels, [{ videoCodec: 'avc1' }]);
  t.mock.timers.tick(10000);
  recovery.fail({ source: 'hls' });
  t.mock.timers.tick(30000);
  assert.equal(errors.length, 1);
  assert.equal(metrics.recoveryAttempts, 2);
  assert.equal(metrics.fatalErrors, 1);
});

test('seek and pause in the error turn supersede the original recovery position', async t => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const { recovery, video, hls } = fixture(3);
  const player = { video, recovery };
  const starts = [];
  hls.startLoad = t => starts.push(t);
  video.pause = () => { video.paused = true; };
  video.play = () => assert.fail('unexpected play');
  recovery.nativeError();
  HlsCtrPlayer.prototype.seek.call(player, 120);
  HlsCtrPlayer.prototype.pause.call(player);
  await Promise.resolve();
  t.mock.timers.tick(0);
  assert.deepEqual(starts, [120]);
  assert.equal(video.currentTime, 120);
  assert.equal(recovery.pending.resume, false);
  assert.equal(recovery.pending.detail.position, 45);
  recovery.dispose();
});

test('native pause before recovery wins unless the media pipeline was reset', async t => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  for (const reset of [false, true]) {
    const { recovery, video } = fixture(3);
    let plays = 0;
    video.play = async () => { plays++; video.paused = false; };
    recovery.nativeError();
    video.paused = true;
    if (reset) { video.src = 'blob:replacement'; video.error = null; }
    await Promise.resolve();
    t.mock.timers.tick(0);
    assert.equal(plays, Number(reset));
    assert.equal(video.paused, !reset);
    assert.equal(recovery.pending.resume, reset);
    recovery.dispose();
  }
});

test('disposing a paused session cancels the deferred reset', async t => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const { recovery, video, metrics } = fixture(3);
  video.paused = true;
  recovery.nativeError();
  await Promise.resolve();
  recovery.dispose();
  t.mock.timers.tick(10000);
  assert.equal(metrics.recoveryAttempts, 0);
});

test('HEVC-only playback cannot loop when there is no AVC alternative', async () => {
  const { recovery, metrics, video } = fixture(3, ['hvc1']);
  recovery.nativeError();
  await Promise.resolve();
  video.error = { code: 3 };
  recovery.nativeError();
  await Promise.resolve();
  assert.equal(metrics.recoveryAttempts, 1);
  assert.equal(metrics.fatalErrors, 1);
});

test('a thrown reset falls back once, preserving position and manual selection diagnostics', async () => {
  const { recovery, hls, video, metrics } = fixture(3);
  let calls = 0;
  hls.recoverMediaError = () => {
    if (++calls === 1) throw new Error('reset failed');
    video.error = null;
  };
  recovery.nativeError();
  await Promise.resolve();
  assert.equal(metrics.recoveryAttempts, 2);
  assert.equal(recovery.pending.action, 'avc');
  assert.equal(recovery.pending.detail.manual, true);
  assert.equal(video.currentTime, 45);
  recovery.clear();
});
