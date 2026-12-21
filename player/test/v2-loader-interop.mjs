import assert from 'node:assert/strict';
import { createCipheriv, createHmac, hkdfSync } from 'node:crypto';
import { V2CtrFragmentLoader, validateMaxBufferedSegmentBytes, validateMaxIncompleteMediaUnitBytes } from '../src/v2-fragment-loader.js';
import { MediaUnitBuffer, PlaybackProfile, RequestPurpose } from '../src/constants.js';

const masterKey = Buffer.from(Array.from({ length: 32 }, (_value, index) => index));
const info = {
  profile: PlaybackProfile.CTR_HMAC_V2,
  assetId: '42',
  keyId: 7,
  versionId: 'version-test',
  keyUri: 'https://app.example.test/key',
  masterPlaylistUri: 'https://cdn.example.test/master.m3u8',
};

function box(type, payload) {
  const header = Buffer.alloc(8);
  header.writeUInt32BE(payload.length + 8, 0);
  header.write(type, 4, 4, 'ascii');
  return Buffer.concat([header, payload]);
}

function makeObject(clear, segmentSequence = 0) {
  const contentId = Buffer.from('000102030405060708090a0b0c0d0e0f', 'hex');
  const baseCounter = Buffer.alloc(16);
  const seqHi = (segmentSequence >> 8) & 0xff;
  const seqLo = segmentSequence & 0xff;
  const preamble = Buffer.concat([
    Buffer.from('PFFHLS2\n'), Buffer.from('000000000000002a', 'hex'),
    Buffer.from([0, 7, 2, 208, seqHi, seqLo, 0, 0]), contentId,
  ]);
  const context = preamble.subarray(8, 22);
  const aesKey = Buffer.from(hkdfSync('sha256', masterKey, contentId, Buffer.concat([Buffer.from('phpffmpeg-ctr-hmac-v2\0aes-128-ctr\0'), context]), 16));
  const macKey = Buffer.from(hkdfSync('sha256', masterKey, contentId, Buffer.concat([Buffer.from('phpffmpeg-ctr-hmac-v2\0hmac-sha256\0'), context]), 32));
  const chunks = [];
  for (let offset = 0, sequence = 0; offset < clear.length; offset += 65536, sequence += 1) {
    const plain = clear.subarray(offset, Math.min(offset + 65536, clear.length));
    const counter = Buffer.from((BigInt(`0x${baseCounter.toString('hex')}`) + BigInt(sequence) * 4096n).toString(16).padStart(32, '0'), 'hex');
    const cipher = createCipheriv('aes-128-ctr', aesKey, counter);
    const ciphertext = Buffer.concat([cipher.update(plain), cipher.final()]);
    const header = Buffer.alloc(24);
    header.writeUInt32BE(sequence, 0);
    counter.copy(header, 4);
    header.writeUInt32BE(ciphertext.length + (offset + plain.length === clear.length ? 0x80000000 : 0), 20);
    const tag = createHmac('sha256', macKey).update('phpffmpeg-ctr-hmac-v2\n').update(preamble).update(header).update(ciphertext).digest();
    chunks.push(Buffer.concat([header, ciphertext, tag]));
  }
  return { object: Buffer.concat([preamble, ...chunks]), recordChunks: [Buffer.concat(chunks.slice(0, 1)), ...chunks.slice(1)] };
}

const firstClear = Buffer.concat([box('moof', Buffer.alloc(0)), box('mdat', Buffer.alloc(65520, 0x51))]);
assert.equal(firstClear.length, 65536);
const secondClear = Buffer.concat([box('moof', Buffer.alloc(0)), box('mdat', Buffer.from('tail'))]);
const clear = Buffer.concat([firstClear, secondClear]);
const encrypted = makeObject(clear);
const wireChunks = [encrypted.object.subarray(0, 40), ...encrypted.recordChunks];

let workerMessageHandler;
const workerBus = { current: null };
globalThis.self = {
  addEventListener: (_type, callback) => { workerMessageHandler = callback; },
  postMessage: data => workerBus.current?.emit('message', { data }),
};
await import('../src/v2-record-worker.js');
globalThis.Worker = class FakeWorker {
  constructor() { this.listeners = new Map(); workerBus.current = this; }
  addEventListener(type, listener) { this.listeners.set(type, listener); }
  postMessage(data) { queueMicrotask(() => workerMessageHandler({ data })); }
  emit(type, event) { this.listeners.get(type)?.(event); }
  terminate() { if (workerBus.current === this) workerBus.current = null; }
};

