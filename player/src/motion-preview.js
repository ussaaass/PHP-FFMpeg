// Overlay a dedicated video on the host's still only after playback starts.
export function attachMotionPreview(host, video, load) {
  if (typeof load !== 'function' || video.srcObject || video.hasAttribute('src') || video.querySelector('source')) {
    throw new TypeError('Expected an empty preview video and a loader');
  }
  const events = new AbortController();
  const options = { signal: events.signal };
  const reduced = matchMedia('(prefers-reduced-motion: reduce)');
  let active, url;
  video.hidden = true;
  video.muted = video.loop = video.playsInline = true;

  function stop() {
    video.hidden = true;
    active?.abort();
    active = undefined;
    if (url) {
      video.pause();
      video.removeAttribute('src');
      video.load();
      URL.revokeObjectURL(url);
      url = undefined;
    }
  }

  async function start(event) {
    if (active || reduced.matches || document.hidden || event.pointerType === 'touch'
      || (event.type === 'focus' && !host.matches(':focus-visible'))) return;
    const request = active = new AbortController();
    function fail() {
      if (request.signal.aborted) return;
      stop();
      host.dispatchEvent(new Event('motionpreviewerror'));
    }
    try {
      const blob = await load(request.signal);
      if (request.signal.aborted) return;
      video.addEventListener('error', fail, { signal: request.signal });
      url = URL.createObjectURL(blob);
      video.src = url;
      await video.play();
      if (!request.signal.aborted) video.hidden = false;
    } catch {
      fail();
    }
  }

  for (const type of ['pointerenter', 'focus']) host.addEventListener(type, start, options);
  for (const type of ['pointerleave', 'pointercancel', 'blur']) host.addEventListener(type, stop, options);
  reduced.addEventListener('change', stop, options);
  document.addEventListener('visibilitychange', stop, options);
  return () => { events.abort(); stop(); };
}
