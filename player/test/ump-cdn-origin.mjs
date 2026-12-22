// Test-only origin. Only loopback in the disposable Nginx network namespace can reach it.
import { createHash, createHmac, timingSafeEqual } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { createServer } from 'node:http';

const { secret, objects } = JSON.parse(readFileSync('/fixture/manifest.json'));
const stats = { allowed: 0, denied: 0, requests: 0, bytes: 0, versions: {}, payload: {} };
const media = new Map(Object.entries(objects).map(([uri, name]) => {
  if (typeof name === 'object') return [uri, name];
  const bytes = readFileSync(`/fixture/${name}`);
  return [uri, { bytes, etag: `"${createHash('sha256').update(bytes).digest('hex')}"` }];
}));

let offline = false;
createServer(async (req, res) => {
  // Only the disposable file fixture has controls, reached via docker exec.
  if (req.method === 'POST' && media.has('/object/outage/test.m4s')) {
    if (req.url === '/offline' || req.url === '/online') offline = req.url === '/offline';
    else if (req.url === '/retire-A') {
      for (const uri of media.keys()) if (uri.startsWith('/object/A/')) media.delete(uri);
    } else return res.writeHead(404).end();
    return res.writeHead(204).end();
  }
  if (req.url === '/stats') return res.end(JSON.stringify(stats));
  if (req.url === '/auth') {
    const raw = req.headers['x-original-uri'] ?? '';
    const match = /^(\/object\/[^?]+)\?epoch=(\d+)&expires=(\d+)&sig=([a-f0-9]{64})$/.exec(raw);
    const range = /^bytes=(\d+)-(\d+)$/.exec(req.headers.range ?? '');
    const valid = range && Number.isSafeInteger(+range[2]) && +range[1] <= +range[2] &&
      match && media.has(match[1]) && Number(match[3]) > Date.now() &&
      timingSafeEqual(createHmac('sha256', secret).update(raw.split('&sig=')[0]).digest(), Buffer.from(match[4], 'hex'));
    stats[valid ? 'allowed' : 'denied']++;
    if (valid && match[1].startsWith('/object/browser/')) {
      (stats.trace ??= []).push([match[1].slice('/object/browser/'.length), +range[1], +range[2]]);
    }
    return res.writeHead(valid ? 204 : 403).end();
  }
  const item = media.get(req.url);
  if (!item) return res.writeHead(404).end();
  if (offline) {
    stats.failures = (stats.failures ?? 0) + 1;
    return res.writeHead(503, { 'Cache-Control': 'no-store' }).end();
  }
  if (req.url.startsWith('/object/outage/')) res.setHeader('X-Accel-Expires', '2');
  const { bytes, etag, total = bytes?.length } = item;
  const range = /^bytes=(\d+)-(\d+)$/.exec(req.headers.range ?? '');
  if (!range || +range[1] >= total || +range[2] < +range[1]) {
    return res.writeHead(416, { 'Content-Range': `bytes */${total}` }).end();
  }
  const start = +range[1], end = Math.min(+range[2], total - 1);
  const contentRange = `bytes ${start}-${end}/${total}`;
  let body = bytes?.subarray(start, end + 1);
  if (item.url) {
    try {
      const response = await fetch(item.url, { headers: { Range: `bytes=${start}-${end}` }, redirect: 'error', signal: AbortSignal.timeout(30000) });
      if (response.status !== 206 || response.headers.get('content-range') !== contentRange ||
          response.headers.get('etag') !== etag || +response.headers.get('content-length') !== end - start + 1) {
        await response.body?.cancel();
        return res.writeHead(502).end();
      }
      body = Buffer.from(await response.arrayBuffer());
      if (body.length !== end - start + 1) return res.writeHead(502).end();
    } catch { return res.writeHead(502).end(); }
  }
  const version = req.url.split('/')[2];
  stats.versions[version] = (stats.versions[version] ?? 0) + 1;
  stats.payload[version] = (stats.payload[version] ?? 0) + body.length;
  stats.requests++;
  stats.bytes += end - start + 1;
  res.writeHead(206, { 'Content-Range': contentRange, ETag: etag,
    'Content-Length': body.length, 'Content-Type': 'video/iso.segment' }).end(body);
}).listen(9090, '127.0.0.1');
