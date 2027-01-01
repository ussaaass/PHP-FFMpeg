<?php

declare(strict_types=1);

namespace FFMpeg\Loudness;

/** @internal Fresh probe and streamed packet checks, independent of media caches. */
final class MediaCheck
{
    public function __construct(private Run $run, private string $probe) {}

    /** Decode after codec skip/trim. Frame boundaries may change; the sample clock must not. */
    public function timeline(string $path, array $stream): array
    {
        $start = hrtime(true);
        if (!preg_match('~^([1-9]\d*)/([1-9]\d*)$~D', $stream['time_base'] ?? '', $m)) $this->run->fail('unsupported_timeline');
        $tick = $m[1] / $m[2];
        $rate = (int)$stream['sample_rate'];
        if ($tick > .002) $this->run->fail('unsupported_timeline');
        // An integral number of ticks per sample needs no rounding. Otherwise the
        // difference between any two independently rounded positions is at most one tick.
        $limit = (int)$m[2] % ((int)$m[1] * $rate) === 0 ? 0 : $tick;
        $first = $last = null;
        $min = $max = 0.0;
        $samples = $frames = 0;
        $tail = '';
        $this->run->execute([$this->probe,'-v','error','-protocol_whitelist','file','-select_streams',(string)$stream['index'],
            '-show_frames','-show_entries','frame=pts,best_effort_timestamp,nb_samples','-of','compact=p=0',$path], false,
            function ($chunk) use (&$tail,&$first,&$last,&$samples,&$frames,&$min,&$max,$tick,$rate,$limit) {
                $lines = explode("\n", $tail.$chunk);
                $tail = array_pop($lines);
                if (strlen($tail) > 4096) $this->run->fail('unsupported_timeline');
                foreach ($lines as $line) {
                    if (!preg_match('/^(?:pts=(-?\d+|N\/A)\|)?best_effort_timestamp=(-?\d+)\|nb_samples=([1-9]\d*)(?:\||$)/D', $line, $m)
                        || ($m[1] !== '' && $m[1] !== 'N/A' && $m[1] !== $m[2])) $this->run->fail('unsupported_timeline');
                    $pts = (int)$m[2];
                    $first ??= $pts;
                    $error = ($pts - $first)*$tick - $samples/$rate;
                    $min = min($min, $error);
                    $max = max($max, $error);
                    if (($last !== null && $pts <= $last) || $max-$min > $limit+1e-9) $this->run->fail('discontinuous_audio');
                    $last = $pts;
                    $samples += (int)$m[3];
                    ++$frames;
                }
            });
        if (!$frames || $tail !== '') $this->run->fail('unsupported_timeline');
        return ['frames'=>$frames,'samples'=>$samples,'start'=>$first*$tick,'tick'=>$tick,'spread'=>$max-$min,
            'seconds'=>(hrtime(true)-$start)/1e9];
    }

    public function inspect(string $path): array
    {
        $json = $this->run->execute([$this->probe,'-v','error','-protocol_whitelist','file','-show_streams','-show_format',
            '-show_chapters','-show_data_hash','sha256','-of','json',$path]);
        $d = json_decode($json, true, 24, JSON_THROW_ON_ERROR);
        if (($d['format']['filename'] ?? null) !== $path || (int)($d['format']['size'] ?? 0) !== filesize($path)
            || empty($d['streams']) || count($d['streams']) > 16) $this->run->fail('probe');
        foreach ($d['streams'] as $i => &$s) {
            if ($s['index'] !== $i || !in_array($s['codec_type'], ['audio','video','subtitle'], true)
                || !empty($s['disposition']['attached_pic'])) $this->run->fail('unsupported_stream');
            if ($s['codec_type'] !== 'audio') continue;
            if (empty($s['channel_layout']) && $d['format']['format_name'] === 'wav') {
                $s['channel_layout'] = [1=>'mono',2=>'stereo'][$s['channels']] ?? null;
            }
            if (!in_array($s['channel_layout'] ?? '', ['mono','stereo','2.1','3.0','4.0','quad','5.1','5.1(side)','7.1'], true)
                || (int)$s['sample_rate'] < 8000 || (int)$s['sample_rate'] > 192000) $this->run->fail('layout_or_rate');
        }
        return $d;
    }

    private function tags(array $a, array $b): void
    {
        $after = array_change_key_case($b['tags'] ?? []);
        foreach (array_change_key_case($a['tags'] ?? []) as $key => $value) {
            if (in_array($key, ['encoder','duration','major_brand','minor_version','compatible_brands','vendor_id'], true)) continue;
            if (($after[$key] ?? null) !== $value) $this->run->fail('metadata');
        }
    }

