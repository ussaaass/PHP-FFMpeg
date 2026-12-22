import assert from 'node:assert/strict';
import { vodAacConfig } from '../src/vod-aac.js';

function box(name, ...parts) {
  const body = Buffer.concat(parts.map(part => {
    if (Buffer.isBuffer(part)) return part;
    const word = Buffer.alloc(4);
    word.writeUInt32BE(part);
    return word;
  }));
  const header = Buffer.alloc(8);
  header.writeUInt32BE(body.length + 8);
  header.write(name, 4);
  return Buffer.concat([header, body]);
}
const moof = offset => box('moof', box('mfhd', 0, 1), box('traf',
  box('tfhd', 0x20038, 1, 1024, 0, 0), box('tfdt', 0x1000000, 0, 0),
  box('trun', 0x201, 3, offset, 1, 2, 3)));
const bytes = Buffer.concat([moof(moof(0).length + 8), box('mdat', Buffer.from('abcdef'))]);
const timing = { sampleRate: 48000, primingSamples: 0, validSamples: 1920, paddingSamples: 1152, lastSequence: 70 };
const other = { ...timing, sampleRate: 44100, validSamples: 1764, primingSamples: 128, paddingSamples: 1180, lastSequence: 71 };
class Loader {
  load(ctx, options, callbacks) {
    if (options.fail) return callbacks.onError({ code: 403 });
    callbacks.onProgress?.();
    callbacks.onSuccess({ data: options.data, code: 206 }, {}, ctx, null);
  }
}
const Hls = { version: '1.7.3', DefaultConfig: { bufferController: class {}, loader: Loader } };
const config = vodAacConfig(Hls, { tracks: [timing, other] });
function load({ type = 'audio', sn = 70, level = 0, input = bytes, fail = false, loader = config.fLoader } = {}) {
  const data = Uint8Array.from(input).buffer;
  const events = [];
  new loader().load({ frag: { type, level, sn } }, { data, fail }, {
    onProgress: () => events.push('progress'), onError: e => events.push(e.code),
    onSuccess: response => events.push(Buffer.from(response.data)),
  });
  assert.deepEqual(Buffer.from(data), input);
  return events;
}
for (const [level, last] of [[0, 896], [1, 868]]) {
  const events = load({ level, sn: 70 + level });
  assert.equal(events.length, 1);
  const [out] = events, run = out.indexOf('trun') - 4;
  assert.equal(out.readUInt32BE(run + 12), 2);
  assert.equal(out.readUInt32BE(run + 28), last);
  assert.equal(out.subarray(out.readUInt32BE(run + 16)).toString(), 'abc');
}
const single = size => box('moof', box('mfhd', 0, 2), box('traf',
  box('tfhd', 0x20038, 1, 1024, size, 0), box('tfdt', 0x1000000, 0, 153600), box('trun', 1, 1, 108)));
const tail = size => Buffer.concat([single(size), box('mdat', Buffer.from('abc'))]);
const loader = vodAacConfig(Hls, { tracks: [{ ...timing, primingSamples: 1024, validSamples: 153120, paddingSamples: 480 }] }).fLoader;
const [trimmed] = load({ input: tail(3), loader });
assert.equal(trimmed.readUInt32BE(trimmed.indexOf('trun') + 16), 544);
assert.equal(trimmed.subarray(-3).toString(), 'abc');
assert.deepEqual(load({ input: tail(4), loader }), [0]);
const audio = vodAacConfig(Hls, { tracks: [timing], audioOnly: true });
const shortTail = vodAacConfig(Hls, { tracks: [{ ...timing, paddingSamples: 0 }] });
assert.deepEqual(load({ loader: shortTail.fLoader }), ['progress', bytes]);
assert.deepEqual(load({ type: 'main', loader: audio.fLoader }), load());
assert.deepEqual(load({ type: 'main' }), ['progress', bytes]);
assert.deepEqual(load({ sn: 69 }), ['progress', bytes]);
assert.deepEqual(load({ fail: true }), [403]);
for (const options of [{ sn: 71 }, { level: 2 }, { input: bytes.subarray(1) }, { input: bytes.subarray(0, -1) }]) {
  assert.deepEqual(load(options), [0]);
}
for (const [name, offset] of [['tfdt', 15], ['trun', 19], ['trun', 23]]) {
  const input = Buffer.from(bytes);
  input[input.indexOf(name) + offset]++;
  assert.deepEqual(load({ input }), [0]);
}
for (const tracks of [[], [{ ...timing, paddingSamples: 1 }], [timing, { ...other, sampleRate: 48000 }]]) {
  assert.throws(() => vodAacConfig(Hls, { tracks }));
}
