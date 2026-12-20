import assert from 'node:assert/strict';
import { mkdtemp, open, rm } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { serveStreamingMedia } from './streaming-range-server.mjs';

const tempDir = await mkdtemp(join(tmpdir(), 'phpffmpeg-streaming-range-'));
const sparsePath = join(tempDir, 'stream-over-4gib.m4s');
const FILE_SIZE = 4 * 1024 * 1024 * 1024 + 1024 * 1024; // 4 GiB + 1 MiB
const MID_OFFSET = 2 * 1024 * 1024 * 1024 + 12345;
const TAIL_OFFSET = FILE_SIZE - 512;

const markers = [
  { offset: 0, bytes: Buffer.from('HEAD-MARKER-0001') },
  { offset: MID_OFFSET, bytes: Buffer.from('MID-MARKER-2GIB!') },
  { offset: TAIL_OFFSET, bytes: Buffer.from('TAIL-MARKER-END!') },
];

// Create a sparse file > 4 GiB without writing 4 GiB of zeros.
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
const reads = [];
const server = createServer(async (req, res) => {
  try {
    await serveStreamingMedia(req, res, sparsePath, {
      cache,
      onBytesRead: info => reads.push(info),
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
    assert.equal(reads[reads.length - 1].bytesRead, marker.bytes.length, 'server must read only the requested slice');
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
    assert.equal(reads[reads.length - 1].bytesRead, end - resumeStart + 1);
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
  const largeRangeLen = 32 * 1024 * 1024;
  const abortController = new AbortController();
  const [abortedRes, okRes] = await Promise.allSettled([
    (async () => {
      const r = await fetch(baseUrl, {
        headers: { Range: `bytes=${MID_OFFSET}-${MID_OFFSET + largeRangeLen - 1}` },
        signal: abortController.signal,
      });
      const reader = r.body.getReader();
      await reader.read(); // Read only the first chunk, then abort immediately.
      abortController.abort();
      await reader.cancel().catch(() => {});
      throw new Error('aborted after first chunk');
    })(),
    fetch(baseUrl, { headers: { Range: `bytes=${TAIL_OFFSET}-${TAIL_OFFSET + markers[2].bytes.length - 1}` } }).then(async r => ({
      status: r.status,
      body: Buffer.from(await r.arrayBuffer()),
    })),
  ]);
  await new Promise(resolve => setTimeout(resolve, 100));
  const abortedEntry = reads.find(entry => entry.start === MID_OFFSET && entry.end === MID_OFFSET + largeRangeLen - 1);
  assert.ok(abortedEntry, 'expected server read record for aborted 32 MiB request');
  assert.ok(abortedEntry.bytesRead < largeRangeLen, `expected early stop (< ${largeRangeLen}), got ${abortedEntry.bytesRead}`);
  assert.equal(abortedRes.status, 'rejected');
  assert.equal(okRes.status, 'fulfilled');
  assert.equal(okRes.value.status, 206);
  assert.deepEqual(okRes.value.body, markers[2].bytes);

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