    private function packets(string $path, int $index, bool $copy): array
    {
        $args = [$this->probe,'-v','error','-protocol_whitelist','file','-select_streams',(string)$index,'-show_packets',
            '-show_entries','packet=pts_time,duration_time,flags,data_hash','-of','compact=p=0'];
        if ($copy) array_push($args, '-show_data_hash','sha256');
        $args[] = $path;
        $start = INF;
        $end = -INF;
        $hash = hash_init('sha256');
        $tail = '';
        $count = $hashes = 0;
        $this->run->execute($args, false, function ($chunk) use (&$tail,&$start,&$end,&$count,&$hashes,$hash,$copy) {
            $lines = explode("\n", $tail.$chunk);
            $tail = array_pop($lines);
            if (strlen($tail) > 8192) $this->run->fail('packet_limit');
            foreach ($lines as $line) {
                if (preg_match('/pts_time=(-?[\d.]+)\|duration_time=([\d.]+|N\/A)\|flags=([^|]+)/', $line, $m)) {
                    $start = min($start, (float)$m[1]);
                    $end = max($end, (float)$m[1] + (float)$m[2]);
                    ++$count;
                    if ($copy) hash_update($hash, $m[1].':'.$m[3]);
                }
                if ($copy && preg_match('/data_hash=SHA256:([a-f0-9]{64})/', $line, $m)) {
                    ++$hashes;
                    hash_update($hash, $m[1]);
                }
            }
        });
        if (!$count || $tail !== '' || ($copy && $hashes !== $count)) $this->run->fail('packets');
        return [$start,$end,hash_final($hash)];
    }

    public function compare(array $source, array $output): void
    {
        if (count($source['streams']) !== count($output['streams']) || count($source['chapters']) !== count($output['chapters'])) {
            $this->run->fail('stream_count');
        }
        $this->tags($source['format'], $output['format']);
        foreach ($source['chapters'] as $i => $chapter) {
            $other = $output['chapters'][$i];
            $this->tags($chapter, $other);
            foreach (['start_time','end_time'] as $k) if (abs($chapter[$k]-$other[$k]) > .001) $this->run->fail('chapter');
        }
        foreach ($source['streams'] as $i => $a) {
            $b = $output['streams'][$i];
            $copy = !isset($this->run->tracks[$i]);
            if (!$copy && count($source['streams']) === 1 && $source['format']['format_name'] !== $output['format']['format_name']) {
                unset($a['disposition']['default'], $b['disposition']['default']);
            }
            $this->tags($a, $b);
            $fields = ['codec_type','disposition','channels','channel_layout'];
            if ($copy) $fields = array_merge($fields, ['codec_name','sample_rate','width','height','pix_fmt','r_frame_rate',
                'color_range','color_space','color_transfer','color_primaries','side_data_list','extradata_hash']);
            foreach ($fields as $key) if (($a[$key] ?? null) !== ($b[$key] ?? null)) $this->run->fail('stream_properties');
            if (!$copy) {
                $t = $this->run->tracks[$i];
                if ($t['outputCodec'] !== $b['codec_name'] || $t['outputSampleRate'] !== (int)$b['sample_rate']) $this->run->fail('encoding');
                $this->run->tracks[$i]['outputTimeline'] = $this->timeline($output['format']['filename'], $b);
            }
            [$s,$e,$digest] = $this->packets($source['format']['filename'], $i, $copy);
            [$x,$y,$actual] = $this->packets($output['format']['filename'], $i, $copy);
            if ($copy && $digest !== $actual) $this->run->fail('copied_packets');
            $limit = $copy ? .002 : .002 + max(self::delay($a), self::delay($b));
            if (abs($x-$s) > $limit || abs($y-$e) > $limit || abs(($y-$x)-($e-$s)) > 2*$limit) $this->run->fail('timeline');
            if (!$copy) $this->run->tracks[$i] += ['inputStart'=>$s,'outputStart'=>$x,'inputDuration'=>$e-$s,'outputDuration'=>$y-$x,
                'outputChannels'=>$b['channels'],'outputChannelLayout'=>$b['channel_layout']];
        }
    }

    private static function delay(array $s): float
    {
        return (['aac'=>1024,'opus'=>960,'mp3'=>2304,'vorbis'=>2048][$s['codec_name']] ?? 1) / (int)$s['sample_rate'];
    }
}
