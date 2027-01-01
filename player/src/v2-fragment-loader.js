import { MediaUnitBuffer, RequestPurpose } from './constants.js';
import { assetIdToBytes } from './playback-info.js';

const PREAMBLE_LENGTH = 40;
const HEADER_LENGTH = 24;
const TAG_LENGTH = 32;
const MAX_RECORD_LENGTH = 65_536;
const INIT_SEGMENT_SEQUENCE = 65535;
const MAGIC = new TextEncoder().encode('PFFHLS2\n');
const MAX_RANGE_RESUMPTIONS = 3;

function strongEtag(value) {
  // B24: require a single quoted strong HTTP entity-tag (reject bare, weak W/, and comma lists).
  if (typeof value !== 'string') return null;
  const trimmed = value.trim();
  return /^"[\x21\x23-\x7e\x80-\xff]*"$/.test(trimmed) ? trimmed : null;
}

function parseContentRange(value) {
  const match = /^bytes (\d+)-(\d+)\/(\d+)$/.exec(value || '');
  if (!match) return null;
  const start = Number(match[1]);
  const end = Number(match[2]);
  const total = Number(match[3]);
  if (![start, end, total].every(Number.isSafeInteger) || start > end || end >= total) return null;
  return { start, end, total };
}

function createStats() {
  return {
    aborted: false, loaded: 0, total: 0, retry: 0, chunkCount: 0, bwEstimate: 0,
    loading: { start: performance.now(), first: 0, end: 0 },
    parsing: { start: 0, end: 0 }, buffering: { start: 0, first: 0, end: 0 },
  };
}

function invalidMp4(message) {
  return Object.assign(new Error(message), { code: 'PLAYER_MP4_INVALID' });
}

function concat(left, right) {
  const output = new Uint8Array(left.length + right.length);
  output.set(left);
  output.set(right, left.length);
  return output;
}

/**
 * Chunked byte queue that avoids repeated full-buffer concat()/slice() copies
 * while waiting for a complete MP4 moof/mdat pair (B10).
 */
class ByteChunkQueue {
  constructor() {
    this.chunks = [];
    this.headOffset = 0;
    this.length = 0;
  }

  push(chunk) {
    if (!chunk?.byteLength) return;
    this.chunks.push(chunk);
    this.length += chunk.byteLength;
  }

  peekByte(index) {
    let remaining = index + this.headOffset;
    for (let i = 0; i < this.chunks.length; i += 1) {
      const chunk = this.chunks[i];
      if (remaining < chunk.byteLength) return chunk[remaining];
      remaining -= chunk.byteLength;
    }
    throw new RangeError('ByteChunkQueue peek out of range');
  }

  peekBytes(index, count) {
    const out = new Uint8Array(count);
    let srcIndex = index + this.headOffset;
    let outPos = 0;
    for (let i = 0; i < this.chunks.length && outPos < count; i += 1) {
      const chunk = this.chunks[i];
      if (srcIndex >= chunk.byteLength) {
        srcIndex -= chunk.byteLength;
        continue;
      }
      const take = Math.min(count - outPos, chunk.byteLength - srcIndex);
      out.set(chunk.subarray(srcIndex, srcIndex + take), outPos);
      outPos += take;
      srcIndex = 0;
    }
    return out;
  }

  peekUint32BE(index) {
    const b = this.peekBytes(index, 4);
    return new DataView(b.buffer, b.byteOffset, 4).getUint32(0, false);
  }

  peekBigUint64BE(index) {
    const b = this.peekBytes(index, 8);
    return new DataView(b.buffer, b.byteOffset, 8).getBigUint64(0, false);
  }

  peekAscii4(index) {
    const b = this.peekBytes(index, 4);
    return String.fromCharCode(b[0], b[1], b[2], b[3]);
  }

  shiftBytes(count) {
    if (count === 0) return new Uint8Array(0);
    const out = new Uint8Array(count);
    let outPos = 0;
    while (outPos < count) {
      const head = this.chunks[0];
      const available = head.byteLength - this.headOffset;
      const take = Math.min(count - outPos, available);
      out.set(head.subarray(this.headOffset, this.headOffset + take), outPos);
      outPos += take;
      this.headOffset += take;
      this.length -= take;
      if (this.headOffset === head.byteLength) {
        this.chunks.shift();
        this.headOffset = 0;
      }
    }
    return out;
  }

