<?php
declare(strict_types=1);

namespace FFMpeg\Inspection;

use FFMpeg\Color\{Probe, Session};

/** Explicit local signal inspection. Only a verified report carries a signal. */
final class ColorInspector
{
    public const QUICK = 'quick';
    public const FULL = 'full';

    public function __construct(private string $ffprobe = 'ffprobe', private string $ffmpeg = 'ffmpeg', private float $timeout = 60)
    {
        if (!is_finite($timeout) || $timeout <= 0 || $timeout > 2400) throw new \InvalidArgumentException('timeout');
    }

    public function inspect(string $path, string $mode = self::QUICK, ?\Closure $cancelled = null): array
    {
        if (!in_array($mode, [self::QUICK, self::FULL], true)) throw new \InvalidArgumentException('mode');
        $quick = $mode === self::QUICK;
        $session = new Session($this->timeout, $cancelled);
        $probe = new Probe($session, $this->ffmpeg, $quick);
        $reason = null;
        try {
            $probe->advance('input');
            if (PHP_INT_SIZE !== 8 || DIRECTORY_SEPARATOR !== '/') throw new \RuntimeException('platform');
            if (!str_starts_with($path, '/') || str_contains($path, "\0")) throw new \RuntimeException('local');
            $session->bind($path);
            $probe->advance('declarations');
            $session->tool('ffprobe', $this->ffprobe);
            $session->confirm();
            $probe->read($path, $quick);
            $probe->advance('identity');
            $session->confirm();
            $probe->advance(null);
            $status = $quick ? 'declared' : 'verified';
        } catch (\Throwable $e) {
            $reason = $e instanceof \RuntimeException && preg_match('/^[a-z][a-z0-9_.]{0,39}$/D', $e->getMessage())
                ? $e->getMessage() : ($e instanceof \JsonException ? 'record' : 'failed');
            $status = match ($reason) {
                'timeout', 'cancelled' => $reason,
                'tool.ffmpeg','tool.ffprobe','tool.trace_headers' => 'unavailable',
                'video.missing','stream.missing','static.missing','nclx','vui.missing' => 'incomplete',
                'conflict','stream.conflict','depth.conflict','vui.change','parameter.change','static.change',
                'static.invalid','static.unexpected','frame.color','frame.static' => 'inconsistent',
                'budget','pressure' => 'limit',
                'failed','local','identity','callback','record','record.missing','duplicate','process','diagnostic','truncated' => 'failed',
                default => 'unsupported',
            };
            $probe->checks[$probe->stage] = 'stopped';
        }
        $signal = $status === 'verified' ? $probe->facts['matchedSignal'] : null;
        unset($probe->facts['matchedSignal']);
        return [
            'schema'=>1, 'mode'=>$mode, 'status'=>$status, 'reason'=>$reason, 'stoppedAt'=>$probe->stage,
            'signal'=>$signal, 'hdr10Signaling'=>$signal === null ? null : $signal === 'PQ',
            'checks'=>$probe->checks, 'facts'=>$probe->facts, 'cost'=>$session->cost(),
        ];
    }
}
