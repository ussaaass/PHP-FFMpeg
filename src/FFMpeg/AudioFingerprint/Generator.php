<?php
declare(strict_types=1);

namespace FFMpeg\AudioFingerprint;

use FFMpeg\Ladder\ScanSession;

final class Generator
{
    public function __construct(private string $fpcalc = 'fpcalc', private string $ffmpeg = 'ffmpeg', private string $ffprobe = 'ffprobe') {}

    /** Audio ordinal and decoded-audio seconds, not container stream index or video PTS. */
    public function generate(string $path, int $track, int $start = 0, ?int $length = null,
        float $timeout = 30, ?\Closure $cancelled = null): Fingerprint
    {
        if ($track < 0 || $start < 0 || $start > 290 || ($length !== null && ($length < 10 || $length > 300-$start))
            || !is_finite($timeout) || $timeout <= 0 || $timeout > 120) throw new \InvalidArgumentException('budget');
        $session = new ScanSession($timeout, $cancelled);
        $session->pin($path);
        $tools = $session->tool('fpcalc', $this->fpcalc).$session->tool('ffmpeg', $this->ffmpeg);
        $session->tool('probe', $this->ffprobe);
        if (!str_starts_with($session->run('fpcalc', ['-version'], null, false), 'fpcalc version 1.6.2 ')) {
            throw new \RuntimeException('unsupported fpcalc');
        }
        $input = ['-protocol_whitelist','file','-format_whitelist','wav,mp3,mov,matroska,webm,flac','-i',$path];
        $probe = $session->run('probe', ['-select_streams','a','-show_entries',
            'stream=index,duration,start_time:stream_tags=duration','-of','json', ...$input]);
        $audio = json_decode($probe, true, 10, JSON_THROW_ON_ERROR)['streams'][$track] ?? null;
        if (!$audio) throw new \RuntimeException('no audio track');
        $seconds = (float) ($audio['duration'] ?? 0);
        if (!$seconds && preg_match('/^(\d+):(\d+):([\d.]+)$/D', $audio['tags']['DURATION'] ?? '', $time)) {
            $seconds = $time[1]*3600 + $time[2]*60 + (float) $time[3];
        }
        $origin = (float) ($audio['start_time'] ?? 0);
        if ($origin < 0 || $origin > 0.1 || $seconds > 300 || $seconds < $start+($length ?? 10)) {
            throw new \RuntimeException('unsupported timeline or budget');
        }
        $first = $start*Fingerprint::RATE;
        $limit = ($length ?? 301)*Fingerprint::RATE;
        $pcm = '';
        $session->run('ffmpeg', ['-nostdin','-xerror','-threads','1', ...$input, '-map','0:'.$audio['index'],
            '-af','aresample=11025,atrim=start_sample='.$first.':end_sample='.($first+$limit),
            '-ac','1','-f','s16le','pipe:1'], static function ($chunk) use (&$pcm) { $pcm .= $chunk; });
        $size = intdiv(strlen($pcm), 2);
        if (strlen($pcm)%2 || $size < 10*Fingerprint::RATE || $first+$size > 300*Fingerprint::RATE
            || ($length !== null && $limit !== $size)) throw new \RuntimeException('short or oversized decode');
        $items = $this->items($session, $pcm);
        return Fingerprint::fromJson(json_encode(['profile'=>Fingerprint::PROFILE,'tools'=>$tools,
            'track'=>$track,'stream'=>$audio['index'],'originUs'=>(int) round($origin*1e6),
            'declared'=>(int) round($seconds*Fingerprint::RATE),'window'=>$start !== 0 || $length !== null,
            'start'=>$first,'end'=>$first+$size,'items'=>$items], JSON_THROW_ON_ERROR));
    }

    private function items(ScanSession $session, string $pcm): array
    {
        $json = $session->run('fpcalc', ['-json','-raw','-algorithm','2','-length','0','-format','s16le',
            '-rate','11025','-channels','1','-'], null, false, $pcm);
        $items = json_decode($json, true, 5, JSON_THROW_ON_ERROR)['fingerprint'] ?? null;
        $session->confirm();
        if (!is_array($items)) throw new \InvalidArgumentException('incompatible fingerprint');
        return $items;
    }

    /** Integer seconds from a verified zero-origin audio stream. */
    public function window(string $path, int $track, int $start, int $length, float $timeout = 60,
        ?\Closure $cancelled = null, ?array &$cost = null): Fingerprint
    {
        if (PHP_INT_SIZE < 8 || $track < 0 || $start < 0 || $length < 10 || $length > 300
            || $start > Fingerprint::MAX_SECONDS-$length || !is_finite($timeout) || $timeout <= 0 || $timeout > 120) {
            throw new \InvalidArgumentException('budget');
        }
        $cost = [];
        $stamp = static function () use ($path): array {
            clearstatcache(true);
            if (realpath($path) !== $path || !is_file($path) || !($s = @stat($path))) throw new \RuntimeException('identity');
            return [$s['dev'],$s['ino'],$s['size'],$s['mtime'],$s['ctime']];
        };
        $initial = $stamp();
        $guard = static function () use ($stamp, $initial, $cancelled): bool {
            if ($cancelled && $cancelled()) return true;
            if ($initial !== $stamp()) throw new \RuntimeException('identity');
            return false;
        };
        // Separate pin set: hash the immutable source around all reads, never once per tool call.
        $source = new ScanSession($timeout, $cancelled);
        $session = new ScanSession($timeout, $guard);
        $then = hrtime(true);
        $source->pin($path, 8589934592, true);
        $cost['firstHashNs'] = hrtime(true)-$then;
        $tools = $session->tool('fpcalc', $this->fpcalc).$session->tool('ffmpeg', $this->ffmpeg);
        $session->tool('probe', $this->ffprobe);
        $then = hrtime(true);
        if (!str_starts_with($session->run('fpcalc', ['-version'], null, false), 'fpcalc version 1.6.2 ')) {
            throw new \RuntimeException('unsupported fpcalc');
        }
        $cost['versionNs'] = hrtime(true)-$then;
        $data = WindowDecoder::read($session, $path, $track, $start, $length, $cost);
        $then = hrtime(true);
        $source->pin($path, 8589934592, true);
        $cost['lastHashNs'] = hrtime(true)-$then;
        $then = hrtime(true);
        $items = $this->items($session, $data['pcm']);
        $cost['fingerprintNs'] = hrtime(true)-$then;
        unset($data['pcm']);
        return Fingerprint::fromJson(json_encode(['profile'=>Fingerprint::PROFILE,'tools'=>$tools,
            'track'=>$track,'window'=>true,'originUs'=>0,'items'=>$items]+$data, JSON_THROW_ON_ERROR));
    }
}