  drainCompleteMediaFragments() {
    const fragments = [];
    let scanOffset = 0;
    let fragmentStart = -1;
    let prefixStart = -1;

    while (scanOffset + 8 <= this.length) {
      let size = this.peekUint32BE(scanOffset);
      const type = this.peekAscii4(scanOffset + 4);
      let headerSize = 8;
      if (size === 1) {
        if (scanOffset + 16 > this.length) break;
        const largeSize = this.peekBigUint64BE(scanOffset + 8);
        if (largeSize > BigInt(Number.MAX_SAFE_INTEGER)) throw invalidMp4('MP4 box is too large');
        size = Number(largeSize);
        headerSize = 16;
      }
      if (size < headerSize) throw invalidMp4(`Invalid ${type} MP4 box length`);
      if (scanOffset + size > this.length) break;
      if (type === 'moof') {
        if (fragmentStart !== -1) throw invalidMp4('A new moof arrived before the prior mdat');
        fragmentStart = prefixStart === -1 ? scanOffset : prefixStart;
        prefixStart = -1;
      } else if (type === 'mdat') {
        if (fragmentStart === -1) throw invalidMp4('An mdat arrived without its moof');
        const unitEnd = scanOffset + size;
        // Shift out any leading prefix (already included in fragmentStart) and emit the complete unit.
        if (fragmentStart > 0) {
          this.shiftBytes(fragmentStart);
          scanOffset -= fragmentStart;
          const unitLen = unitEnd - fragmentStart;
          fragments.push(this.shiftBytes(unitLen));
          scanOffset = 0;
        } else {
          fragments.push(this.shiftBytes(unitEnd));
          scanOffset = 0;
        }
        fragmentStart = -1;
        continue;
      } else if ((type === 'styp' || type === 'sidx') && fragmentStart === -1) {
        if (prefixStart === -1) prefixStart = scanOffset;
      } else {
        throw invalidMp4(`Unexpected ${type} box in V2 fMP4 media`);
      }
      scanOffset += size;
    }

    return fragments;
  }
}

function resolveRangeBounds(context) {
  const start = context?.rangeStart;
  const end = context?.rangeEnd;
  const startAbsent = start === undefined || start === null;
  const endAbsent = end === undefined || end === null;
  // hls.js 1.7.3 defaults both rangeStart and rangeEnd to 0 on non-byterange requests.
  if ((startAbsent && endAbsent) || (start === 0 && end === 0)) return null;
  if (startAbsent || endAbsent
    || !Number.isSafeInteger(start)
    || !Number.isSafeInteger(end)
    || start < 0
    || end <= start) {
    throw Object.assign(new RangeError('Invalid byte range bounds in loader context'), { code: 'PLAYER_SEGMENT_RANGE_INVALID' });
  }
  return { start, endExclusive: end, inclusiveEnd: end - 1, length: end - start };
}

function validateInitSegmentBoxes(bytes) {
  let offset = 0;
  let sawFtyp = false;
  let sawMoov = false;
  while (offset < bytes.byteLength) {
    if (offset + 8 > bytes.byteLength) throw Object.assign(new Error('Truncated MP4 box header in init segment'), { code: 'PLAYER_MP4_INVALID' });
    const view = new DataView(bytes.buffer, bytes.byteOffset + offset, Math.min(16, bytes.byteLength - offset));
    let size = view.getUint32(0, false);
    const type = String.fromCharCode(bytes[offset + 4], bytes[offset + 5], bytes[offset + 6], bytes[offset + 7]);
    let headerSize = 8;
    if (size === 1) {
      if (offset + 16 > bytes.byteLength) throw Object.assign(new Error('Truncated 64-bit MP4 box header in init segment'), { code: 'PLAYER_MP4_INVALID' });
      const largeSize = view.getBigUint64(8, false);
      if (largeSize > BigInt(Number.MAX_SAFE_INTEGER)) throw Object.assign(new Error('MP4 box is too large in init segment'), { code: 'PLAYER_MP4_INVALID' });
      size = Number(largeSize);
      headerSize = 16;
    }
    if (size < headerSize || offset + size > bytes.byteLength) throw Object.assign(new Error(`Invalid or truncated ${type} box in init segment`), { code: 'PLAYER_MP4_INVALID' });
    if (type === 'ftyp') sawFtyp = true;
    else if (type === 'moov') sawMoov = true;
    offset += size;
  }
  if (!sawFtyp || !sawMoov) throw invalidMp4('Init segment must contain both ftyp and moov boxes');
}

