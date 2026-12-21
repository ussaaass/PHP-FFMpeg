import assert from 'node:assert/strict';
import { mkdtemp, open, rm } from 'node:fs/promises';
import { randomBytes } from 'node:crypto';
import { setTimeout as delay } from 'node:timers/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { serveStreamingMedia } from './streaming-range-server.mjs';

const tempDir = await mkdtemp(join(tmpdir(), 'phpffmpeg-streaming-range-'));
const sparsePath = join(tempDir, 'stream-over-4gib.m4s');
const large = process.env.V2_LARGE === '1';
const FILE_SIZE = (large ? 32 : 4) * 1024 ** 3 + 1024 ** 2;
const MID_OFFSET = 2 * 1024 * 1024 * 1024 + 65536;
const TAIL_OFFSET = FILE_SIZE - 512;

const markers = [
  { offset: 0, bytes: Buffer.from('HEAD-MARKER-0001') },
  { offset: MID_OFFSET, bytes: Buffer.from('MID-MARKER-2GIB!') },
  { offset: TAIL_OFFSET, bytes: Buffer.from('TAIL-MARKER-END!') },
];

// Create a sparse file > 4 GiB without writing 4 GiB of zeros.
if (large) {
  for (const gib of [2, 4, 8, 16, 32]) markers.push({ offset: gib * 1024 ** 3 - 32768, bytes: randomBytes(65536) });
}
const handle = await open(sparsePath, 'w+');
try {
  await handle.truncate(FILE_SIZE);
  for (const marker of markers) {
    await handle.write(marker.bytes, 0, marker.bytes.length, marker.offset);
  }
} finally {
  await handle.close();
}

const cache = new Map();
const reads = new Map();
function readRecord(start, end) {
  const key = `${start}-${end}`;
  if (!reads.has(key)) reads.set(key, Promise.withResolvers());
  return reads.get(key);
}
async function closedRead(start, end) {
  const info = await Promise.race([readRecord(start, end).promise, delay(5000, null, { ref: false })]);
  assert.ok(info?.closed, `stream ${start}-${end} did not close`);
  return info;
}
const largeRangeLen = 32 * 1024 * 1024;
const server = createServer(async (req, res) => {
  try {
    await serveStreamingMedia(req, res, sparsePath, {
      cache,
      onBytesRead: info => readRecord(info.start, info.end).resolve(info),
    });
  } catch (err) {
    if (!res.headersSent) {
      res.writeHead(500);
      res.end(err.message);
    }
  }
});

await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
const { port } = server.address();
const baseUrl = `http://127.0.0.1:${port}/stream.m4s`;

try {
  let savedEtag = null;
  // 1. Initial bounded requests (head, >2 GiB middle, >4 GiB tail) without If-Range.
  for (const marker of markers) {
    const end = marker.offset + marker.bytes.length - 1;
    const res = await fetch(baseUrl, { headers: { Range: `bytes=${marker.offset}-${end}` } });
    assert.equal(res.status, 206);
    assert.equal(res.headers.get('content-range'), `bytes ${marker.offset}-${end}/${FILE_SIZE}`);
    assert.equal(res.headers.get('content-length'), String(marker.bytes.length));
    const etag = res.headers.get('etag');
    assert.ok(etag && !etag.startsWith('W/'), 'expected strong ETag');
    if (savedEtag === null) savedEtag = etag;
    else assert.equal(etag, savedEtag, 'ETag must stay stable across slices');
    const body = Buffer.from(await res.arrayBuffer());
    assert.deepEqual(body, marker.bytes);
    assert.equal((await closedRead(marker.offset, end)).bytesRead, marker.bytes.length, 'server must read only the requested slice');
    if (marker.bytes.length === 65536) {
      const start = marker.offset + 33000;
      const resumed = await fetch(baseUrl, { headers: { Range: `bytes=${start}-${end}`, 'If-Range': savedEtag } });
      assert.equal(resumed.status, 206);
      assert.deepEqual(Buffer.from(await resumed.arrayBuffer()), marker.bytes.subarray(33000));
      continue;
    }
  }

  // 2. Two successive resumptions with matching If-Range from nonzero offsets.
  for (const resumeStart of [MID_OFFSET + 4, MID_OFFSET + 8]) {
    const end = MID_OFFSET + markers[1].bytes.length - 1;
    const res = await fetch(baseUrl, {
      headers: { Range: `bytes=${resumeStart}-${end}`, 'If-Range': savedEtag },
    });
    assert.equal(res.status, 206);
    const body = Buffer.from(await res.arrayBuffer());
    assert.deepEqual(body, markers[1].bytes.subarray(resumeStart - MID_OFFSET));
    assert.equal((await closedRead(resumeStart, end)).bytesRead, end - resumeStart + 1);
  }

  // 3. Mismatched If-Range fails with 416.
  const mismatch = await fetch(baseUrl, {
    headers: { Range: `bytes=0-15`, 'If-Range': '"stale-etag"' },
  });
  assert.equal(mismatch.status, 416);

  // 4. Out-of-bounds Range fails with 416.
  const oob = await fetch(baseUrl, { headers: { Range: `bytes=${FILE_SIZE}-${FILE_SIZE + 10}` } });
  assert.equal(oob.status, 416);

  // 5. Concurrent reads: abort a 32 MiB read after its first chunk and verify early stop (B28)
  // while the concurrent tail read completes cleanly.
  const abortController = new AbortController();
  const [abortedEntry, okRes] = await Promise.all([
    (async () => {
      const r = await fetch(baseUrl, {
        headers: { Range: `bytes=${MID_OFFSET}-${MID_OFFSET + largeRangeLen - 1}` },
        signal: abortController.signal,
      });
      const reader = r.body.getReader();
      assert.equal(r.status, 206);
      const first = await reader.read();
      assert.ok(!first.done && first.value.byteLength > 0);
      abortController.abort();
      await reader.cancel().catch(() => {});
      return closedRead(MID_OFFSET, MID_OFFSET + largeRangeLen - 1);
    })(),
    fetch(baseUrl, { headers: { Range: `bytes=${TAIL_OFFSET}-${TAIL_OFFSET + markers[2].bytes.length - 1}` } }).then(async r => ({
      status: r.status,
      body: Buffer.from(await r.arrayBuffer()),
    })),
  ]);
  assert.ok(abortedEntry?.bytesRead > 0, 'expected server read record for aborted 32 MiB request');
  assert.equal(abortedEntry.closed, true);
  assert.ok(abortedEntry.bytesRead < largeRangeLen, `expected early stop (< ${largeRangeLen}), got ${abortedEntry.bytesRead}`);
  assert.equal(okRes.status, 206);
  assert.deepEqual(okRes.body, markers[2].bytes);

  // 6. Verify legacy open-ended Range from tail still works.
  const openTail = await fetch(baseUrl, { headers: { Range: `bytes=${FILE_SIZE - 8}-` } });
  assert.equal(openTail.status, 206);
  assert.equal(openTail.headers.get('content-range'), `bytes ${FILE_SIZE - 8}-${FILE_SIZE - 1}/${FILE_SIZE}`);
  assert.equal((await openTail.arrayBuffer()).byteLength, 8);

  console.log('Streaming Range server tests (>4 GiB sparse file, bounded/open-ended, If-Range, abort isolation) passed.');
} finally {
  server.close();
  await rm(tempDir, { recursive: true, force: true });
}