const originalFetch = globalThis.fetch;
async function runObject(objectChunks, onProgress = () => {}, responseMode = null) {
  const requests = [];
  let sent = 0;
  globalThis.fetch = async (url, init) => {
    requests.push({ url: String(url), init });
    if (responseMode) {
      const requestIndex = requests.length - 1;
      const offset = Number(/^bytes=(\d+)-$/.exec(new Headers(init.headers).get('range') || '')?.[1] || 0);
      const bytes = Buffer.concat(objectChunks.map(chunk => Buffer.from(chunk)));
      const etag = '"v2-range-fixture"';
      if (requestIndex === 0) {
        const cut = 40 + encrypted.recordChunks[0].length + 20;
        const body = bytes.subarray(0, cut);
        const headers = { 'content-length': String(bytes.length) };
        if (responseMode !== 'no-etag') headers.etag = etag;
        return new Response(new ReadableStream({ start(controller) { controller.enqueue(body); controller.close(); } }), { status: 200, headers });
      }
      if (requestIndex > 0) {
        if (responseMode === 'auth-denied') return new Response('denied', { status: 403 });
        if (responseMode === 'range-unsatisfied') return new Response('', { status: 416, headers: { 'content-range': `bytes */${bytes.length}` } });
        if (responseMode === 'range-ignored') return new Response(bytes, { status: 200, headers: { 'content-length': String(bytes.length), etag } });
        const returnedEtag = responseMode === 'bad-etag' ? '"replacement-object"' : etag;
        const start = responseMode === 'bad-range' ? offset + 1 : offset;
        const rangedBody = bytes.subarray(start, responseMode === 'retry-limit' ? Math.min(bytes.length, start + 50) : undefined);
        const total = responseMode === 'bad-total' ? bytes.length + 1 : bytes.length;
        const encoding = responseMode === 'encoded' ? 'gzip' : 'identity';
        const responseHeaders = { 'content-length': String(responseMode === 'retry-limit' ? bytes.length - offset : rangedBody.length), 'content-range': `bytes ${start}-${bytes.length - 1}/${total}`, etag: returnedEtag, 'content-encoding': encoding };
        if (responseMode === 'no-etag') delete responseHeaders.etag;
        return new Response(new ReadableStream({ start(controller) { controller.enqueue(rangedBody); controller.close(); } }), {
          status: 206,
          headers: responseHeaders,
        });
      }
    }
    const stream = new ReadableStream({
      pull(controller) {
        if (sent >= objectChunks.length) { controller.close(); return; }
        controller.enqueue(new Uint8Array(objectChunks[sent++]));
      },
    }, { highWaterMark: 0 });
    return new Response(stream, { status: 200, headers: { 'content-length': String(objectChunks.reduce((sum, chunk) => sum + chunk.length, 0)), etag: '"fixture-etag"' } });
  };
  const loader = new V2CtrFragmentLoader({ playbackInfo: info, masterKey: new Uint8Array(masterKey), requestOptions: async request => { assert.equal(request.purpose, RequestPurpose.SEGMENT); return {}; } });
  try {
    const result = await new Promise((resolve, reject) => loader.load(
      { url: 'https://cdn.example.test/media/000000000000002a/7/720/version-test/abc-00000.m4s?sig=keep', frag: { level: 0, sn: 0 } },
      {},
      {
        onProgress: (_stats, _context, data) => onProgress(new Uint8Array(data), sent),
        onSuccess: (...args) => resolve(args),
        onError: response => reject(new Error(response.text)),
        onAbort: () => reject(new Error('unexpected abort')),
      },
    ));
    return { requests, result, sent };
  } finally {
    loader.destroy();
    globalThis.fetch = originalFetch;
  }
}

const emitted = [];
const success = await runObject(wireChunks, (fragment, chunksSent) => emitted.push({ fragment: Buffer.from(fragment), chunksSent }));
assert.deepEqual(emitted.map(item => item.fragment), [firstClear, secondClear]);
assert.equal(emitted[0].chunksSent, 2, 'the first complete MP4 unit must be emitted before the final record is read');
assert.equal(success.requests.length, 1);
assert.equal(success.result[1].aborted, false, 'Destroying a completed hls.js loader must not mark its fragment as aborted');
assert.equal(success.requests[0].url, 'https://cdn.example.test/media/000000000000002a/7/720/version-test/abc-00000.m4s?sig=keep');
assert.equal(success.requests.some(request => request.url.endsWith('.json')), false);
assert.equal(success.result[0].data.byteLength, 0, 'MSE payload is delivered only through complete progressive media-unit callbacks');

