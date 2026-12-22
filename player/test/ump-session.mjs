import assert from 'node:assert/strict';
import { createUmpSession } from '../src/ump-session.js';
import { createUmpPlugin } from '../src/ump-plugin.js';
import { readCompact } from '../src/ump-compact.js';

function parse(custom, counts = [2]) {
  const header = Buffer.from(JSON.stringify(['profile', 'v', [['video', 70000, counts]], custom]));
  const bytes = Buffer.alloc(4 + header.length + 104);
  bytes.writeUInt32LE(header.length);
  header.copy(bytes, 4);
  bytes.writeUInt32LE(1, 4 + header.length);
  bytes.writeUInt32LE(1, 56 + header.length);
  return readCompact(bytes, 'profile', 'v');
}
const nested = ['map', [['__proto__', ['list', [true, null]]]]];
assert.ok(Object.isFrozen(parse(nested).custom.__proto__));
assert.throws(() => parse(['map', [['x', 1], ['x', 2]]]));
assert.throws(() => parse(['map', [['x', 'a'.repeat(65536)]]]));
assert.throws(() => parse(['map', [['x', 2 ** 53]]]));
for (const counts of [[1], [3], [0, 2]]) assert.throws(() => parse(nested, counts));

let worker, requests = 0, now = 100;
const clock = Date.now, original = globalThis.fetch, originalWorker = globalThis.Worker;
globalThis.Worker = class {
  messages = [];
  terminated = 0;
  constructor() { worker = this; }
  postMessage(message) {
    this.messages.push(message);
    if (message.type === 'init') this.onmessage({ data: { id: message.id, generation: 3, custom: { list: [1] } } });
  }
  terminate() { this.terminated++; }
};
Date.now = () => now;
try {
  const grant = { keyUrl: 'key', metaUrl: 'meta', generation: 3, revision: 2, releaseId: 'v', expiresAt: 60100 };
  globalThis.fetch = async url => { requests++; return new Response(new Uint8Array(url === 'key' ? 32 : 42)); };
  assert.throws(() => createUmpSession({ ...grant, expiresAt: now }));
  assert.throws(() => createUmpSession({ ...grant, revision: 3 }));
  assert.equal(requests, 0);
  for (const mode of ['error', 'generation', 'dispose', 'expired', 'crash', 'ok']) {
    now = 100;
    let closed = 0;
    const session = createUmpSession({ ...grant, onClose: () => closed++ });
    assert.ok(Object.isFrozen((await session.ready).list));
    const results = Promise.allSettled([1, 2].map(() => session.decrypt({}, new ArrayBuffer(4))));
    await Promise.resolve();
    assert.equal(worker.messages.length, 3);
    if (mode === 'dispose') session.dispose();
    if (mode === 'expired') now = grant.expiresAt;
    if (mode === 'crash') worker.onerror();
    for (const id of [3, 2]) worker.onmessage({ data: { id, generation: mode === 'generation' ? 4 : 3,
      error: mode === 'error', clear: new ArrayBuffer(4) } });
    assert.deepEqual((await results).map(r => r.status), Array(2).fill(mode === 'ok' ? 'fulfilled' : 'rejected'), mode);
    session.dispose();
    await assert.rejects(session.decrypt({}, new ArrayBuffer(4)));
    assert.equal(worker.terminated, 1);
    assert.equal(closed, 1);
  }
  assert.equal(requests, 12);
  const validFetch = globalThis.fetch;
  for (const mode of ['success', 'transfer failure', 'short key', 'short meta', 'large meta']) {
    const chunks = [new Uint8Array(11).fill(7), new Uint8Array(mode === 'short key' ? 20 : 21).fill(7)];
    const signals = [];
    globalThis.fetch = async (url, options) => {
      assert.equal(options.cache, 'no-store');
      assert.equal(options.redirect, 'error');
      signals.push(options.signal);
      if (url === 'key') return new Response(new ReadableStream({ start(stream) {
        for (const chunk of chunks) stream.enqueue(chunk);
        stream.close();
      } }));
      return new Response(new Uint8Array(mode === 'large meta' ? 4194305 : mode === 'short meta' ? 41 : 42));
    };
    const session = createUmpSession(grant);
    let source, received;
    worker.postMessage = (message, transfer) => {
      source = message.masterKey;
      if (mode === 'transfer failure') throw Error('Transfer failed');
      received = structuredClone(message, { transfer });
      worker.onmessage({ data: { id: message.id, generation: 3, custom: {} } });
    };
    if (mode === 'success') {
      await session.ready;
      assert.equal(source.byteLength, 0);
      assert.deepEqual(new Uint8Array(received.masterKey), new Uint8Array(32).fill(7));
    } else {
      await assert.rejects(session.ready, mode === 'transfer failure' ? /Transfer failed/ : /Response too/);
      if (mode === 'transfer failure') assert.deepEqual(new Uint8Array(source), new Uint8Array(32));
      else assert.equal(source, undefined);
      assert.equal(worker.terminated, 1);
    }
    session.dispose();
    assert.equal(worker.terminated, 1);
    assert.ok(signals.length === 2 && signals.every(signal => signal.aborted));
    if (source) assert.ok(chunks.every(chunk => chunk.every(byte => byte === 0)));
  }
  globalThis.fetch = validFetch;
  class Network {
    load() { this.loading = true; }
    abort() { this.loading = false; }
  }
  const Hls = { version: '1.7.3', DefaultConfig: { loader: Network } };
  for (const mode of ['worker', 'playlist', 'dispose']) {
    const errors = [];
    const plugin = createUmpPlugin(Hls, { ...grant, playlists: { master: 'digest' }, units: [] },
      { onError: error => errors.push(error) });
    await plugin.ready;
    assert.equal(plugin.config.progressive, false);
    const active = new plugin.config.pLoader();
    active.load({ url: 'master' }, {}, {});
    assert.equal(active.loading, true);
    if (mode === 'worker') worker.onerror();
    if (mode === 'playlist') new plugin.config.pLoader().load({ url: 'unknown' }, {}, {});
    if (mode === 'dispose') plugin.dispose();
    assert.equal(active.loading, false);
    plugin.dispose();
    assert.equal(worker.terminated, 1);
    assert.equal(errors.length, Number(mode !== 'dispose'));
    const late = new plugin.config.pLoader();
    late.load({ url: 'master' }, {}, {});
    assert.equal(late.loading, undefined);
  }
  globalThis.fetch = async () => new Response(new Uint8Array(33));
  await assert.rejects(createUmpSession(grant).ready, /Response too large/);
  globalThis.fetch = (_, { signal }) => new Promise((_, reject) => signal.addEventListener('abort', () => reject(signal.reason)));
  const loading = createUmpSession(grant);
  loading.dispose();
  await assert.rejects(loading.ready, { name: 'AbortError' });
} finally {
  Date.now = clock;
  globalThis.fetch = original;
  globalThis.Worker = originalWorker;
}