function defaultObjectId(url) {
  const parsed = new URL(url, globalThis.location?.href || 'http://localhost');
  return `${parsed.origin}${parsed.pathname}`;
}

export function validateMaxIncompleteMediaUnitBytes(value) {
  const resolved = value === undefined ? MediaUnitBuffer.DEFAULT_MAX_INCOMPLETE_BYTES : value;
  if (!Number.isSafeInteger(resolved) || resolved < 1 || resolved > MediaUnitBuffer.MAXIMUM_INCOMPLETE_BYTES) {
    throw new RangeError(`maxIncompleteMediaUnitBytes must be a safe integer from 1 to ${MediaUnitBuffer.MAXIMUM_INCOMPLETE_BYTES}`);
  }
  return resolved;
}

export function validateMaxBufferedSegmentBytes(value) {
  const resolved = value === undefined ? MediaUnitBuffer.DEFAULT_MAX_SEGMENT_BYTES : value;
  if (!Number.isSafeInteger(resolved) || resolved < 1 || resolved > MediaUnitBuffer.MAXIMUM_SEGMENT_BYTES) {
    throw new RangeError(`maxBufferedSegmentBytes must be a safe integer from 1 to ${MediaUnitBuffer.MAXIMUM_SEGMENT_BYTES}`);
  }
  return resolved;
}

function isMagic(bytes) {
  return bytes.length >= MAGIC.length && MAGIC.every((byte, index) => bytes[index] === byte);
}

export class V2CtrFragmentLoader {
  constructor({
    playbackInfo,
    masterKey,
    requestOptions = () => ({}),
    onSegmentAuthenticated = () => {},
    maxIncompleteMediaUnitBytes = MediaUnitBuffer.DEFAULT_MAX_INCOMPLETE_BYTES,
    maxBufferedSegmentBytes = MediaUnitBuffer.DEFAULT_MAX_SEGMENT_BYTES,
    resolveMediaObjectId = null,
    objectVersions = null,
    observation = null,
  }) {
    this.playbackInfo = playbackInfo;
    this.masterKey = masterKey;
    this.requestOptions = requestOptions;
    this.onSegmentAuthenticated = onSegmentAuthenticated;
    this.maxIncompleteMediaUnitBytes = validateMaxIncompleteMediaUnitBytes(maxIncompleteMediaUnitBytes);
    this.maxBufferedSegmentBytes = validateMaxBufferedSegmentBytes(maxBufferedSegmentBytes);
    if (resolveMediaObjectId !== null && typeof resolveMediaObjectId !== 'function') {
      throw new TypeError('resolveMediaObjectId must be a function');
    }
    this.resolveMediaObjectId = resolveMediaObjectId;
    this.objectVersions = objectVersions instanceof Map ? objectVersions : new Map();
    if (observation) this.observation = observation;
    this.abortController = null;
    this.worker = null;
    this.pendingWorkerMessages = new Map();
    this.nextWorkerRequestId = 1;
    this.stats = createStats();
    this.completed = false;
  }

  load(context, config, callbacks) {
    if (this.abortController) throw new Error('Use a new loader for each fragment');
    this.context = context;
    this.callbacks = callbacks;
    this.abortController = new AbortController();
    this.completed = false;
    Object.assign(this.stats, createStats());
    // Both deadlines start here. Range resumptions must not reset the total budget.
    const deadline = ms => Number.isFinite(ms) && ms > 0 && ms <= 0x7fffffff
      ? setTimeout(() => {
        // hls.js reads this field synchronously when constructing its timeout error.
        config.timeout = ms;
        this.cancel(true);
      }, ms) : null;
    this.firstTimer = deadline(config?.loadPolicy?.maxTimeToFirstByteMs);
    this.loadTimer = deadline(config?.loadPolicy?.maxLoadTimeMs ?? config?.timeout);
    this.run(context, callbacks).catch(error => {
      if (!this.finish()) return;
      const errorCode = error.code || (
        /authentication failed/i.test(error.message || '') ? 'PLAYER_RECORD_AUTH_FAILED'
          : 'PLAYER_SEGMENT_NETWORK_FAILED'
      );
      callbacks.onError?.({ code: Number.isInteger(error.status) ? error.status : 0, text: `${errorCode}: ${error.message || 'V2 media load failed'}` }, context, null, this.stats);
    });
  }

