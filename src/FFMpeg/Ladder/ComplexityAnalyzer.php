<?php
declare(strict_types=1);

namespace FFMpeg\Ladder;

/** Experimental, explicit local analysis. Never runs a quality trial. */
final class ComplexityAnalyzer
{
    private const INPUT = ['-threads','2','-protocol_whitelist','file','-f','mov'];

    public function __construct(
        private int $maxSeconds = 10,
        private float $timeout = 600,
        private string $ffprobe = 'ffprobe',
        private string $ffmpeg = 'ffmpeg'
    ) {
        if ($maxSeconds < 1 || $maxSeconds > 600 || !is_finite($timeout) || $timeout <= 0
            || $timeout > ($maxSeconds > 60 ? 1800 : 600)) throw new \InvalidArgumentException('budget');
    }

    public function analyze(string $path, ?\Closure $cancelled = null): array
    {
        $session = new ScanSession($this->timeout, $cancelled);
        $report = ['experimental'=>true, 'complete'=>false, 'qualityMeasured'=>false, 'reason'=>null,
            'stoppedAt'=>'input', 'seconds'=>[], 'sampling'=>null];
        $scan = null;
        try {
            if (PHP_INT_SIZE !== 8 || DIRECTORY_SEPARATOR !== '/') throw new \RuntimeException('platform');
            if (!str_starts_with($path, '/') || str_contains($path, "\0") || !str_ends_with($path, '.mp4')
                || realpath($path) !== $path || !is_file($path)) throw new \RuntimeException('local');
            $report['sha256'] = $session->pin($path);
            if (@file_get_contents($path, false, null, 4, 4) !== 'ftyp') throw new \RuntimeException('container');
            $report['stoppedAt'] = 'tools';
            $report['tools'] = ['ffprobe'=>$session->tool('ffprobe', $this->ffprobe), 'ffmpeg'=>$session->tool('ffmpeg', $this->ffmpeg)];
            $report['stoppedAt'] = 'streams';
            $video = $report['video'] = $this->streams($session, $path);
            $report['stoppedAt'] = 'timeline';
            $this->timeline($session, $path, $video);
            $report['stoppedAt'] = 'audio';
            $report['audio'] = $this->audio($session, $path, 48000*$video['durationSeconds']);
            $report['stoppedAt'] = 'scan';
            $scan = new GrayScan($video['frames']);
            $session->run('ffmpeg', ['-nostdin','-xerror','-filter_threads','2', ...self::INPUT, '-i',$path,
                '-map','0:v:0','-vf','scale=32:18:flags=area,format=gray','-fps_mode','passthrough',
                '-frames:v',(string)($video['frames']+1),'-threads','1','-f','rawvideo','pipe:1'], [$scan,'push']);
            $seconds = $scan->finish();
            $report['stoppedAt'] = 'identity';
            $session->confirm();
            $report['seconds'] = $seconds;
            $report['sampling'] = GrayScan::sampling(array_column($seconds,'score'));
            $report['complete'] = true;
            $report['stoppedAt'] = null;
        } catch (\JsonException $e) {
            $report['reason'] = 'probe';
        } catch (\RuntimeException $e) {
            $report['reason'] = get_class($e) === \RuntimeException::class ? $e->getMessage() : 'process';
        }
        $report['analyzedFrames'] = $scan?->frames() ?? 0;
        $report['cost'] = $session->cost();
        return $report;
    }

