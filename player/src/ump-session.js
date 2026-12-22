// Experimental. The caller supplies trusted URLs and a fresh grant for one release.
export function createUmpSession({ workerUrl, keyUrl, metaUrl, releaseId, revision, generation, expiresAt, onClose }) {
  if (![1, 2].includes(revision) || typeof releaseId !== 'string' || !/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/.test(releaseId) ||
      !Number.isSafeInteger(generation) || generation < 1 || !Number.isSafeInteger(expiresAt) || expiresAt <= Date.now()) {
    throw Error('Invalid playback authorization');
  }
  const worker = new Worker(workerUrl, { type: 'module' });
  const controller = new AbortController();
  const pending = new Map();
  const key = new Uint8Array(32);
  let id = 0, timer, failure;
  function close(error) {
    if (failure) return;
    failure = error;
    clearTimeout(timer);
    // A successful transfer detaches this view. Until then we own the key.
    if (key.byteLength) key.fill(0);
    controller.abort();
    worker.terminate();
    for (const task of pending.values()) task.reject(error);
    pending.clear();
    onClose?.(error);
  }
  function check() {
    if (Date.now() >= expiresAt) close(Error('Playback authorization expired'));
    if (failure) throw failure;
  }
  function expire() {
    const left = expiresAt - Date.now();
    if (left <= 0) close(Error('Playback authorization expired'));
    else timer = setTimeout(expire, Math.min(left, 2147483647));
  }
  function freeze(value) {
    if (value && typeof value === 'object') {
      for (const child of Object.values(value)) freeze(child);
      Object.freeze(value);
    }
    return value;
  }
  worker.onerror = worker.onmessageerror = () => close(Error('Worker failed'));
  worker.onmessage = ({ data }) => {
    if (failure) return;
    const task = pending.get(data?.id);
    if (!task || data.error || data.generation !== generation) return close(Error('UMP rejected'));
    try {
      check();
      if (task.init) {
        if (!data.custom || typeof data.custom !== 'object' || Array.isArray(data.custom)) throw Error('Invalid custom data');
        task.resolve(freeze(data.custom));
      } else {
        if (!(data.clear instanceof ArrayBuffer) || data.clear.byteLength !== task.length) throw Error('Invalid delivery');
        task.resolve(data.clear);
      }
      pending.delete(data.id);
    } catch (error) { close(error); }
  };
  function send(message, transfer) {
    return new Promise((resolve, reject) => {
      check();
      pending.set(++id, { resolve, reject, init: message.type === 'init', length: message.ciphertext?.byteLength });
      try { worker.postMessage({ ...message, generation, id }, transfer); }
      catch (error) { close(error); }
    });
  }
  async function read(url, min, max, target) {
    check();
    const response = await fetch(url, { cache: 'no-store', redirect: 'error', signal: controller.signal });
    if (response.status !== 200 || !response.body || Number(response.headers.get('Content-Length')) > max) throw Error('Invalid response');
    const reader = response.body.getReader();
    const chunks = [];
    let size = 0;
    while (true) {
      const { done, value } = await reader.read();
      try {
        check();
        if (done) break;
        if (size + value.length > max) throw Error('Response too large');
        if (target) target.set(value, size);
        else chunks.push(value);
        size += value.length;
      } finally {
        if (target && value) value.fill(0);
      }
    }
    if (size < min) throw Error('Response too short');
    if (target) return target.buffer;
    const bytes = new Uint8Array(size);
    let offset = 0;
    for (const chunk of chunks) { bytes.set(chunk, offset); offset += chunk.length; }
    return bytes.buffer;
  }
  expire();
  const ready = Promise.all([read(keyUrl, 32, 32, key), read(metaUrl, 42, 4194304)])
    .then(([masterKey, meta]) => send({ type: 'init', masterKey, meta, releaseId, revision }, [masterKey, meta]))
    .catch(error => { close(error); throw failure; });
  return {
    ready,
    async decrypt({ object, offset, total, track, sequence }, ciphertext) {
      await ready;
      return send({ type: 'decrypt', object, offset, total, track, sequence, ciphertext }, [ciphertext]);
    },
    dispose() { close(new DOMException('Session disposed', 'AbortError')); },
  };
}
