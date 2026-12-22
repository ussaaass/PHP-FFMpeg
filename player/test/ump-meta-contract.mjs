import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { lookup, makeIndex } from './ump-meta-fixtures.mjs';
import { readDescriptor } from './ump-meta-read.mjs';
import { startPlaybackSession } from '../src/playback-session.js';
import { PlaybackProfile, PlayerErrorCode } from '../src/constants.js';

export function writeDescriptor(index, custom, rejection) {
  const script = fileURLToPath(new URL('./ump-meta-write.php', import.meta.url));
  const result = spawnSync('php', ['-d', 'memory_limit=512M', script], {
    input: JSON.stringify({ index, custom }), maxBuffer: 5 * 1024 * 1024,
  });
  if (result.error) throw result.error;
  assert.equal(result.status, rejection ? 2 : 0, result.stderr.toString());
  assert.equal(result.stderr.toString(), rejection ?? '');
  if (rejection) assert.equal(result.stdout.length, 0);
  return result.stdout;
}

function replaceHeader(bytes, change) {
  const end = 4 + bytes.readUInt32LE();
  const data = JSON.parse(bytes.subarray(4, end));
  change(data);
  const header = Buffer.from(JSON.stringify(data));
  const length = Buffer.alloc(4);
  length.writeUInt32LE(header.length);
  return Buffer.concat([length, header, bytes.subarray(end)]);
}

async function checkLegacyBoundary() {
  const info = { assetId: '1', keyId: 0, versionId: 'fixture', keyUri: 'https://example.test/key',
    masterPlaylistUri: 'https://example.test/master.m3u8' };
  let requests = 0, starts = 0;
  const hooks = {
    fetchImpl: async () => {
      requests++;
      return new Response(new Uint8Array(32), { headers: { 'Content-Type': 'application/octet-stream' } });
    },
    onKeyReady: () => { starts++; },
  };
  for (const profile of [undefined, 'ump-clear-lab', 'unknown']) {
    await assert.rejects(startPlaybackSession({ ...info, profile }, hooks), { code: PlayerErrorCode.PLAYBACK_INFO_INVALID });
  }
  assert.deepEqual([requests, starts], [0, 0]);
  await startPlaybackSession({ ...info, profile: PlaybackProfile.CTR_HMAC_V2 }, hooks);
  assert.deepEqual([requests, starts], [1, 1]);
  console.log('Legacy profile boundary passed');
}

async function test() {
  await checkLegacyBoundary();
  const small = makeIndex(4, 2);
  const decode = bytes => readDescriptor(bytes, small.versionId);
  const kv = ['map', [['versionId', 'user'], ['__proto__', 'text'], ['title', '日本語 / 中文'],
    ['nested', ['list', [null, true, 1.5, Number.MAX_SAFE_INTEGER, '9007199254740993', ['map', []], ['list', []]]]]]];
  const bytes = writeDescriptor(small, kv);
  const { version, custom } = decode(bytes);
  assert.equal(version, small.versionId);
  assert.equal(custom.versionId, 'user');
  assert.equal(custom.title, '日本語 / 中文');
  assert.equal(custom.__proto__, 'text');
  assert.equal(Object.getPrototypeOf(custom), null);
  assert.deepEqual(custom.nested, [null, true, 1.5, Number.MAX_SAFE_INTEGER, '9007199254740993', Object.create(null), []]);
  assert.throws(() => { custom.nested[5].x = 1; }, TypeError);
  const payload = text => ['map', [['x', text]]];
  const limit = 65536 - Buffer.byteLength(JSON.stringify(payload('')));
  assert.equal(decode(writeDescriptor(small, payload('a'.repeat(limit)))).custom.x.length, limit);
  const nested = n => payload(Array.from({ length: n }).reduce(v => ['list', [v]], null));
  decode(writeDescriptor(small, nested(7)));
  decode(writeDescriptor(small, payload(['list', Array(255).fill(0)])));
  const bad = [ ['root', null], ['duplicate', ['map', [['x', 1], ['x', 2]]]], ['key', ['map', [[1, false]]]],
    ['value', payload(2 ** 53)], ['container', nested(8)], ['entries', payload(['list', Array(256).fill(0)])],
    ['kv bytes', payload('a'.repeat(limit + 1))] ];
  for (const [reason, input] of bad) {
    writeDescriptor(small, input, reason);
    assert.throws(() => decode(replaceHeader(bytes, h => { h[4] = input; })), { message: reason });
  }
  const mutations = [ ['profile', h => { h[1]++; }], ['version', h => { h[2] = 'old'; }],
    ['identity', h => { h[3][1][0] = h[3][0][0]; }], ['object', h => { h[3][0][5][1][0] = h[3][0][5][0][0]; }],
    ['bounds', h => { h[3][0][5][0][2] = 500001; }], ['coverage', h => { h[3][0][5][0][1]++; }],
    ['sequence', h => { h[3][0][1] = Number.MAX_SAFE_INTEGER; }], ['trim', h => { h[3][6][4][0]++; }] ];
  for (const [reason, mutate] of mutations) assert.throws(() => decode(replaceHeader(bytes, mutate)), { message: reason });
  assert.throws(() => decode(bytes.subarray(0, -1)), /size/);
  assert.throws(() => decode(Buffer.concat([bytes, Buffer.alloc(4)])), /trailing/);
  const invalid = Buffer.from(bytes);
  invalid[5] = 255;
  assert.throws(() => decode(invalid), TypeError);
  console.log('KV rejection pairs', bad.length, 'other reader rejections', mutations.length + 3);
  for (const index of [small, makeIndex(2250, 100), makeIndex(2250, 2250), makeIndex(2250, 1, 36)]) {
    const blob = writeDescriptor(index);
    const result = readDescriptor(blob, index.versionId);
    let checked = 0;
    for (const track of index.tracks) {
      const t = result.tracks.get(track.trackId);
      assert.equal(t.timescale, track.timescale);
      assert.equal(t.durationTicks, track.durationTicks);
      assert.deepEqual(t.trim, track.kind === 'audio' ? [track.sampleRate, track.primingSamples, track.paddingSamples] : null);
      for (const u of [track.init, ...track.segments]) {
        const { objectId, offsetBytes, lengthBytes } = u;
        assert.deepEqual(lookup(t, u.sequence ?? null), { objectId, offsetBytes, lengthBytes });
        checked++;
      }
    }
    console.log(index.versionId, blob.length, 'bytes', checked, 'units checked');
  }
}

if (process.argv[1] === fileURLToPath(import.meta.url)) await test();