    private function streams(ScanSession $session, string $path): array
    {
        $raw = $session->run('ffprobe', [...self::INPUT,'-show_streams','-of','json',$path]);
        $streams = json_decode($raw,true,32,JSON_THROW_ON_ERROR)['streams'] ?? [];
        if (!is_array($streams) || array_keys($streams) !== [0,1] || !is_array($streams[0]) || !is_array($streams[1])) {
            throw new \RuntimeException('streams');
        }
        [$v,$a] = $streams;
        foreach (['index'=>0,'codec_type'=>'video','codec_name'=>'h264','width'=>1280,'height'=>720,
            'pix_fmt'=>'yuv420p','field_order'=>'progressive','sample_aspect_ratio'=>'1:1','color_range'=>'tv',
            'color_space'=>'bt709','color_transfer'=>'bt709','color_primaries'=>'bt709','start_pts'=>0,'avg_frame_rate'=>'25/1'] as $k=>$value) {
            if (($v[$k] ?? null) !== $value) throw new \RuntimeException('format.'.$k);
        }
        if (!empty($v['side_data_list']) || !empty($v['disposition']['attached_pic'])) throw new \RuntimeException('streams');
        if (!is_string($v['time_base'] ?? null) || !preg_match('~^1/([1-9][0-9]{0,8})$~D',$v['time_base'],$m)
            || (int)$m[1]%25) throw new \RuntimeException('clock');
        if (!is_string($v['nb_frames'] ?? null) || !preg_match('/^[1-9]\d{0,4}$/D',$v['nb_frames'])) throw new \RuntimeException('duration');
        $step = intdiv((int)$m[1],25);
        $frames = (int)($v['nb_frames'] ?? 0);
        if ($frames < 25 || $frames%25 || $frames > 25*$this->maxSeconds || ($v['duration_ts'] ?? null) !== $step*$frames) {
            throw new \RuntimeException('duration');
        }
        $durationSeconds = intdiv($frames,25);
        foreach (['index'=>1,'codec_name'=>'aac','profile'=>'LC','channels'=>1,'sample_rate'=>'48000',
            'time_base'=>'1/48000','start_pts'=>0,'duration_ts'=>48000*$durationSeconds] as $k=>$value) {
            if (($a[$k] ?? null) !== $value) throw new \RuntimeException('audio.'.$k);
        }
        return compact('frames','durationSeconds','step') + array_intersect_key($v,array_flip(['codec_name','profile','width','height',
            'avg_frame_rate','time_base','pix_fmt','color_range','color_space','color_transfer','color_primaries','field_order','sample_aspect_ratio']));
    }

    private function rows(ScanSession $session, string $path, string $track, string $fields, callable $row): void
    {
        $buffer = '';
        $session->run('ffprobe', [...self::INPUT,'-select_streams',$track,'-show_entries',$fields,'-of','compact=p=0',$path],
            static function (string $chunk) use (&$buffer,$row) {
                $lines = explode("\n", $buffer.$chunk);
                $buffer = array_pop($lines);
                if (strlen($buffer)>1024) throw new \RuntimeException('line');
                foreach ($lines as $line) {
                    if (strlen($line)>1024) throw new \RuntimeException('line');
                    $row($line);
                }
            });
        if ($buffer !== '') throw new \RuntimeException('truncated');
    }

    private function timeline(ScanSession $session, string $path, array $video): void
    {
        $i = 0;
        // FFprobe 6 may retain a trailing delimiter for projected-out side data.
        $this->rows($session,$path,'v:0','frame=pts,duration,pkt_size:frame_side_data=', static function ($line) use (&$i,$video) {
            if (!preg_match('/^pts=(\d{1,13})\|duration=(\d{1,9})\|pkt_size=([1-9]\d{0,8})\|?$/D',$line,$m)
                || $i >= $video['frames'] || (int)$m[1] !== $i*$video['step'] || (int)$m[2] !== $video['step']) {
                throw new \RuntimeException('timeline');
            }
            ++$i;
        });
        if ($i !== $video['frames']) throw new \RuntimeException('duration');
    }

    private function audio(ScanSession $session, string $path, int $samples): array
    {
        $next = null;
        $count = $priming = 0;
        $this->rows($session,$path,'a:0','packet=pts,duration:packet_side_data=',
            static function ($line) use (&$next,&$count,&$priming,$samples) {
                if (!preg_match('/^pts=(-?\d{1,9})\|duration=(\d{1,4})\|?$/D',$line,$m)) throw new \RuntimeException('audio.packet');
                $pts = (int)$m[1];
                $length = (int)$m[2];
                if (!$count) {
                    if (!in_array($pts,[-1024,0],true)) throw new \RuntimeException('audio.origin');
                    $priming = -$pts;
                } elseif ($pts !== $next) throw new \RuntimeException($pts < $next ? 'audio.overlap' : 'audio.gap');
                if ($length < 1 || $length > 1024 || ($length !== 1024 && $pts+$length !== $samples) || $pts >= $samples) {
                    throw new \RuntimeException('audio.duration');
                }
                $next = $pts+$length;
                ++$count;
            });
        if (!$count || $next < $samples || $next-$samples >= 1024) throw new \RuntimeException('audio.end');
        return compact('count','priming','samples') + ['padding'=>$next-$samples];
    }
}