const corruptedRecords = encrypted.recordChunks.map(chunk => Buffer.from(chunk));
corruptedRecords[0][24] ^= 1;
const failedAppends = [];
await assert.rejects(runObject([wireChunks[0], ...corruptedRecords], fragment => failedAppends.push(fragment)), /authentication failed/);
assert.equal(failedAppends.length, 0, 'an unauthenticated record must not produce a media append');

const resumedAppends = [];
const resumed = await runObject(wireChunks, fragment => resumedAppends.push(Buffer.from(fragment)), 'valid');
const expectedResumeOffset = 40 + encrypted.recordChunks[0].length;
assert.deepEqual(resumed.requests.map(request => request.url), [
  'https://cdn.example.test/media/000000000000002a/7/720/version-test/abc-00000.m4s?sig=keep',
  'https://cdn.example.test/media/000000000000002a/7/720/version-test/abc-00000.m4s?sig=keep',
]);
assert.equal(new Headers(resumed.requests[1].init.headers).get('range'), `bytes=${expectedResumeOffset}-`);
assert.equal(new Headers(resumed.requests[1].init.headers).get('if-range'), '"v2-range-fixture"');
assert.deepEqual(resumedAppends, [firstClear, secondClear]);

for (const invalid of ['bad-etag', 'bad-range']) {
  await assert.rejects(runObject(wireChunks, () => {}, invalid), /Range resume response did not match/);
}
for (const invalid of ['bad-total', 'encoded']) {
  await assert.rejects(runObject(wireChunks, () => {}, invalid), /Range resume response did not match/);
}
await assert.rejects(runObject(wireChunks, () => {}, 'no-etag'), /Cannot resume media without a strong ETag and known object length/);
await assert.rejects(runObject(wireChunks, () => {}, 'range-ignored'), /Range resume response did not match/);
await assert.rejects(runObject(wireChunks, () => {}, 'range-unsatisfied'), /Range request was rejected with HTTP 416/);
await assert.rejects(runObject(wireChunks, () => {}, 'auth-denied'), /Media authorization failed with HTTP 403/);
await assert.rejects(runObject(wireChunks, () => {}, 'retry-limit'), /Range resumption limit exceeded/);

console.log('CTR/HMAC V2 loader streams authenticated MP4 units without sidecars and fails closed on tampering.');

// --- Phase 3: Single-file bounded BYTERANGE, initSegment, B10/B14, B11/B16 ---

// 1. B14 validation matrix
assert.equal(validateMaxIncompleteMediaUnitBytes(undefined), MediaUnitBuffer.DEFAULT_MAX_INCOMPLETE_BYTES);
assert.equal(validateMaxIncompleteMediaUnitBytes(MediaUnitBuffer.MAXIMUM_INCOMPLETE_BYTES), MediaUnitBuffer.MAXIMUM_INCOMPLETE_BYTES);
for (const bad of [0, -1, 1.5, MediaUnitBuffer.MAXIMUM_INCOMPLETE_BYTES + 1, NaN, Infinity, '16777216']) {
  assert.throws(() => validateMaxIncompleteMediaUnitBytes(bad), RangeError);
}

