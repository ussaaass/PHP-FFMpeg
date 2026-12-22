import { readCompact } from './ump-compact.js';

const text = new TextEncoder();
const PROFILE = 'phpffmpeg-ump-experimental-aes256ctr-hmac256';
const UNIT_DOMAIN = text.encode('phpffmpeg-ump-unit\0');
const META_MAGIC = text.encode('PFFUMP1\n');
const META_VERSION = 1;
const ZERO_SALT = new Uint8Array(16);

function legacyCustom(root) {
  const check = ok => { if (!ok) throw Error('Invalid UMP custom data'); };
  let remaining = 256;
  function read(value, depth) {
    if (value === null || typeof value === 'boolean' || (typeof value === 'string' && value.isWellFormed()) ||
        (typeof value === 'number' && Number.isFinite(value) && Math.abs(value) <= Number.MAX_SAFE_INTEGER)) return value;
    check(value && typeof value === 'object' &&
      depth <= 8 && (remaining -= Object.keys(value).length) >= 0);
    for (const [key, item] of Object.entries(value)) {
      check(key.isWellFormed());
      read(item, depth + 1);
    }
    Object.freeze(value);
  }
  check(root && typeof root === 'object' && !Array.isArray(root));
  read(root, 1);
  check(text.encode(JSON.stringify(root)).length <= 65536);
  return root;
}

function concat(...parts) {
  const result = new Uint8Array(parts.reduce((sum, part) => sum + part.length, 0));
  let offset = 0;
  for (const part of parts) { result.set(part, offset); offset += part.length; }
  return result;
}

function binding(context) {
  return text.encode(JSON.stringify(context));
}

async function hkdf(master, info, length = 32) {
  if (!(master instanceof Uint8Array) || master.length !== 32) throw new RangeError('Invalid master key');
  const base = await crypto.subtle.importKey('raw', master, 'HKDF', false, ['deriveBits']);
  const bits = await crypto.subtle.deriveBits({ name: 'HKDF', hash: 'SHA-256', salt: ZERO_SALT, info: text.encode(info) }, base, length * 8);
  return new Uint8Array(bits);
}

async function aesKey(bytes, usages, algorithm = 'AES-CTR') {
  return crypto.subtle.importKey('raw', bytes, { name: algorithm, length: 256 }, false, usages);
}

export async function decryptUmpUnit(ciphertext, context, masterKey, nonce, tag) {
  if (ciphertext.length !== context.length || nonce.length !== 16 || tag.length !== 32) throw new RangeError('UMP unit boundary mismatch');
  const derived = await hkdf(masterKey, `${PROFILE}\0aes-256-ctr\0${JSON.stringify(context)}`);
  const mac = await hkdf(masterKey, `${PROFILE}\0hmac-sha256\0${JSON.stringify(context)}`);
  const hmac = await crypto.subtle.importKey('raw', mac, { name: 'HMAC', hash: 'SHA-256' }, false, ['verify']);
  const valid = await crypto.subtle.verify('HMAC', hmac, tag, concat(UNIT_DOMAIN, binding(context), nonce, ciphertext));
  if (!valid) throw new Error('UMP unit authentication failed');
  const key = await aesKey(derived, ['decrypt']);
  return new Uint8Array(await crypto.subtle.decrypt({ name: 'AES-CTR', counter: nonce, length: 128 }, key, ciphertext));
}

export async function encryptUmpUnit(clear, context, masterKey, nonce) {
  if (clear.length !== context.length) throw new RangeError('UMP unit length mismatch');
  const derived = await hkdf(masterKey, `${PROFILE}\0aes-256-ctr\0${JSON.stringify(context)}`);
  const mac = await hkdf(masterKey, `${PROFILE}\0hmac-sha256\0${JSON.stringify(context)}`);
  const key = await aesKey(derived, ['encrypt']);
  const ciphertext = new Uint8Array(await crypto.subtle.encrypt({ name: 'AES-CTR', counter: nonce, length: 128 }, key, clear));
  const hmacKey = await crypto.subtle.importKey('raw', mac, { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
  const tag = new Uint8Array(await crypto.subtle.sign('HMAC', hmacKey, concat(UNIT_DOMAIN, binding(context), nonce, ciphertext)));
  return { ciphertext, tag };
}

export async function openUmpMeta(bytes, releaseId, masterKey, revision = META_VERSION) {
  if (bytes.length < 42 || bytes.length > 4194304 || META_MAGIC.some((v, i) => bytes[i] !== v) ||
      ![1, 2].includes(revision) || bytes[8] !== revision || typeof releaseId !== 'string' ||
      !/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/.test(releaseId)) throw new Error('Invalid UMP metadata envelope');
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  const length = view.getUint32(9, true);
  if (length < 1 || length !== bytes.length - 41) throw new Error('UMP metadata length mismatch');
  const aad = concat(META_MAGIC, Uint8Array.of(revision), text.encode(releaseId));
  const nonce = bytes.subarray(13, 25);
  const tag = bytes.subarray(25, 41);
  const ciphertext = bytes.subarray(41);
  const keyBytes = await hkdf(masterKey, `phpffmpeg-ump-meta\0aes-256-gcm\0${releaseId}`);
  const key = await crypto.subtle.importKey('raw', keyBytes, { name: 'AES-GCM', length: 256 }, false, ['decrypt']);
  const payload = new Uint8Array(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: nonce, additionalData: aad, tagLength: 128 }, key, concat(ciphertext, tag)));
  if (revision === 2) return readCompact(payload, PROFILE, releaseId);
  const result = JSON.parse(new TextDecoder('utf-8', { fatal: true }).decode(payload));
  if (result.profile !== PROFILE || result.version !== releaseId || !result.mapping || !result.custom) throw new Error('Invalid UMP metadata payload');
  result.custom = legacyCustom(result.custom);
  return result;
}

export { PROFILE };
