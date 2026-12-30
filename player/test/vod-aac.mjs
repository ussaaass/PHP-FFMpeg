import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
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

const events = ['BUFFER_APPENDING', 'BUFFER_CREATED', 'BUFFER_APPENDED', 'LEVEL_PTS_UPDATED', 'INIT_PTS_FOUND'];
const api = { ...Hls, Events: Object.fromEntries(events.map(k => [k, k])),
  DefaultConfig: { ...Hls.DefaultConfig, bufferController: class { destroy() {} } } };
const emitter = new EventEmitter();
const { bufferController: Controller } = vodAacConfig(api, { tracks: [
  { sampleRate: 48000, validSamples: 768000, primingSamples: 1024, paddingSamples: 0, lastSequence: 10 },
] });
const controller = new Controller(emitter);
const head = 1024 / 48000;
const lastAudio = { level: 0, sn: 10, endList: true, startPTS: 16, endPTS: 16 + head, playlistOffset: 16 - head,
  setStart(value) { this.start = value; } };
function append(frag, type, end = 16, start = 0) {
  emitter.emit('BUFFER_APPENDED', '', { frag, type, timeRanges: {
    [type]: { length: 1, start: () => start, end: () => end },
  } });
}
const parse = (frag, type) => emitter.emit('LEVEL_PTS_UPDATED', '', { frag, type });
const packet = { ...lastAudio };
parse(packet, 'audio');
assert.equal(packet.start, undefined);
append(packet, 'audio');
assert.equal(packet.start, 16 - head);
emitter.emit('BUFFER_APPENDING', '', { frag: packet, type: 'audio' });
packet.start = 16;
parse(packet, 'audio');
assert.equal(packet.start, 16);
append(packet, 'audio', 16 - head);
assert.equal(packet.start, 16);
append(packet, 'audio');
assert.equal(packet.start, 16 - head);
for (const override of [{ gap: true }, { endList: false }, { playlistOffset: 15 }, { endPTS: 16.5 }]) {
  const frag = { ...lastAudio, ...override };
  append(frag, 'audio');
  assert.equal(frag.start, undefined);
}
for (const delay of [0.04, 0.08]) {
  const frag = { endList: true, playlistOffset: 15.96, setStart: lastAudio.setStart };
  append(frag, 'video');
  Object.assign(frag, { startPTS: 15.96 + delay, endPTS: 16 + delay, startDTS: 15.96, endDTS: 16 });
  parse(frag, 'video');
  assert.equal(frag.start, 15.96);
  for (const [end, start] of [[16 + delay, 0], [16, 15.98], [15.96, 0]]) {
    const incomplete = { ...frag, start: undefined };
    append(incomplete, 'video', end, start);
    assert.equal(incomplete.start, undefined);
  }
}
for (const sign of [-1, 1]) {
  const tail = { ...lastAudio, sn: 3075, playlistOffset: 16 - head + sign * 1.02e-6,
    tagList: [['INF', '0.021333333']] };
  append(tail, 'audio', 16 - 1 / 48000);
  assert.equal(tail.start, undefined);
  for (const change of [{ sn: 100 }, { tagList: [['INF', '0.021']] }, { endPTS: 16 + head - 2e-6 }]) {
    const wrong = { ...tail, ...change };
    append(wrong, 'audio');
    assert.equal(wrong.start, undefined);
  }
  append(tail, 'audio');
  assert.equal(tail.start, 16 - head);
}
const main = { type: 'main', sn: 3070, cc: 0, level: 0, playlistOffset: 4977.471998979032 };
const mapped = 1024.049006 / 48000;
function offset(frag, value) {
  const data = { frag, type: 'audio', offset: value };
  emitter.emit('BUFFER_APPENDING', '', data);
  return data.offset;
}
function init(samples) {
  emitter.emit('INIT_PTS_FOUND', '', { frag: main, initPTS: samples, timescale: 48000 });
}
init(1024.049006);
assert.equal(offset(main, -mapped), -head);
assert.equal(offset({ ...main, sn: 3075 }, -mapped), -head);
assert.equal(offset({ ...main, cc: 1 }, -mapped), -mapped - head);
assert.equal(offset({ ...main, type: 'audio' }, -mapped), -mapped - head);
assert.equal(offset(main, -0.5), -0.5 - head);
init(1025);
assert.equal(offset(main, -1025 / 48000), -1025 / 48000 - head);
init(0);
assert.equal(offset(main, 0), -head);
controller.destroy();
const zero = new (vodAacConfig(api, { audioOnly: true, tracks: [timing] }).bufferController)(emitter);
init(0);
assert.equal(offset(main, 0), 0);
init(1024.049006);
assert.equal(offset(main, -mapped), -mapped);
zero.destroy();
const untrimmed = { ...timing, sampleRate: 44100, validSamples: 706624, paddingSamples: 0 };
const tiny = new (vodAacConfig(api, { audioOnly: true, tracks: [untrimmed] }).bufferController)(emitter);
const end = untrimmed.validSamples / untrimmed.sampleRate;
const duration = 64 / untrimmed.sampleRate;
const grid = Math.floor(end * 1e6) / 1e6;
const short = { ...lastAudio, startPTS: end - duration, endPTS: end, duration, playlistOffset: end - duration,
  tagList: [['INF', duration.toFixed(9)]] };
append(short, 'audio', grid - 1 / untrimmed.sampleRate);
append(short, 'audio', grid, end - duration / 2);
append(short, 'audio', end);
assert.equal(short.start, undefined);
append(short, 'audio', grid);
assert.equal(short.start, grid - duration);
assert.equal(short.duration, duration);
assert.equal(short.endPTS, end);
tiny.destroy();
assert.deepEqual(emitter.eventNames(), []);