  async run(context, callbacks) {
    const { signal } = this.abortController;
    // Reject malformed range bounds before issuing any network request (B2).
    const rangeBounds = resolveRangeBounds(context);
    const isBounded = rangeBounds !== null;
    const isInitSegment = context.frag?.sn === 'initSegment';
    let objectId;
    try {
      objectId = this.resolveMediaObjectId ? this.resolveMediaObjectId(context.url) : defaultObjectId(context.url);
    } catch (error) {
      throw Object.assign(new Error('resolveMediaObjectId threw an error'), { code: 'PLAYER_SEGMENT_VERSION_MISMATCH', cause: error });
    }
    if (typeof objectId !== 'string' || objectId.trim() === '') {
      throw Object.assign(new Error('resolveMediaObjectId must return a non-empty string'), { code: 'PLAYER_SEGMENT_VERSION_MISMATCH' });
    }

    let response;
    let verifiedOffset = 0;
    let totalLength = isBounded ? rangeBounds.length : null;
    let objectLength = null;
    let etag = null;
    let resumeCount = 0;
    let sniff = new Uint8Array(0);
    let mode = null;
    const clearParts = [];
    let pending = new Uint8Array(0);
    const mediaQueue = new ByteChunkQueue();
    const initClearParts = [];
    let initClearLength = 0;
    const completedMediaParts = !isInitSegment && typeof callbacks.onProgress !== 'function' ? [] : null;
    let completedMediaLength = 0;
    let preamble = null;
    let recordCount = 0;
    let mediaFragmentCount = 0;
    let sawFinal = false;
    let complete = false;

    while (!complete) {
      const headers = new Headers();
      const requestUrl = context.url;
      const requestOptions = await this.getRequestOptions(requestUrl, RequestPurpose.SEGMENT, context);
      if (signal.aborted) return;
      const suppliedHeaders = new Headers(requestOptions.headers || {});
      for (const [name, value] of suppliedHeaders) headers.set(name, value);
      if (isBounded) {
        const rangeStart = rangeBounds.start + verifiedOffset;
        headers.set('Range', `bytes=${rangeStart}-${rangeBounds.inclusiveEnd}`);
        if (resumeCount > 0) headers.set('If-Range', etag);
        else headers.delete('If-Range');
      } else if (resumeCount > 0) {
        headers.set('Range', `bytes=${verifiedOffset}-`);
        headers.set('If-Range', etag);
      }
      try {
        const pending = fetch(requestUrl, { ...requestOptions, headers, method: 'GET', signal: this.abortController.signal, cache: 'no-store' });
        this.observation?.request(context.frag);
        response = await pending;
      } catch (error) {
        if (this.abortController.signal.aborted) throw error;
        if (resumeCount > 0 && resumeCount < MAX_RANGE_RESUMPTIONS && etag && totalLength && verifiedOffset < totalLength) {
          resumeCount += 1;
          continue;
        }
        throw Object.assign(new Error('Media request failed before a complete object response'), { code: 'PLAYER_SEGMENT_NETWORK_FAILED', cause: error });
      }
      const cancelBody = () => response?.body?.cancel?.().catch(() => {});
      if (signal.aborted) {
        await cancelBody();
        return;
      }
      if (response.status === 401 || response.status === 403) {
        await cancelBody();
        throw Object.assign(new Error(`Media authorization failed with HTTP ${response.status}`), { status: response.status, code: 'PLAYER_SEGMENT_AUTHORIZATION_FAILED' });
      }
      if (response.status === 416) {
        await cancelBody();
        throw Object.assign(new Error('Range request was rejected with HTTP 416'), { status: 416, code: 'PLAYER_SEGMENT_RANGE_INVALID' });
      }

      const contentEncoding = (response.headers.get('content-encoding') || 'identity').toLowerCase();

      if (isBounded) {
        const range = parseContentRange(response.headers.get('content-range'));
        const rawLength = response.headers.get('content-length');
        const responseLength = rawLength !== null && /^\d+$/.test(rawLength) ? Number(rawLength) : NaN;
        const responseEtag = strongEtag(response.headers.get('etag'));
        const expectedStart = rangeBounds.start + verifiedOffset;
        const expectedLen = rangeBounds.length - verifiedOffset;
        if (response.status !== 206 || !range || range.start !== expectedStart || range.end !== rangeBounds.inclusiveEnd || responseLength !== expectedLen || !responseEtag || contentEncoding !== 'identity') {
          await cancelBody();
          throw Object.assign(new Error('Bounded Range response did not match requested slice, strong ETag, encoding, or Content-Length'), {
            code: resumeCount > 0 ? 'PLAYER_SEGMENT_VERSION_MISMATCH' : 'PLAYER_SEGMENT_RANGE_INVALID',
            status: response.status,
          });
        }
        const recorded = this.objectVersions.get(objectId);
        if (recorded) {
          if (recorded.etag !== responseEtag || recorded.objectLength !== range.total) {
            await cancelBody();
            throw Object.assign(new Error('Immutable physical object version changed across byte-range requests'), { code: 'PLAYER_SEGMENT_VERSION_MISMATCH', status: response.status });
          }
        } else {
          this.objectVersions.set(objectId, { etag: responseEtag, objectLength: range.total });
        }
        if (resumeCount > 0 && (responseEtag !== etag || range.total !== objectLength)) {
          await cancelBody();
          throw Object.assign(new Error('Range resume response did not match the original object, ETag, or total length'), { code: 'PLAYER_SEGMENT_VERSION_MISMATCH', status: response.status });
        }
        etag = responseEtag;
        objectLength = range.total;
        totalLength = rangeBounds.length;
        this.stats.total = rangeBounds.length;
      } else if (resumeCount === 0) {
        if (response.status !== 200 && response.status !== 206) {
          await cancelBody();
          throw Object.assign(new Error(`Media request failed with HTTP ${response.status}`), { status: response.status });
        }
        etag = strongEtag(response.headers.get('etag'));
        const rawLength = response.headers.get('content-length');
        const parsedLength = rawLength !== null && /^\d+$/.test(rawLength) ? Number(rawLength) : NaN;
        totalLength = Number.isSafeInteger(parsedLength) && parsedLength > 0 ? parsedLength : null;
        if (response.status === 206) {
          const range = parseContentRange(response.headers.get('content-range'));
          if (!range || range.start !== 0 || (totalLength !== null && totalLength !== range.total) || parsedLength !== range.end + 1) {
            await cancelBody();
            throw Object.assign(new Error('Initial partial response has an invalid Content-Range'), { code: 'PLAYER_SEGMENT_RANGE_INVALID' });
          }
          totalLength = range.total;
        }
        if (contentEncoding !== 'identity') {
          await cancelBody();
          throw Object.assign(new Error('Encoded media responses cannot be parsed or resumed by byte offset'), { code: 'PLAYER_SEGMENT_RANGE_INVALID' });
        }
        this.stats.total = totalLength || 0;
      } else {
        const range = parseContentRange(response.headers.get('content-range'));
        const rangeLength = Number(response.headers.get('content-length'));
        const responseEtag = strongEtag(response.headers.get('etag'));
        if (response.status !== 206 || !range || range.start !== verifiedOffset || range.end !== totalLength - 1 || range.total !== totalLength || rangeLength !== range.end - range.start + 1 || responseEtag !== etag || contentEncoding !== 'identity') {
          await cancelBody();
          throw Object.assign(new Error('Range resume response did not match the original object, ETag, encoding, or Content-Range'), { code: 'PLAYER_SEGMENT_VERSION_MISMATCH', status: response.status });
        }
      }

      const reader = response.body?.getReader?.();
      if (!reader) throw new Error('CTR/HMAC V2 requires a streaming response body');
      this.reader = reader;
      let responseBytes = 0;
      const responseStart = resumeCount === 0 ? 0 : verifiedOffset;
      let transportInterrupted = false;
      let readerError = false;
      try {
        while (true) {
          let chunk;
          try { chunk = await reader.read(); } catch (error) { transportInterrupted = true; break; }
          if (signal.aborted) return;
          if (chunk.done) break;
          const value = chunk.value;
          if (!value?.byteLength) continue;
          responseBytes += value.byteLength;
          this.stats.loaded = verifiedOffset + (mode === 'v2' ? pending.length : responseBytes);
          if (!this.stats.loading.first) {
            clearTimeout(this.firstTimer);
            this.stats.loading.first = performance.now();
          }
          if (mode === null) {
            sniff = concat(sniff, value);
            if (sniff.length < MAGIC.length) continue;
            if (isMagic(sniff)) {
              mode = 'v2';
              pending = sniff;
              sniff = new Uint8Array(0);
            } else {
              if (isBounded || !isInitSegment) throw Object.assign(new Error('Expected CTR/HMAC V2 format'), { code: 'PLAYER_RECORD_AUTH_FAILED' });
              mode = 'clear';
            }
          } else if (mode === 'v2') {
            if (sawFinal) throw new Error('Data received after the authenticated FINAL record');
            pending = concat(pending, value);
          }
          if (mode === 'clear') {
            if (Math.max(totalLength ?? 0, responseBytes) > MediaUnitBuffer.DEFAULT_MAX_INIT_BYTES) {
              throw Object.assign(new Error('Clear init exceeded its byte limit'), { code: 'PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED' });
            }
            clearParts.push(sniff.length ? sniff : value.slice());
            sniff = new Uint8Array(0);
            continue;
          }
          this.stats.loaded = verifiedOffset + pending.length;

          if (!preamble && pending.length >= PREAMBLE_LENGTH) {
            preamble = pending.slice(0, PREAMBLE_LENGTH);
            this.validatePreamble(preamble, isBounded, isInitSegment, context);
            verifiedOffset = PREAMBLE_LENGTH;
            pending = pending.slice(PREAMBLE_LENGTH);
            this.stats.parsing.start = performance.now();
            await this.initializeWorker(preamble);
            if (signal.aborted) return;
          }
          while (preamble && pending.length >= HEADER_LENGTH) {
            const view = new DataView(pending.buffer, pending.byteOffset, pending.byteLength);
            const sequence = view.getUint32(0, false);
            const lengthAndFlags = view.getUint32(20, false);
            const clearLength = lengthAndFlags & 0x7fffffff;
            if (clearLength < 1 || clearLength > MAX_RECORD_LENGTH) throw new Error(`Invalid V2 record length at sequence ${sequence}`);
            const recordLength = HEADER_LENGTH + clearLength + TAG_LENGTH;
            if (pending.length < recordLength) break;
            const record = pending.slice(0, recordLength);
            const result = await this.workerRequest({ type: 'decrypt', record: record.buffer }, [record.buffer]);
            if (signal.aborted) return;
            pending = pending.slice(recordLength);
            verifiedOffset += recordLength;
            recordCount += 1;
            if (result.final) sawFinal = true;
            if (sawFinal && pending.length > 0) throw new Error('Data follows the authenticated FINAL record');
            const clearChunk = new Uint8Array(result.clear);
            if (isInitSegment) {
              // B3/B25: init has its own bounded budget and returns once via onSuccess.data.
              initClearParts.push(clearChunk);
              initClearLength += clearChunk.byteLength;
              if (initClearLength > MediaUnitBuffer.DEFAULT_MAX_INIT_BYTES) {
                throw Object.assign(new Error(`Encrypted init segment exceeded the ${MediaUnitBuffer.DEFAULT_MAX_INIT_BYTES} byte limit`), { code: 'PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED' });
              }
            } else {
              mediaQueue.push(clearChunk);
              const fragments = mediaQueue.drainCompleteMediaFragments();
              for (const fragment of fragments) {
                mediaFragmentCount += 1;
                this.stats.chunkCount += 1;
                if (completedMediaParts) {
                  // B34: enforce an independent whole-segment plaintext budget before accumulating.
                  if (completedMediaLength + fragment.byteLength > this.maxBufferedSegmentBytes) {
                    throw Object.assign(new Error(`Buffered HLS segment exceeded the ${this.maxBufferedSegmentBytes} byte compatibility limit`), { code: 'PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED' });
                  }
                  completedMediaParts.push(fragment);
                  completedMediaLength += fragment.byteLength;
                } else {
                  callbacks.onProgress(this.stats, context, fragment.buffer, response);
                  if (signal.aborted) return;
                }
              }
              if (mediaQueue.length > this.maxIncompleteMediaUnitBytes) {
                throw Object.assign(new Error(`Incomplete MP4 fragment exceeded the ${this.maxIncompleteMediaUnitBytes} byte streaming limit`), { code: 'PLAYER_MEDIA_UNIT_CAPACITY_EXCEEDED' });
              }
            }
            this.stats.parsing.end = performance.now();
          }
        }
      } catch (error) {
        readerError = true;
        throw error;
      } finally {
        this.reader = null;
        if (transportInterrupted || readerError) await reader.cancel().catch(() => {});
      }

      if (signal.aborted) return;
      if (mode === 'clear') {
        if (transportInterrupted || (totalLength !== null && responseBytes !== totalLength)) {
          throw Object.assign(new Error('Incomplete clear init response'), { code: 'PLAYER_SEGMENT_NETWORK_FAILED' });
        }
        const clear = new Uint8Array(clearParts.reduce((size, part) => size + part.length, 0));
        let offset = 0;
        for (const part of clearParts) { clear.set(part, offset); offset += part.length; }
        validateInitSegmentBoxes(clear);
        this.finishClearResponse(response, clear, context, callbacks);
        return;
      }
      const expectedResponseLength = resumeCount === 0 ? totalLength : totalLength - responseStart;
      const shortResponse = expectedResponseLength !== null && responseBytes < expectedResponseLength;
      // B22: handle early EOF / short read even before 8 magic bytes when headers were valid.
      if ((mode === null || mode === 'v2') && (transportInterrupted || shortResponse) && !sawFinal) {
        if (resumeCount >= MAX_RANGE_RESUMPTIONS) throw Object.assign(new Error('Media Range resumption limit exceeded'), { code: 'PLAYER_SEGMENT_NETWORK_FAILED' });
        if (!etag || !totalLength || verifiedOffset >= totalLength) throw Object.assign(new Error('Cannot resume media without a strong ETag and known object length'), { code: 'PLAYER_SEGMENT_NETWORK_FAILED' });
        resumeCount += 1;
        pending = new Uint8Array(0);
        if (mode === null) {
          sniff = new Uint8Array(0);
        }
        continue;
      }
      if (mode !== 'v2') throw new Error('Truncated or unsupported media object preamble');
      if (transportInterrupted) throw Object.assign(new Error('Media response was interrupted after its final record'), { code: 'PLAYER_SEGMENT_NETWORK_FAILED' });
      if (pending.length !== 0) throw new Error('Media object ended with a truncated encrypted record');
      if (totalLength !== null && verifiedOffset !== totalLength) throw Object.assign(new Error('Verified object length does not match Content-Length'), { code: 'PLAYER_SEGMENT_VERSION_MISMATCH' });
      const completion = await this.workerRequest({ type: 'finish' });
      if (signal.aborted) return;
      let successPayload = new ArrayBuffer(0);
      if (isInitSegment) {
        const initBytes = new Uint8Array(initClearLength);
        let pos = 0;
        for (const part of initClearParts) { initBytes.set(part, pos); pos += part.byteLength; }
        validateInitSegmentBoxes(initBytes);
        successPayload = initBytes.buffer;
        mediaFragmentCount = 1;
      } else if (mediaQueue.length !== 0) {
        throw invalidMp4('Media object ended with an incomplete MP4 moof/mdat unit');
      } else if (completedMediaParts) {
        const mediaBytes = new Uint8Array(completedMediaLength);
        let pos = 0;
        for (let i = 0; i < completedMediaParts.length; i += 1) {
          const part = completedMediaParts[i];
          mediaBytes.set(part, pos);
          pos += part.byteLength;
          completedMediaParts[i] = null;
        }
        completedMediaParts.length = 0;
        successPayload = mediaBytes.buffer;
      }
      complete = true;
      this.onSegmentAuthenticated({
        level: context.frag?.level,
        sequence: context.frag?.sn,
        assetId: this.playbackInfo.assetId,
        keyId: this.playbackInfo.keyId,
        recordCount,
        mediaFragmentCount,
        objectBytes: verifiedOffset,
        complete: completion.complete,
      });
      this.stats.loading.end = performance.now();
      this.stats.loaded = verifiedOffset;
      this.stats.total = totalLength || verifiedOffset;
      this.stats.parsing.end = this.stats.loading.end;
      if (!this.finish()) return;
      callbacks.onSuccess({ url: response.url, data: successPayload, code: response.status, text: 'CTR/HMAC V2 verified and media units emitted' }, this.stats, context, response);
    }
  }

