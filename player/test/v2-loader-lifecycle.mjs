import assert from 'node:assert/strict';
import { test } from 'node:test';
import { setImmediate } from 'node:timers/promises';
import { V2CtrFragmentLoader } from '../src/v2-fragment-loader.js';

const init = Uint8Array.of(0, 0, 0, 8, 102, 116, 121, 112, 0, 0, 0, 8, 109, 111, 111, 118);
const context = { url: 'https://cdn.example.test/init.mp4', frag: { sn: 'initSegment' } };
const bounded = { ...context, rangeStart: 0, rangeEnd: 100 };
const policy = { loadPolicy: { maxTimeToFirstByteMs: 10, maxLoadTimeMs: 50 } };

function start(ctx = context, objectVersions = new Map()) {
  const loader = new V2CtrFragmentLoader({ objectVersions });
  const events = [];
  const config = { ...policy, timeout: policy.loadPolicy.maxLoadTimeMs };
  loader.load(ctx, config, {
    onSuccess: r => events.push(new Uint8Array(r.data)), onAbort: () => events.push('abort'),
    onTimeout: () => events.push(`timeout:${config.timeout}`), onError: e => events.push(e.text.split(':')[0]),
  });
  return { loader, events };
}

function partial(etag, total = 200, bytes = null) {
  return new Response(new ReadableStream({ start(c) { if (bytes) { c.enqueue(bytes); c.close(); } } }), {
    status: 206, headers: { etag, 'content-length': '100', 'content-range': `bytes 0-99/${total}` },
  });
}

test('older AbortSignal supports loading and cancellation before fetch', async t => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const fetch = t.mock.method(globalThis, 'fetch', async () => new Response(init));
  const active = start();
  const cancelled = start();
  for (const { loader } of [active, cancelled]) loader.abortController.signal.throwIfAborted = undefined;
  cancelled.loader.abort();
  await setImmediate();
  assert.deepEqual(active.events, [init]);
  assert.deepEqual(cancelled.events, ['abort']);
  assert.equal(fetch.mock.callCount(), 1);
});

test('clear init requires complete bytes; abort and destruction suppress late delivery', async t => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const fetch = t.mock.method(globalThis, 'fetch');
  for (const [mode, expected] of [['valid', init], ['short', 'PLAYER_SEGMENT_NETWORK_FAILED'],
    ['interrupted', 'PLAYER_SEGMENT_NETWORK_FAILED'], ['malformed', 'PLAYER_MP4_INVALID'],
    ['oversize', 'PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED'], ['abort', 'abort'], ['destroy', 'abort']]) {
    fetch.mock.mockImplementation(async () => new Response(new ReadableStream({ start(c) {
      c.enqueue(init.slice(0, 8));
      if (mode === 'malformed') c.enqueue(init.slice(0, 8));
      if (mode === 'valid' || mode === 'interrupted') c.enqueue(init.slice(8));
      if (mode === 'interrupted') return;
      if (mode !== 'abort' && mode !== 'destroy') c.close();
    }, pull(c) {
      if (mode === 'interrupted') c.error(new Error('connection reset'));
    } }), { headers: { 'content-length': mode === 'oversize' ? '16777217' : '16' } }));
    const { loader, events } = start();
    await setImmediate();
    if (mode === 'abort') loader.abort();
    loader.destroy();
    t.mock.timers.tick(100);
    await setImmediate();
    assert.deepEqual(events, [expected], mode);
  }
});

test('first byte and total deadlines include stalled headers, body and range resumption', async t => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const fetch = t.mock.method(globalThis, 'fetch');
  for (const mode of ['headers', 'body', 'resume']) {
    let calls = 0;
    fetch.mock.mockImplementation(async () => {
      calls++;
      if (mode === 'headers' || calls > 1) return new Promise(() => {});
      if (mode === 'resume') {
        t.mock.timers.tick(5);
        return partial('"v1"', 200, init.slice(0, 4));
      }
      return new Response(new ReadableStream({ start(c) { c.enqueue(init); } }));
    });
    const { loader, events } = start(mode === 'resume' ? bounded : context);
    await setImmediate();
    assert.equal(calls, mode === 'resume' ? 2 : 1);
    t.mock.timers.tick({ headers: 9, body: 49, resume: 44 }[mode]);
    assert.deepEqual(events, []);
    t.mock.timers.tick(1);
    assert.equal(loader.abortController.signal.aborted, true);
    loader.destroy();
    t.mock.timers.tick(100);
    await setImmediate();
    assert.deepEqual(events, [mode === 'headers' ? 'timeout:10' : 'timeout:50']);
    assert.equal(loader.stats.aborted, false);
  }
});

test('concurrent loaders bind the first live response only, in either order', async t => {
  t.mock.timers.enable({ apis: ['setTimeout'] });
  const fetch = t.mock.method(globalThis, 'fetch');
  for (const first of [0, 1]) for (const mode of ['etag', 'size', 'abort']) {
    const versions = new Map();
    const responses = [Promise.withResolvers(), Promise.withResolvers()];
    let next = 0;
    fetch.mock.mockImplementation(() => responses[next++].promise);
    const runs = responses.map(() => start(bounded, versions));
    await setImmediate();
    responses[first].resolve(partial('"old"'));
    if (mode === 'abort') runs[first].loader.abort();
    await setImmediate();
    assert.equal(versions.size, Number(mode !== 'abort'));
    responses[1 - first].resolve(mode === 'size' ? partial('"old"', 201) : partial('"new"'));
    await setImmediate();
    assert.deepEqual([...versions.values()], [{ etag: mode === 'abort' ? '"new"' : '"old"', objectLength: 200 }]);
    assert.deepEqual(runs[1 - first].events, mode === 'abort' ? [] : ['PLAYER_SEGMENT_VERSION_MISMATCH']);
    for (const run of runs) run.loader.destroy();
    assert.deepEqual(runs[first].events, ['abort']);
  }
});