// 2. B2: 0/0 defaults to multi-file (no Range header); malformed bounds issue zero fetches
{
  const reqs = [];
  globalThis.fetch = async (url, init) => {
    reqs.push({ url: String(url), headers: new Headers(init.headers) });
    return new Response(new ReadableStream({ start(c) { c.enqueue(new Uint8Array(encrypted.object)); c.close(); } }), {
      status: 200,
      headers: { 'content-length': String(encrypted.object.length), etag: '"zero-zero"' },
    });
  };
  const loader = new V2CtrFragmentLoader({ playbackInfo: info, masterKey: new Uint8Array(masterKey) });
  try {
    await new Promise((resolve, reject) => loader.load(
      { url: 'https://cdn.example.test/media/legacy.m4s', rangeStart: 0, rangeEnd: 0, frag: { level: 0, sn: 0 } },
      {},
      { onProgress: () => {}, onSuccess: resolve, onError: e => reject(new Error(e.text)), onAbort: () => reject(new Error('abort')) },
    ));
    assert.equal(reqs.length, 1);
    assert.equal(reqs[0].headers.get('range'), null, '0/0 must behave as legacy multi-file without Range');
  } finally {
    loader.destroy();
    globalThis.fetch = originalFetch;
  }

  for (const badBounds of [
    { rangeStart: 0 },
    { rangeEnd: 100 },
    { rangeStart: -1, rangeEnd: 100 },
    { rangeStart: 10, rangeEnd: 10 },
    { rangeStart: 20, rangeEnd: 10 },
    { rangeStart: 0.5, rangeEnd: 100 },
    { rangeStart: 0, rangeEnd: Number.MAX_SAFE_INTEGER + 1 },
  ]) {
    let fetchCalls = 0;
    globalThis.fetch = async () => { fetchCalls += 1; throw new Error('must not fetch'); };
    const badLoader = new V2CtrFragmentLoader({ playbackInfo: info, masterKey: new Uint8Array(masterKey) });
    try {
      await assert.rejects(
        new Promise((resolve, reject) => badLoader.load(
          { url: 'https://cdn.example.test/media/bad.m4s', ...badBounds, frag: { level: 0, sn: 0 } },
          {},
          { onProgress: () => {}, onSuccess: resolve, onError: e => reject(new Error(e.text)), onAbort: () => reject(new Error('abort')) },
        )),
        /PLAYER_SEGMENT_RANGE_INVALID/,
      );
      assert.equal(fetchCalls, 0, 'malformed range bounds must trigger zero fetches');
    } finally {
      badLoader.destroy();
      globalThis.fetch = originalFetch;
    }
  }
}

// 3. Single-file stream.m4s containing encrypted init + seg1 + seg2
const initClear = Buffer.concat([
  box('ftyp', Buffer.concat([Buffer.from('isom', 'ascii'), Buffer.from([0, 0, 2, 0]), Buffer.from('isomiso6', 'ascii')])),
  box('moov', box('trak', box('mdia', Buffer.alloc(8)))),
]);
const encInit = makeObject(initClear, 65535);
const encSeg = encrypted;
const singleStream = Buffer.concat([encInit.object, encSeg.object]);
const initStart = 0;
const initEnd = encInit.object.length;
const segStart = initEnd;
const segEnd = singleStream.length;

const sharedVersions = new Map();
const singleFileUrl1 = 'https://cdn.example.test/media/000000000000002a/7/r1/h264/720/stream.m4s?sig=one';
const singleFileUrl2 = 'https://cdn.example.test/media/000000000000002a/7/r1/h264/720/stream.m4s?sig=two';

async function runBoundedSlice({ url, start, end, sn, etag = '"single-etag-v1"', objectVersions = sharedVersions, resolveMediaObjectId = null, interruptTwice = false }) {
  const reqs = [];
  globalThis.fetch = async (reqUrl, init) => {
    const reqHeaders = new Headers(init.headers);
    reqs.push({ url: String(reqUrl), headers: reqHeaders });
    const rangeHeader = reqHeaders.get('range') || '';
    const match = /^bytes=(\d+)-(\d+)$/.exec(rangeHeader);
    assert.ok(match, `expected bounded Range header, got "${rangeHeader}"`);
    const rStart = Number(match[1]);
    const rEnd = Number(match[2]);
    let slice = singleStream.subarray(rStart, rEnd + 1);
    const fullLen = slice.length;
    if (interruptTwice && reqs.length <= 2) {
      // Truncate each of the first two responses to force two successive resumptions.
      const cut = reqs.length === 1 ? 40 + encSeg.recordChunks[0].length : 10;
      slice = slice.subarray(0, Math.min(cut, slice.length));
    }
    return new Response(new ReadableStream({ start(c) { c.enqueue(new Uint8Array(slice)); c.close(); } }), {
      status: 206,
      headers: {
        'content-range': `bytes ${rStart}-${rEnd}/${singleStream.length}`,
        'content-length': String(fullLen),
        etag,
        'content-encoding': 'identity',
      },
    });
  };
  const progress = [];
  const loader = new V2CtrFragmentLoader({
    playbackInfo: info,
    masterKey: new Uint8Array(masterKey),
    objectVersions,
    resolveMediaObjectId,
  });
  try {
    const res = await new Promise((resolve, reject) => loader.load(
      { url, rangeStart: start, rangeEnd: end, frag: { level: 0, sn } },
      {},
      {
        onProgress: (_s, _c, data) => progress.push(Buffer.from(data)),
        onSuccess: payload => resolve(payload),
        onError: e => reject(new Error(e.text)),
        onAbort: () => reject(new Error('unexpected abort')),
      },
    ));
    return { reqs, progress, data: Buffer.from(res.data) };
  } finally {
    loader.destroy();
    globalThis.fetch = originalFetch;
  }
}