  finishClearResponse(response, bytes, context, callbacks) {
    const data = bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.byteLength);
    this.stats.loaded = bytes.byteLength;
    this.stats.total = bytes.byteLength;
    this.stats.loading.end = performance.now();
    if (!this.finish()) return;
    callbacks.onSuccess({ url: response.url, data, code: response.status, text: response.statusText }, this.stats, context, null);
  }

  validatePreamble(preamble, isBounded = false, isInitSegment = false, context = null) {
    if (!isMagic(preamble)) throw new Error('Invalid CTR/HMAC V2 preamble');
    const view = new DataView(preamble.buffer, preamble.byteOffset, preamble.byteLength);
    if (view.getUint16(22, false) !== 0 || view.getUint16(16, false) > 1023 || view.getUint16(18, false) === 0) throw new Error('Invalid CTR/HMAC V2 preamble fields');
    if (preamble.subarray(8, 16).some((byte, index) => byte !== assetIdToBytes(this.playbackInfo.assetId)[index]) || view.getUint16(16, false) !== this.playbackInfo.keyId) {
      throw new Error('V2 preamble asset/key identity does not match PlaybackInfo');
    }
    // B21: in bounded single-file VOD mode, bind preamble segmentSequence to init (65535) or frag.sn.
    if (isBounded) {
      const preambleSeq = view.getUint16(20, false);
      if (isInitSegment) {
        if (preambleSeq !== INIT_SEGMENT_SEQUENCE) {
          throw Object.assign(new Error(`Init preamble segmentSequence ${preambleSeq} does not match expected ${INIT_SEGMENT_SEQUENCE}`), { code: 'PLAYER_RECORD_AUTH_FAILED' });
        }
      } else if (Number.isInteger(context?.frag?.sn) && preambleSeq !== context.frag.sn) {
        throw Object.assign(new Error(`Media preamble segmentSequence ${preambleSeq} does not match requested frag.sn ${context.frag.sn}`), { code: 'PLAYER_RECORD_AUTH_FAILED' });
      }
    }
  }

  async initializeWorker(preamble) {
    try {
      this.worker = new Worker(new URL('./v2-record-worker.js', import.meta.url), { type: 'module' });
    } catch {
      throw Object.assign(new Error('Cannot create V2 module worker'), { code: 'PLAYER_RUNTIME_UNSUPPORTED' });
    }
    this.worker.addEventListener('message', event => {
      const pending = this.pendingWorkerMessages.get(event.data.id);
      if (!pending) return;
      this.pendingWorkerMessages.delete(event.data.id);
      if (event.data.error) pending.reject(new Error(event.data.error));
      else pending.resolve(event.data.result);
    });
    this.worker.addEventListener('error', () => {
      // Module downloads can fail transiently, e.g. when connectivity drops mid-fragment.
      const failure = Object.assign(new Error('V2 module worker load failed'), { code: 'PLAYER_SEGMENT_NETWORK_FAILED' });
      for (const pending of this.pendingWorkerMessages.values()) pending.reject(failure);
      this.pendingWorkerMessages.clear();
    });
    const keyCopy = this.masterKey.slice();
    const assetBytes = assetIdToBytes(this.playbackInfo.assetId);
    return this.workerRequest({
      type: 'init',
      preamble: preamble.buffer.slice(preamble.byteOffset, preamble.byteOffset + preamble.byteLength),
      assetIdBytes: assetBytes.buffer,
      keyId: this.playbackInfo.keyId,
      masterKey: keyCopy.buffer,
    }, [keyCopy.buffer, assetBytes.buffer]);
  }

  async workerRequest(message, transfer = []) {
    const id = this.nextWorkerRequestId++;
    const result = new Promise((resolve, reject) => this.pendingWorkerMessages.set(id, { resolve, reject }));
    this.worker.postMessage({ id, ...message }, transfer);
    return result;
  }

  async getRequestOptions(url, purpose, context) {
    const options = await this.requestOptions({ url, purpose, context, signal: this.abortController.signal });
    return options && typeof options === 'object' ? options : {};
  }

  finish() {
    if (this.completed) return false;
    this.completed = true;
    clearTimeout(this.firstTimer);
    clearTimeout(this.loadTimer);
    this.cleanupWorker();
    return true;
  }

  cancel(timeout) {
    if (!this.abortController || !this.finish()) return;
    this.stats.aborted = !timeout;
    this.abortController.abort();
    this.reader?.cancel().catch(() => {});
    const callback = timeout ? this.callbacks.onTimeout : this.callbacks.onAbort;
    callback?.(this.stats, this.context, null);
  }

  abort() { this.cancel(false); }

  destroy() { this.abort(); }

  cleanupWorker() {
    this.worker?.terminate();
    this.worker = null;
    for (const pending of this.pendingWorkerMessages.values()) pending.reject(new Error('V2 decrypt worker terminated'));
    this.pendingWorkerMessages.clear();
  }
}
