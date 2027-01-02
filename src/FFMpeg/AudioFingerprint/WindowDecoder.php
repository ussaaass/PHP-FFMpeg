<?php
declare(strict_types=1);

namespace FFMpeg\AudioFingerprint;

use FFMpeg\Ladder\ScanSession;

/** @internal Continuous, zero-origin local tracks only. */
final class WindowDecoder
{
    public static function read(ScanSession $session, string $path, int $track, int $start, int $length, array &$cost): array
    {
        $input = ['-protocol_whitelist','file','-format_whitelist','mov,matroska,webm,flac','-i',$path];
        $then = hrtime(true);
        $json = $session->run('probe', ['-select_streams','a','-show_entries',
            'format=start_time,duration:stream=index,start_pts,time_base,duration_ts,sample_rate,channels',
            '-of','json', ...$input]);
        $cost['probeNs'] = hrtime(true)-$then;
        $probe = json_decode($json, true, 10, JSON_THROW_ON_ERROR);
        $audio = $probe['streams'][$track] ?? null;
        if (!$audio) throw new \RuntimeException('no audio track');
        $rate = (int) ($audio['sample_rate'] ?? 0);
        $media = (float) ($probe['format']['duration'] ?? 0);
        $ticks = $audio['duration_ts'] ?? 0;
        if (($probe['format']['start_time'] ?? null) !== '0.000000' || ($audio['start_pts'] ?? null) !== 0
            || $rate < 8000 || $rate > 96000 || ($audio['time_base'] ?? '') !== '1/'.$rate
            || ($audio['channels'] ?? 0) < 1 || $audio['channels'] > 8
            || $media < $start+$length || $media > Fingerprint::MAX_SECONDS
            || !is_int($ticks) || $ticks < ($start+$length)*$rate || $ticks > Fingerprint::MAX_SECONDS*$rate) {
            throw new \RuntimeException('unsupported timeline or budget');
        }

        // Keep seek preroll visible. Cap even a demuxer that lands much too early.
        $seek = max(0, $start-1);
        $limit = $length+4;
        $pcm = $log = '';
        $then = hrtime(true);
        $session->run('ffmpeg', ['-hide_banner','-nostats','-v','level+verbose','-nostdin','-xerror','-threads','1',
            '-copyts','-ss',(string)$seek,'-noaccurate_seek','-t',(string)($start+$length-$seek+1),'-vn', ...$input,
            '-map','0:'.$audio['index'],'-af','atrim=end_sample='.($limit*$rate).',aresample=11025,atrim=end_pts='.(($start+$length+1)*Fingerprint::RATE),
            '-stats_enc_pre','pipe:2','-stats_enc_pre_fmt','F27:{pts}:{tb}:{samp};',
            '-ac','1','-f','s16le','pipe:1'], static function ($chunk) use (&$pcm, $limit) {
                $pcm .= $chunk;
                if (strlen($pcm) > 2*$limit*Fingerprint::RATE) throw new \RuntimeException('PCM budget');
            }, false, null, static function ($chunk) use (&$log) {
                $log .= $chunk;
                if (strlen($log) > 1048576) throw new \RuntimeException('stats budget');
            });
        $cost['decodeNs'] = hrtime(true)-$then;
        $cost['pipeBytes'] = strlen($pcm);
        // The decoder summary includes frames buffered beyond the filter's last sample.
        if (preg_match('/\[(error|fatal|panic)\]/', $log)
            || !preg_match('/Input stream #0:'.$audio['index'].' \(audio\): .*?frames decoded; 0 decode errors \((\d+) samples\)/', $log, $m)
            || (int)$m[1] > ($length+8)*$rate) throw new \RuntimeException('unverified decode');
        $cost['decodedSamples'] = (int)$m[1];
        $cost['sourceRate'] = $rate;
        $base = $next = null;
        $pos = 0;
        while (($pos = strpos($log, 'F27:', $pos)) !== false) {
            if (!preg_match('~\GF27:(\d+):1/11025:([1-9]\d*);~', $log, $m, 0, $pos)) throw new \RuntimeException('frame stats');
            $pts = (int)$m[1];
            $base ??= $pts;
            if ($next !== null && $next !== $pts) throw new \RuntimeException('discontinuous audio');
            $next = $pts+(int)$m[2];
            $pos += strlen($m[0]);
        }
        $requested = [$start*Fingerprint::RATE, ($start+$length)*Fingerprint::RATE];
        if ($base === null || ($next-$base)*2 !== strlen($pcm) || $base > $requested[0] || $next < $requested[1]
            || $base < $requested[0]-3*Fingerprint::RATE || $next > $requested[1]+Fingerprint::RATE) {
            throw new \RuntimeException('unverified coverage');
        }
        $cost['pipeRange'] = [$base,$next];
        $skip = $requested[0]-$base;
        $pcm = substr($pcm, 2*$skip, 2*$length*Fingerprint::RATE);
        $first = $base+$skip;
        $size = intdiv(strlen($pcm), 2);
        $end = $first+$size;
        $declared = (int) round($ticks*Fingerprint::RATE/$rate);
        return ['stream'=>$audio['index'],'declared'=>$declared,'start'=>$first,'end'=>$end,'pcm'=>$pcm,
            'timeline'=>['version'=>1,'containerUs'=>(int)round($media*1e6),'sourceRate'=>$rate,'durationTicks'=>$ticks,
                'requested'=>$requested,'pipe'=>[$base,$next],'samples'=>$size,'unanalysed'=>[[0,$first],[$end,$declared]],
                'pcmSha256'=>hash('sha256',$pcm)]];
    }
}