// 3a. Encrypted initSegment: no If-Range on initial request, 0 onProgress, full plaintext in onSuccess.data
const initOut = await runBoundedSlice({ url: singleFileUrl1, start: initStart, end: initEnd, sn: 'initSegment' });
assert.equal(initOut.reqs.length, 1);
assert.equal(initOut.reqs[0].headers.get('range'), `bytes=0-${initEnd - 1}`);
assert.equal(initOut.reqs[0].headers.get('if-range'), null, 'initial bounded request must omit If-Range');
assert.equal(initOut.progress.length, 0, 'initSegment must never emit via onProgress');
assert.deepEqual(initOut.data, initClear, 'initSegment must return full verified plaintext via onSuccess.data');

// 3b. Bounded media slice with refreshed signature + two successive resumptions from nonzero offset
const segOut = await runBoundedSlice({ url: singleFileUrl2, start: segStart, end: segEnd, sn: 0, interruptTwice: true });
assert.equal(segOut.reqs.length, 3, 'expected initial bounded fetch + two successive resumptions');
assert.equal(segOut.reqs[0].headers.get('range'), `bytes=${segStart}-${segEnd - 1}`);
assert.equal(segOut.reqs[0].headers.get('if-range'), null);
assert.equal(segOut.reqs[1].headers.get('range'), `bytes=${segStart + 40 + encSeg.recordChunks[0].length}-${segEnd - 1}`);
assert.equal(segOut.reqs[1].headers.get('if-range'), '"single-etag-v1"');
assert.equal(segOut.reqs[2].headers.get('if-range'), '"single-etag-v1"');
assert.deepEqual(segOut.progress, [firstClear, secondClear]);
assert.equal(segOut.data.byteLength, 0);

// 3c. Cross-slice ETag mismatch detected via session objectVersions
await assert.rejects(
  runBoundedSlice({ url: singleFileUrl2, start: segStart, end: segEnd, sn: 1, etag: '"single-etag-v2"' }),
  /PLAYER_SEGMENT_VERSION_MISMATCH/,
);

// 3d. resolveMediaObjectId throw or empty string fails closed
await assert.rejects(
  runBoundedSlice({ url: singleFileUrl1, start: initStart, end: initEnd, sn: 'initSegment', resolveMediaObjectId: () => { throw new Error('boom'); } }),
  /PLAYER_SEGMENT_VERSION_MISMATCH/,
);
await assert.rejects(
  runBoundedSlice({ url: singleFileUrl1, start: initStart, end: initEnd, sn: 'initSegment', resolveMediaObjectId: () => '   ' }),
  /PLAYER_SEGMENT_VERSION_MISMATCH/,
);

// 3e. B21: wrong preamble sequence for requested frag.sn (request 1 with seq 0 slice) fails closed
await assert.rejects(
  runBoundedSlice({ url: singleFileUrl1, start: segStart, end: segEnd, sn: 1 }),
  /PLAYER_RECORD_AUTH_FAILED/,
);

// 3f. B24: bare/unquoted strong ETag rejected
await assert.rejects(
  runBoundedSlice({ url: singleFileUrl1, start: initStart, end: initEnd, sn: 'initSegment', etag: 'bad', objectVersions: new Map() }),
  /PLAYER_SEGMENT_RANGE_INVALID/,
);

// 3g. B22: early EOF after 4 bytes (< magic length) resumes cleanly from logical offset 0
{
  const reqs = [];
  globalThis.fetch = async (reqUrl, init) => {
    const h = new Headers(init.headers);
    reqs.push(h);
    const m = /^bytes=(\d+)-(\d+)$/.exec(h.get('range') || '');
    const rStart = Number(m[1]);
    const rEnd = Number(m[2]);
    let body = singleStream.subarray(rStart, rEnd + 1);
    const fullLen = body.length;
    if (reqs.length === 1) body = body.subarray(0, 4);
    return new Response(new ReadableStream({ start(c) { c.enqueue(new Uint8Array(body)); c.close(); } }), {
      status: 206,
      headers: {
        'content-range': `bytes ${rStart}-${rEnd}/${singleStream.length}`,
        'content-length': String(fullLen),
        etag: '"b22-etag"',
        'content-encoding': 'identity',
      },
    });
  };
  const b22Loader = new V2CtrFragmentLoader({ playbackInfo: info, masterKey: new Uint8Array(masterKey), objectVersions: new Map() });
  try {
    const payload = await new Promise((resolve, reject) => b22Loader.load(
      { url: singleFileUrl1, rangeStart: initStart, rangeEnd: initEnd, frag: { level: 0, sn: 'initSegment' } },
      {},
      { onProgress: () => {}, onSuccess: resolve, onError: e => reject(new Error(e.text)), onAbort: () => reject(new Error('abort')) },
    ));
    assert.equal(reqs.length, 2, 'early EOF at 4 bytes must resume once from offset 0');
    assert.equal(reqs[1].get('range'), `bytes=0-${initEnd - 1}`);
    assert.deepEqual(Buffer.from(payload.data), initClear);
  } finally {
    b22Loader.destroy();
    globalThis.fetch = originalFetch;
  }
}

