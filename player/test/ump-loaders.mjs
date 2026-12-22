import assert from 'node:assert/strict';
import { createUmpLoaders } from '../src/ump-loaders.js';

class Network {
  load(context, config, callbacks) {
    assert.equal(callbacks.onProgress, undefined);
    this.error = code => callbacks.onError({ code }, context, null, this.stats);
    this.timeout = () => callbacks.onTimeout({}, context, null);
    this.receive = () => callbacks.onSuccess({ data: new ArrayBuffer(4), code: 206 }, {}, context, {
      responseURL: context.url, getResponseHeader: name => ({ ETag: '"tag"', 'Content-Range': 'bytes 4-7/8' })[name] ?? null,
    });
  }
  destroy() {}
  abort() {}
}
const Hls = { version: '1.7.3', DefaultConfig: { loader: Network } };
const context = { url: 'https://example.invalid/media', rangeStart: 4, rangeEnd: 8, frag: { sn: 7 } };
const unit = { url: context.url, offset: 4, length: 4, total: 8, sequence: 7, etag: '"tag"' };
for (const invalid of [{ etag: 'W/"tag"' }, { etag: 'tag' }, { etag: null }, { offset: -1 }, { total: 7 }, { length: 0 }]) {
  assert.throws(() => createUmpLoaders(Hls, { playlists: {}, expiresAt: Date.now() + 60000, units: [{ ...unit, ...invalid }] }));
}
const clock = Date.now;
for (const [sequence, limit] of [[null, 1048576], [7, 67108864]]) {
  const load = length => createUmpLoaders(Hls, { playlists: {}, expiresAt: Date.now() + 60000,
    units: [{ ...unit, sequence, length, total: unit.offset + length }] });
  load(limit).dispose();
  assert.throws(() => load(limit + 1), /Invalid media range/);
}
for (const change of [{ etag: '"other"' }, { total: 9 }, { object: 'other' }]) {
  const units = [unit, { ...unit, offset: 0, sequence: null, ...change }];
  assert.throws(() => createUmpLoaders(Hls, { playlists: {}, expiresAt: Date.now() + 60000, units }), /Inconsistent media object/);
}
{
  const errors = [];
  const { fLoader } = createUmpLoaders(Hls, { playlists: {}, expiresAt: Date.now() + 60000, units: [unit],
    fail: error => errors.push(error.message) });
  const loader = new fLoader();
  loader.load(context, {}, { onError: response => errors.push(response.code) });
  loader.error(416);
  loader.error(503);
  assert.deepEqual(errors, ['Range mismatch']);
}
try {
  for (const mode of ['unknown', 'range', 'expired', 'late', 'dispose', 'abort', 'ok']) {
    let now = 10, errors = 0, delivered = 0;
    Date.now = () => now;
    const { fLoader, dispose } = createUmpLoaders(Hls, {
      playlists: {}, expiresAt: 20, fail: () => errors++,
      units: [unit],
      decrypt: async (_, data) => data,
    });
    const loader = new fLoader();
    if (mode === 'expired') now = 21;
    loader.load({ ...context, ...(mode === 'unknown' ? { url: 'other' } : mode === 'range' ? { rangeEnd: 7 } : {}) }, {},
      { onSuccess: () => delivered++, onProgress: () => assert.fail('Premature progress') });
    if (['unknown', 'range', 'expired'].includes(mode)) assert.equal(loader.receive, undefined);
    else {
      const pending = loader.receive();
      if (mode === 'late') now = 21;
      if (mode === 'dispose') dispose();
      if (mode === 'abort') loader.abort();
      await pending;
    }
    assert.equal(delivered, Number(mode === 'ok'), mode);
    assert.equal(errors, Number(['unknown', 'range', 'expired', 'late'].includes(mode)), mode);
    dispose();
  }
} finally { Date.now = clock; }

for (const stop of ['abort', 'destroy']) {
  const events = [];
  let complete;
  const { fLoader, dispose } = createUmpLoaders(Hls, { playlists: {}, units: [unit], expiresAt: Date.now() + 60000,
    fail: e => events.push(e.message), decrypt: (_, data) => complete ? data : new Promise(resolve => { complete = resolve; }) });
  const start = name => {
    const loader = new fLoader();
    loader.load(context, {}, { onSuccess: () => events.push(name), onTimeout: () => events.push(`${name} timeout`) });
    return loader;
  };
  const stale = start('old');
  const pending = stale.receive();
  stale[stop]();
  const current = start('new');
  await current.receive();
  complete(new ArrayBuffer(4));
  await pending;
  stale.timeout();
  stale.error(416);
  await stale.receive();
  assert.deepEqual(events, ['new']);
  dispose();
}
