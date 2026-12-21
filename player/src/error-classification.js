import { PlayerErrorCode } from './constants.js';

export function classifyMediaError(code) {
  return [undefined, PlayerErrorCode.MEDIA_ABORTED, PlayerErrorCode.MEDIA_NETWORK,
    PlayerErrorCode.MEDIA_DECODE, PlayerErrorCode.MEDIA_SOURCE_UNSUPPORTED][code];
}

export function redactDiagnostic(value) {
  if (typeof value !== 'string') return value;
  return value.replace(/([?&][^=\s&]+)=([^&\s]*)/g, '$1=[REDACTED]');
}

export function classifyHlsError(data) {
  const details = String(data?.details || '');
  if (details === 'fragLoadTimeOut') return { source: 'segment', code: PlayerErrorCode.SEGMENT_NETWORK_FAILED };
  const responseText = data?.response?.text || '';
  const loaderCode = responseText.match(/\b(PLAYER_[A-Z0-9_]+):/)?.[1];
  if (loaderCode) {
    if (loaderCode === PlayerErrorCode.RUNTIME_UNSUPPORTED) return { source: 'capability', code: loaderCode };
    if (
      loaderCode.startsWith('PLAYER_SEGMENT_')
      || loaderCode === PlayerErrorCode.RECORD_AUTH_FAILED
      || loaderCode === PlayerErrorCode.MP4_INVALID
      || loaderCode === PlayerErrorCode.MEDIA_UNIT_CAPACITY_EXCEEDED
    ) {
      return { source: 'segment', code: loaderCode };
    }
    return { source: 'hls', code: loaderCode };
  }
  if (/^(manifest|levelLoad)/i.test(details)) return { source: 'playlist', code: PlayerErrorCode.PLAYLIST_LOAD_FAILED };
  if (/^(bufferAppend|bufferAddCodec)/i.test(details)) return { source: 'mse', code: PlayerErrorCode.MSE_APPEND_FAILED };
  return { source: 'hls' };
}