// 3h. B23: rejected 200 response actively cancels unlocked response body
{
  let cancelled = 0;
  globalThis.fetch = async () => new Response(new ReadableStream({
    start() {},
    cancel() { cancelled += 1; },
  }), { status: 200, headers: { 'content-length': String(singleStream.length), etag: '"b23-etag"' } });
  const b23Loader = new V2CtrFragmentLoader({ playbackInfo: info, masterKey: new Uint8Array(masterKey), objectVersions: new Map() });
  try {
    await assert.rejects(
      new Promise((resolve, reject) => b23Loader.load(
        { url: singleFileUrl1, rangeStart: initStart, rangeEnd: initEnd, frag: { level: 0, sn: 'initSegment' } },
        {},
        { onProgress: () => {}, onSuccess: resolve, onError: e => reject(new Error(e.text)), onAbort: () => reject(new Error('abort')) },
      )),
      /PLAYER_SEGMENT_RANGE_INVALID/,
    );
    assert.equal(cancelled, 1, 'rejected response body must be cancelled');
  } finally {
    b23Loader.destroy();
    globalThis.fetch = originalFetch;
  }
}

// 3i. B25 + B26: tiny maxIncompleteMediaUnitBytes (64 B) must NOT reject valid init; media overflow reports PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED
{
  globalThis.fetch = async (_u, init) => {
    const m = /^bytes=(\d+)-(\d+)$/.exec(new Headers(init.headers).get('range') || '');
    const rStart = Number(m[1]);
    const rEnd = Number(m[2]);
    const body = singleStream.subarray(rStart, rEnd + 1);
    return new Response(new ReadableStream({ start(c) { c.enqueue(new Uint8Array(body)); c.close(); } }), {
      status: 206,
      headers: { 'content-range': `bytes ${rStart}-${rEnd}/${singleStream.length}`, 'content-length': String(body.length), etag: '"b25-etag"', 'content-encoding': 'identity' },
    });
  };
  const sharedB25 = new Map();
  const initB25 = new V2CtrFragmentLoader({ playbackInfo: info, masterKey: new Uint8Array(masterKey), objectVersions: sharedB25, maxIncompleteMediaUnitBytes: 64 });
  try {
    const res = await new Promise((resolve, reject) => initB25.load(
      { url: singleFileUrl1, rangeStart: initStart, rangeEnd: initEnd, frag: { level: 0, sn: 'initSegment' } },
      {},
      { onProgress: () => {}, onSuccess: resolve, onError: e => reject(new Error(e.text)), onAbort: () => reject(new Error('abort')) },
    ));
    assert.deepEqual(Buffer.from(res.data), initClear, 'small maxIncompleteMediaUnitBytes must not reject valid init');
  } finally {
    initB25.destroy();
  }
  // Use an incomplete moof+mdat that spans past record 0 (> 64 B incomplete remainder).
  const splitMediaClear = Buffer.concat([box('moof', Buffer.alloc(0)), box('mdat', Buffer.alloc(70000, 0x42))]);
  const splitMediaObj = makeObject(splitMediaClear, 0);
  globalThis.fetch = async (_u, init) => {
    const m = /^bytes=(\d+)-(\d+)$/.exec(new Headers(init.headers).get('range') || '');
    const rStart = Number(m[1]);
    const rEnd = Number(m[2]);
    const body = splitMediaObj.object.subarray(rStart, rEnd + 1);
    return new Response(new ReadableStream({ start(c) { c.enqueue(new Uint8Array(body)); c.close(); } }), {
      status: 206,
      headers: { 'content-range': `bytes ${rStart}-${rEnd}/${splitMediaObj.object.length}`, 'content-length': String(body.length), etag: '"b25-media-etag"', 'content-encoding': 'identity' },
    });
  };
  const mediaB25 = new V2CtrFragmentLoader({ playbackInfo: info, masterKey: new Uint8Array(masterKey), objectVersions: new Map(), maxIncompleteMediaUnitBytes: 64 });
  try {
    await assert.rejects(
      new Promise((resolve, reject) => mediaB25.load(
        { url: singleFileUrl1, rangeStart: 0, rangeEnd: splitMediaObj.object.length, frag: { level: 0, sn: 0 } },
        {},
        { onProgress: () => {}, onSuccess: resolve, onError: e => reject(new Error(e.text)), onAbort: () => reject(new Error('abort')) },
      )),
      /PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED/,
    );
  } finally {
    mediaB25.destroy();
    globalThis.fetch = originalFetch;
  }
}

