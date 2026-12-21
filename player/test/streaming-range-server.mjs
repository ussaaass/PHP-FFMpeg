import { createReadStream } from 'node:fs';
import { stat } from 'node:fs/promises';

/**
 * Compute a stable strong ETag from file metadata without reading or hashing
 * multi-GiB object payloads on every HTTP Range request (B13).
 */
export async function getObjectMetadata(filePath, cache = null) {
  const info = await stat(filePath);
  if (!info.isFile()) {
    const error = new Error('Target path is not a regular file');
    error.code = 'ENOENT';
    throw error;
  }
  const key = `${info.ino}:${info.size}:${Math.trunc(info.mtimeMs)}`;
  const cached = cache?.get(filePath);
  if (cached && cached.key === key) {
    return cached.meta;
  }
  const meta = {
    size: info.size,
    etag: `"${info.size}-${info.ino}-${Math.trunc(info.mtimeMs).toString(16)}"`,
  };
  cache?.set(filePath, { key, meta });
  return meta;
}

/**
 * Parse a single HTTP byte-range header supporting both bounded (`bytes=start-end`)
 * and legacy open-ended (`bytes=start-`) forms.
 */
export function parseSingleByteRange(headerValue, fileSize) {
  if (!headerValue) return null;
  const bounded = /^bytes=(\d+)-(\d+)$/.exec(headerValue.trim());
  if (bounded) {
    const start = Number(bounded[1]);
    const end = Number(bounded[2]);
    if (!Number.isSafeInteger(start) || !Number.isSafeInteger(end) || start > end || start >= fileSize || end >= fileSize) {
      return { invalid: true };
    }
    return { start, end, bounded: true };
  }
  const openEnded = /^bytes=(\d+)-$/.exec(headerValue.trim());
  if (openEnded) {
    const start = Number(openEnded[1]);
    if (!Number.isSafeInteger(start) || start >= fileSize) {
      return { invalid: true };
    }
    return { start, end: fileSize - 1, bounded: false };
  }
  return { invalid: true };
}

/**
 * Stream the requested byte interval (or full file) without `readFile()`,
 * destroying the underlying read stream immediately if the client disconnects.
 *
 * @returns {Promise<{status:number,bytesRead:number,start:number,end:number,size:number}>}
 */
export async function serveStreamingMedia(request, response, filePath, options = {}) {
  const {
    contentType = 'video/iso.segment',
    cache = null,
    maxBytes = null,
    beforeTruncate = null,
    forceStatus = null,
    extraHeaders = {},
    onBytesRead = null,
  } = options;

  const { size, etag } = await getObjectMetadata(filePath, cache);
  const baseHeaders = {
    'content-type': contentType,
    etag,
    'accept-ranges': 'bytes',
    'content-encoding': 'identity',
    'access-control-expose-headers': 'ETag, Content-Range, Content-Encoding',
    ...extraHeaders,
  };

  const rangeHeader = request.headers.range || '';
  const parsed = parseSingleByteRange(rangeHeader, size);
  if (parsed?.invalid) {
    response.writeHead(416, { ...baseHeaders, 'content-range': `bytes */${size}` });
    response.end('Range unsatisfiable');
    return { status: 416, bytesRead: 0, start: 0, end: -1, size };
  }

  const ifRange = request.headers['if-range'];
  if (parsed && ifRange !== undefined && ifRange !== etag) {
    response.writeHead(416, { ...baseHeaders, 'content-range': `bytes */${size}` });
    response.end('If-Range mismatch');
    return { status: 416, bytesRead: 0, start: 0, end: -1, size };
  }

  const status = forceStatus ?? (parsed ? 206 : 200);
  const start = parsed ? parsed.start : 0;
  const end = parsed ? parsed.end : size - 1;
  const declaredLength = end - start + 1;
  const streamEnd = maxBytes !== null ? Math.min(end, start + maxBytes - 1) : end;

  const headers = {
    ...baseHeaders,
    'content-length': String(declaredLength),
  };
  if (status === 206) {
    headers['content-range'] = `bytes ${start}-${end}/${size}`;
  }

  response.writeHead(status, headers);
  if (size === 0 || streamEnd < start) {
    response.end();
    return { status, bytesRead: 0, start, end, size };
  }

  let bytesRead = 0;
  const stream = createReadStream(filePath, { start, end: streamEnd });
  const stopStream = () => {
    if (!stream.destroyed) stream.destroy();
  };
  response.once('close', stopStream);

  await new Promise((resolveDone, rejectDone) => {
    stream.on('data', chunk => {
      bytesRead += chunk.byteLength;
    });
    stream.on('error', err => {
      stopStream();
      if (!response.headersSent) {
        response.writeHead(500);
      }
      if (!response.writableEnded) response.destroy(err);
      rejectDone(err);
    });
    stream.once('close', resolveDone);
    stream.pipe(response, { end: !beforeTruncate });
  });
  response.off('close', stopStream);
  if (beforeTruncate && !response.destroyed) {
    await beforeTruncate();
    response.end();
  }
  onBytesRead?.({ filePath, status, start, end, size, bytesRead, closed: stream.closed });
  return { status, bytesRead, start, end, size };
}
