import { decryptUmpUnit, openUmpMeta } from './ump-protection.js';

// Experimental, one immutable release and one generation per worker.
let session;
let closed = false;
function requireValid(ok) {
  if (!ok) throw new Error('Invalid protection input');
}

function decode(value, length) {
  if (value instanceof Uint8Array && value.length === length) return value;
  requireValid(typeof value === 'string' && value.length === 4 * Math.ceil(length / 3));
  const raw = atob(value);
  requireValid(raw.length === length && btoa(raw) === value);
  return Uint8Array.from(raw, c => c.charCodeAt(0));
}

function indexUnits({ version: release, mapping, custom }) {
  requireValid(Array.isArray(mapping) && mapping.length > 0 && mapping.length <= 50000);
  requireValid(custom && typeof custom === 'object' && !Array.isArray(custom) &&
    new TextEncoder().encode(JSON.stringify(custom)).length <= 65536);
  const units = new Map(), sequences = new Map(), objects = new Map();
  for (const row of mapping) {
    requireValid(Array.isArray(row) && row.length === 8);
    const [track, sequence, object, offset, length, total, iv, mac] = row;
    const init = sequence === null;
    const previous = sequences.get(track);
    requireValid(typeof track === 'string' && /^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/.test(track));
    requireValid(init ? previous === undefined && sequences.size < 64 :
      Number.isSafeInteger(sequence) && sequence >= 0 && (previous === null || sequence === previous + 1));
    sequences.set(track, sequence);
    requireValid(typeof object === 'string' && object.startsWith(`${release}/${track}/`) &&
      /^\d+\.m4s$/.test(object.slice(release.length + track.length + 2)));
    const current = objects.get(object);
    requireValid(Number.isSafeInteger(total) && (!current || current.total === total) &&
      offset === (current?.end ?? 0) && Number.isSafeInteger(length) && length > 0 &&
      length <= (init ? 1048576 : 67108864) && offset + length <= total);
    objects.set(object, { total, end: offset + length });
    const context = { release, track, kind: init ? 'init' : 'media', sequence, object, offset, length };
    units.set(`${object}:${offset}`, { context, total, nonce: decode(iv, 16), tag: decode(mac, 32) });
  }
  for (const { total, end } of objects.values()) requireValid(total === end);
  for (const last of sequences.values()) requireValid(last !== null);
  return units;
}

function dispose() {
  closed = true;
  session?.key.fill(0);
  session = undefined;
}

self.onmessage = async ({ data: m }) => {
  const { id, generation } = m;
  try {
    if (m.type === 'dispose') {
      dispose();
      return self.postMessage({ id, disposed: true });
    }
    requireValid(!closed && Number.isSafeInteger(generation) && generation > 0);
    if (m.type === 'init') {
      requireValid(!session && m.masterKey instanceof ArrayBuffer && m.meta instanceof ArrayBuffer);
      const state = session = { generation, key: new Uint8Array(m.masterKey) };
      const meta = await openUmpMeta(new Uint8Array(m.meta), m.releaseId, state.key, m.revision);
      if (state !== session) return;
      state.units = indexUnits(meta);
      return self.postMessage({ id, generation, custom: meta.custom });
    }
    const state = session;
    requireValid(m.type === 'decrypt' && state?.units && state.generation === generation && m.ciphertext instanceof ArrayBuffer);
    const unit = state.units.get(`${m.object}:${m.offset}`);
    requireValid(unit && unit.total === m.total && ['object', 'offset', 'track', 'sequence'].every(k => m[k] === unit.context[k]));
    const clear = await decryptUmpUnit(new Uint8Array(m.ciphertext), unit.context, state.key, unit.nonce, unit.tag);
    if (state === session) self.postMessage({ id, generation, clear: clear.buffer }, [clear.buffer]);
  } catch {
    dispose();
    self.postMessage({ id, error: 'UMP rejected' });
  }
};