// 4. B34: independent whole-segment compatibility budget when onProgress is omitted
{
  assert.equal(validateMaxBufferedSegmentBytes(undefined), MediaUnitBuffer.DEFAULT_MAX_SEGMENT_BYTES);
  assert.equal(validateMaxBufferedSegmentBytes(1), 1);
  assert.equal(validateMaxBufferedSegmentBytes(MediaUnitBuffer.MAXIMUM_SEGMENT_BYTES), MediaUnitBuffer.MAXIMUM_SEGMENT_BYTES);
  for (const bad of [0, -1, 1.5, NaN, Infinity, MediaUnitBuffer.MAXIMUM_SEGMENT_BYTES + 1]) {
    assert.throws(() => validateMaxBufferedSegmentBytes(bad), RangeError);
  }

  // Ten tiny 200-byte moof/mdat units (total 2000 bytes), each far below maxIncompleteMediaUnitBytes (4096).
  const tinyUnit = Buffer.concat([box('moof', Buffer.alloc(10, 1)), box('mdat', Buffer.alloc(174, 2))]);
  assert.equal(tinyUnit.length, 200);
  const multiUnitClear = Buffer.concat(Array.from({ length: 10 }, () => tinyUnit));
  let multiUnitObj = makeObject(multiUnitClear, 0);
  const originalFetch = globalThis.fetch;

  async function runWholeSegment(isSingle, { maxBufferedSegmentBytes, maxIncompleteMediaUnitBytes, truncateAt = null, abortAfterFirstChunk = false }) {
    let requestIndex = 0;
    const seenIfRange = [];
    globalThis.fetch = async (_u, init) => {
      requestIndex += 1;
      const headersIn = new Headers(init.headers);
      seenIfRange.push(headersIn.get('if-range'));
      const rangeHeader = headersIn.get('range');
      let rStart = 0;
      let rEnd = multiUnitObj.object.length - 1;
      if (rangeHeader) {
        const m = /^bytes=(\d+)-(\d*)$/.exec(rangeHeader);
        rStart = Number(m[1]);
        rEnd = m[2] ? Number(m[2]) : multiUnitObj.object.length - 1;
      }
      const status = (isSingle || rangeHeader) ? 206 : 200;
      const fullSlice = multiUnitObj.object.subarray(rStart, rEnd + 1);
      const emitEnd = (truncateAt !== null && requestIndex === 1) ? Math.min(truncateAt, fullSlice.length) : fullSlice.length;
      const respHeaders = {
        'content-length': String(fullSlice.length),
        etag: '"b34-etag"',
        'content-encoding': 'identity',
      };
      if (status === 206) {
        respHeaders['content-range'] = `bytes ${rStart}-${rEnd}/${multiUnitObj.object.length}`;
      }
      return new Response(new ReadableStream({
        start(c) {
          for (let pos = 0; pos < emitEnd; pos += 65536) {
            c.enqueue(fullSlice.subarray(pos, Math.min(emitEnd, pos + 65536)));
          }
          if (abortAfterFirstChunk) {
            init.signal?.addEventListener('abort', () => {
              try { c.error(new DOMException('Aborted', 'AbortError')); } catch {}
            }, { once: true });
            return;
          }
          c.close();
        },
      }), { status, headers: respHeaders });
    };

    const loader = new V2CtrFragmentLoader({
      playbackInfo: info,
      masterKey: new Uint8Array(masterKey),
      objectVersions: new Map(),
      maxIncompleteMediaUnitBytes,
      maxBufferedSegmentBytes,
    });
    const ctx = isSingle
      ? { url: 'https://cdn.example/b34/stream.m4s', rangeStart: 0, rangeEnd: multiUnitObj.object.length, frag: { level: 0, sn: 0 } }
      : { url: 'https://cdn.example/b34/seg-00000.m4s', frag: { level: 0, sn: 0 } };
    try {
      const outcome = await new Promise((resolve, reject) => {
        loader.load(ctx, {}, {
          // Intentionally omit onProgress to exercise whole-segment compatibility mode.
          onSuccess: res => resolve({ kind: 'success', data: Buffer.from(res.data), requests: requestIndex, seenIfRange }),
          onError: e => reject(new Error(e.text)),
          onAbort: () => resolve({ kind: 'abort', requests: requestIndex, seenIfRange }),
        });
        if (abortAfterFirstChunk) {
          setTimeout(() => loader.abort(), 10);
        }
      });
      return outcome;
    } finally {
      loader.destroy();
    }
  }

  try {
    for (const isSingle of [false, true]) {
      // Exact limit succeeds and returns identical plaintext.
      const exact = await runWholeSegment(isSingle, { maxBufferedSegmentBytes: multiUnitClear.length });
      assert.equal(exact.kind, 'success');
      assert.deepEqual(exact.data, multiUnitClear);

      // Overflow by 1 byte with many small units fails closed with capacity error.
      await assert.rejects(
        runWholeSegment(isSingle, { maxBufferedSegmentBytes: multiUnitClear.length - 1, maxIncompleteMediaUnitBytes: 4096 }),
        /PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED/,
      );

      // Resumption under compatibility mode succeeds with If-Range on retry.
      const resumed = await runWholeSegment(isSingle, { maxBufferedSegmentBytes: multiUnitClear.length, truncateAt: 400 });
      assert.equal(resumed.kind, 'success');
      assert.equal(resumed.requests, 2);
      assert.equal(resumed.seenIfRange[0], null);
      assert.equal(resumed.seenIfRange[1], '"b34-etag"');
      assert.deepEqual(resumed.data, multiUnitClear);

      // Cancellation aborts cleanly without invoking onSuccess.
      const aborted = await runWholeSegment(isSingle, { maxBufferedSegmentBytes: multiUnitClear.length, abortAfterFirstChunk: true });
      assert.equal(aborted.kind, 'abort');
    }
    for (const type of ['free', 'mdat', 'moof']) {
      multiUnitObj = makeObject(box(type, Buffer.alloc(0)));
      for (const single of [true, false]) await assert.rejects(runWholeSegment(single, {}), /PLAYER_MP4_INVALID/);
    }
    // The incomplete limit applies after draining each authenticated record.
    const limit = 2 * 1024 ** 2;
    const unit = bytes => Buffer.concat([box('moof', Buffer.alloc(0)), box('mdat', Buffer.alloc(bytes - 16))]);
    for (const length of [limit, limit + 65536, limit + 65537]) {
      const clear = unit(length);
      multiUnitObj = makeObject(clear);
      for (const single of [true, false]) {
        const load = runWholeSegment(single, { maxIncompleteMediaUnitBytes: limit, maxBufferedSegmentBytes: length });
        if (length > limit + 65536) await assert.rejects(load, /PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED/);
        else assert.deepEqual((await load).data, clear);
      }
    }
    for (const mib of [4, 8, 16]) {
      for (const split of [false, true]) {
        const clear = split ? Buffer.concat(Array(mib).fill(unit(1024 ** 2))) : unit(mib * 1024 ** 2);
        multiUnitObj = makeObject(clear);
        for (const single of [true, false]) {
          assert.deepEqual((await runWholeSegment(single, {})).data, clear);
          const tight = runWholeSegment(single, { maxIncompleteMediaUnitBytes: limit });
          if (split) assert.deepEqual((await tight).data, clear);
          else await assert.rejects(tight, /PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED/);
        }
      }
    }
    if (process.env.V2_LARGE === '1') {
      const clear = Buffer.concat(Array(64).fill(unit(1024 ** 2)));
      multiUnitObj = makeObject(clear);
      for (const single of [true, false]) {
        const result = await runWholeSegment(single, { maxIncompleteMediaUnitBytes: limit });
        assert.deepEqual(result.data, clear);
        await assert.rejects(runWholeSegment(single, { maxIncompleteMediaUnitBytes: limit, maxBufferedSegmentBytes: clear.length - 1 }), /PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED/);
      }
    }
  } finally {
    globalThis.fetch = originalFetch;
  }
}

console.log('CTR/HMAC V2 single-file BYTERANGE, initSegment, B10/B14, B11/B16, B21-B26, and B34 checks passed.');
