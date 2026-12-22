import type Hls from 'hls.js';
import type { HlsConfig } from 'hls.js';
import type { VodAacTiming } from './index.js';
export { vodAacConfig } from './index.js';

export const PROFILE: 'phpffmpeg-ump-experimental-aes256ctr-hmac256';
export function umpWorkerUrl(): URL;

export interface UmpUnit {
  track: string;
  sequence: number | null;
  object: string;
  url: string;
  etag: string;
  offset: number;
  length: number;
  total: number;
}

interface Snapshot {
  releaseId: string;
  revision: 1 | 2;
  expiresAt: number;
  keyUrl: string;
  metaUrl: string;
  playlists: Readonly<Record<string, string>>;
  units: readonly UmpUnit[];
}

export interface UmpGrant extends Snapshot {
  profile: typeof PROFILE;
  entryUrl: string;
  timing?: { tracks: readonly VodAacTiming[]; audioOnly?: boolean } |
    Pick<VodAacTiming, 'sampleRate' | 'validSamples' | 'primingSamples'> | null;
}

export interface UmpPluginGrant extends Snapshot {
  generation: number;
  workerUrl?: string | URL;
}

export function createUmpPlugin(HlsClass: typeof Hls, grant: UmpPluginGrant, options?: {
  onError?: (error: Error) => void;
  prepareMedia?: (unit: Readonly<UmpUnit>, bytes: ArrayBuffer, status: number) => ArrayBuffer | Promise<ArrayBuffer>;
}): {
  ready: Promise<Readonly<Record<string, unknown>>>;
  config: Readonly<Pick<HlsConfig, 'progressive' | 'fLoader' | 'pLoader'>>;
  dispose(): void;
};

export interface UmpSelection {
  levels: readonly { width: number; height: number; bitrate: number; videoCodec?: string; audioCodec?: string }[];
  audioTracks: readonly { name: string; lang?: string; groupId: string }[];
  currentLevel: number;
  manualLevel: number;
  audioTrack: number;
}

export interface UmpPlaybackResult {
  releaseId: string;
  generation: number;
  custom: Readonly<Record<string, unknown>>;
}

export interface UmpPlayback {
  readonly selection: UmpSelection | null;
  selectAudio(index: number): void;
  selectLevel(index: number): void;
  replace(releaseId: string, position?: number): Promise<UmpPlaybackResult>;
  renew(): Promise<UmpPlaybackResult>;
  revoke(): void;
  dispose(): void;
}

export function createUmpPlayback(HlsClass: typeof Hls, media: HTMLMediaElement, options: {
  allowedOrigins: Iterable<string>;
  workerUrl?: string | URL;
  authorize(request: { releaseId: string; renewal: boolean; signal: AbortSignal }): UmpGrant | Promise<UmpGrant>;
  onError?: (error: Error) => void;
}): UmpPlayback;
