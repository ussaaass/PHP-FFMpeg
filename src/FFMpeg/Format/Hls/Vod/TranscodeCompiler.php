<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

/** @internal Compile a probed source into single-track MP4 outputs. */
final class TranscodeCompiler
{
    public static function isSdrCandidate(array $source): bool
    {
        if (in_array($source['color_transfer'] ?? '', ['smpte2084', 'arib-std-b67'], true)) return false;
        foreach ($source['side_data_list'] ?? [] as $side) {
            if (($side['rotation'] ?? 0) !== 0 || preg_match('/DOVI|Mastering display|Content light|HDR/i', $side['side_data_type'] ?? '')) return false;
        }
        return true;
    }

    public function compile(array $plan, string $path, array $streams, int $threads, bool $shared, int $maxOutputPixels,
        ?string $isolated = null, int $maxInputPixels = PHP_INT_MAX, ?int $threadBudget = null, string $videoBackend = 'software',
        ?PackagingSession $resume = null, bool $seekVideo = false): array
    {
        $seeks = [];
        $sources = array_column($streams, null, 'index');
        $videos = array_filter($plan['outputs'], static fn ($output) => isset($output['height']));
        $input = ['-xerror', '-filter_threads', (string) $threads, '-filter_complex_threads', (string) $threads,
            '-threads', (string) $threads, '-protocol_whitelist', 'file', '-i', $path];
        $videoInput = $input;
        $pipeline = in_array($videoBackend, VideoToolbox::DECODE_BACKENDS, true);
        $lanczos = $videoBackend === 'videotoolbox-lanczos';
        $tracks = $jobs = $filters = [];
        $micros = $plan['micros'];
        $audioDuration = null;
        $inputPixels = $outputPixels = 0;
        $allocation = array_fill_keys(array_keys($plan['outputs']), 1);
        $copies = $hardware = [];
        foreach ($plan['outputs'] as $id => $output) if (!empty($output['copy'])) $allocation[$id] = 0;
        if ($videos) {
            $video = $plan['videoStream'] ?? array_search('video', array_column($streams, 'codec_type', 'index'), true);
            if ($video === false) throw new \InvalidArgumentException('Missing video stream.');
            $source = $sources[$video] ?? [];
            [$ticks, $scale] = $this->duration($source, 'video');
            $inputPixels = ($source['width'] ?? 0) * ($source['height'] ?? 0);
            if ($inputPixels > $maxInputPixels) throw new \LengthException('Input pixel budget exceeded.');
            [$num, $den] = $plan['fps'] ?? array_map('intval', explode('/', $source['avg_frame_rate'] ?? '0/0') + [1 => 0]);
            if ($num < 1 || $num > 1000000 || $den < 1 || $den > $num || $num > 240 * $den) {
                throw new \InvalidArgumentException('Unsupported frame rate.');
            }
            $frames = self::rounded($ticks * $num, $scale * $den);
            $gop = self::rounded($micros * $num, 1000000 * $den);
            if (!$frames || !$gop || $gop > 65536) throw new \InvalidArgumentException('Unrepresentable GOP or clip.');
            $ticks = $frames * $den;
            $scale = $num;
            $micros = self::rounded($gop * $den * 1000000, $num);
            $factor = 1;
            while ($factor * $num < 10000) $factor *= 2;
            $fps = "fps=$num/$den:round=near";
            $branches = count(array_filter($videos, static fn ($v) => empty($v['copy']))) - (int) ($isolated !== null);
            if ($pipeline && $branches) {
                if (!in_array($source['codec_name'] ?? '', ['h264', 'hevc'], true) || ($source['pix_fmt'] ?? '') !== 'yuv420p'
                    || ($source['field_order'] ?? '') !== 'progressive' || !empty($source['disposition']['attached_pic'])) {
                    throw new \UnexpectedValueException('Expected progressive 8-bit H.264 or HEVC for VideoToolbox decode.');
                }
                $videoInput = array_merge(["-hwaccel:$video", 'videotoolbox', "-hwaccel_output_format:$video", 'videotoolbox_vld'], $input);
                if ($shared) $input = $videoInput;
                // Download once before splitting the hardware frames into software scale branches.
                if ($lanczos) $fps .= ',hwdownload,format=nv12';
            }
            if ($shared && $branches > 1) {
                $filters[] = "[0:$video]$fps,split=".$branches.implode('', array_map(
                    static fn ($i) => "[s$i]", range(0, $branches - 1)));
            }
            $weights = $widths = [];
            foreach ($videos as $id => $output) {
                $h = $output['height'];
                $w = $widths[$id] = $this->width($source, $h);
                $outputPixels += $w * $h;
                if ($outputPixels > $maxOutputPixels) throw new \LengthException('Output pixel budget exceeded.');
                if (!empty($output['copy'])) {
                    $tag = $output['codec'] === 'hevc' ? 'hvc1' : 'avc1';
                    if (!self::isSdrCandidate($source) || !empty($source['disposition']['attached_pic'])) {
                        throw new \UnexpectedValueException('Unsupported video copy source.');
                    }
                    if (($source['codec_tag_string'] ?? '') !== $tag || ($source['codec_name'] ?? '') !== $output['codec']
                        || $source['width'] !== $w || $source['height'] !== $h || ($source['pix_fmt'] ?? '') !== 'yuv420p'
                        || ($source['sample_aspect_ratio'] ?? '1:1') !== '1:1' || ($source['field_order'] ?? '') !== 'progressive') {
                        throw new CopyIncompatible($id, 'Incompatible video copy request.', 'video_format');
                    }
                    $copies[$id] = compact('source', 'num', 'den', 'gop', 'frames');
                    continue;
                }
                if ($videoBackend !== 'software') {
                    if (!self::isSdrCandidate($source)) throw new \UnexpectedValueException('VideoToolbox requires SDR input.');
                    continue;
                }
                $weights[$id] = $w * $h * ($output['codec'] === 'hevc' ? 2 : 1);
                if ($threadBudget === null) $allocation[$id] = $threads;
            }
            if ($threadBudget !== null) {
                // One slot per output is reserved first. Ties follow declaration order.
                for ($left = $threadBudget - array_sum($allocation); $left > 0; --$left) {
                    $best = null;
                    foreach ($weights as $id => $weight) {
                        if ($allocation[$id] >= $threads) continue;
                        if ($best === null || $weight * $allocation[$best] > $weights[$best] * $allocation[$id]) $best = $id;
                    }
                    if ($best === null) break;
                    ++$allocation[$best];
                }
            }
            $restarts = [];
            $sharedSeek = null;
            if ($resume) {
                foreach ($videos as $id => $output) {
                    if (isset($copies[$id])) continue;
                    $restart = $restarts[$id] = $resume->restartPipe($id, $ticks * $factor, $den * $factor, $gop);
                    if (!$seekVideo || isset($restart['complete'])) continue;
                    // Preserve the fps grid and leave at least one GOP of decoder preroll.
                    $start = intdiv($restart['base'] ?? 0, $den * $factor);
                    $seconds = intdiv(max(0, $start - $gop) * $den, $num);
                    if (!$shared || $isolated === $id) {
                        if ($seconds) $seeks[$id] = $seconds;
                    } elseif (!$copies && count($videos) === count($plan['outputs'])) {
                        $sharedSeek = min($sharedSeek ?? $seconds, $seconds);
                    }
                }
            }
            if ($sharedSeek) array_unshift($input, '-copyts', '-ss', (string) $sharedSeek);
            $i = 0;
            foreach ($videos as $id => $output) {
                $h = $output['height'];
                $w = $widths[$id];
                $encoderThreads = $allocation[$id];
                $hevc = $output['codec'] === 'hevc';
                // Profile and level are resolved from the actual init before building the index.
                $tracks[$id] = ['codec' => $hevc ? 'hvc1.1' : 'avc1.000000', 'resolution' => $w.'x'.$h,
                    'timescale' => $factor * $num, 'bandwidth' => $output['bitrate']];
                if (isset($copies[$id])) {
                    $jobs[$id] = ['expectedTicks' => $ticks * $factor, 'arguments' => ['-map', "0:$video", '-c:v', 'copy',
                        '-video_track_timescale', (string) ($factor * $num)]];
                    continue;
                }
                $resize = match ($videoBackend) {
                    'videotoolbox-pipeline' => "scale_vt=$w:$h,setsar=1",
                    'videotoolbox-lanczos' => "scale=$w:$h:flags=lanczos,setsar=1,format=yuv420p",
                    default => "scale=$w:$h,setsar=1,format=yuv420p",
                };
                if ($videoBackend !== 'software') {
                    $hardware[$id] = new VideoToolbox($output['codec'].'_videotoolbox', "testsrc2=size={$w}x{$h}:rate=$num/$den",
                        $gop, $output['bitrate'], $den * $factor, $frames);
                }
                $split = $shared && $branches > 1 && $id !== $isolated;
                $restart = $restarts[$id] ?? null;
                if (isset($restart['complete'])) {
                    if ($split) $filters[] = '[s'.($i++).']nullsink';
                    continue;
                }
                if ($restart) {
                    $start = intdiv($restart['base'], $den * $factor);
                    if ($sharedSeek && $isolated !== $id) $seeks[$id] = $sharedSeek;
                    $trim = isset($seeks[$id]) ? 'start_pts' : 'start_frame';
                    $resize = "trim=$trim=$start,setpts=PTS-STARTPTS,$resize";
                }
                if ($split) $filters[] = "[s$i]{$resize}[v$i]";
                $args = $split ? ['-map', "[v$i]"] : ['-map', "0:$video", '-vf', "$fps,$resize"];
                $codec = $hevc ? ['-c:v', 'libx265', '-tag:v', 'hvc1', '-x265-params',
                    "pools=none:frame-threads=$encoderThreads:open-gop=0:scenecut=0:bframes=2:log-level=error"]
                    : ['-c:v', 'libx264', '-sc_threshold', '0', '-bf', '2', '-flags', '+cgop'];
                // Extra hardware sync samples must not split the rendition ahead of its forced boundary.
                $codec = isset($hardware[$id]) ? array_merge($hardware[$id]->arguments(), $hevc ? ['-tag:v', 'hvc1'] : [],
                    ['-min_frag_duration', (string) intdiv($gop * $den * 1000000, $num)])
                    : array_merge($codec, ['-threads', (string) $encoderThreads, '-preset', 'fast', '-g', (string) $gop, '-b:v', (string) $output['bitrate']]);
                $jobs[$id] = ['expectedTicks' => $ticks * $factor, 'arguments' => array_merge($args, $codec, [
                    '-video_track_timescale', (string) ($factor * $num),
                ])];
                if ($restart) $jobs[$id]['firstSequence'] = $restart['first'];
                if ($split) ++$i;
                if ($id === $isolated) $jobs[$id]['arguments'] = array_merge($videoInput, $jobs[$id]['arguments']);
            }
        }
        foreach ($plan['outputs'] as $id => $output) {
            if (isset($videos[$id])) continue;
            $stream = $output['stream'];
            [$sourceTicks, $sourceScale] = $this->duration($sources[$stream] ?? [], 'audio');
            $ticks ??= $sourceTicks;
            $scale ??= $sourceScale;
            $rate = $output['sampleRate'];
            $samples = self::rounded($ticks * $rate, $scale);
            $available = self::rounded($sourceTicks * $rate, $sourceScale);
            // Allow a codec tail, never silently replace a missing section with silence.
            if (!$samples || abs($available - $samples) > 2048 || ($audioDuration !== null
                && $audioDuration[0] * $rate !== $samples * $audioDuration[1])) {
                throw new \UnexpectedValueException('Audio and release durations cannot be aligned.');
            }
            $audioDuration = [$samples, $rate];
            $tracks[$id] = ['codec' => 'mp4a.40.2', 'timescale' => $rate, 'bandwidth' => $output['bitrate']]
                + array_intersect_key($output, array_flip(['name', 'language', 'channels', 'default']));
            if (!empty($output['copy'])) {
                $audio = $sources[$stream];
                if (($audio['codec_name'] ?? '') !== 'aac' || ($audio['profile'] ?? '') !== 'LC'
                    || ($audio['codec_tag_string'] ?? '') !== 'mp4a' || (int) ($audio['sample_rate'] ?? 0) !== $rate
                    || ($audio['channels'] ?? 0) !== $output['channels'] || $sourceScale !== $rate || $sourceTicks !== $samples) {
                    throw new CopyIncompatible($id, 'Incompatible audio copy request.', 'audio_format');
                }
                $copies[$id] = ['source' => $audio];
                $jobs[$id] = ['expectedTicks' => $samples, 'primingSamples' => 1024, 'arguments' => [
                    '-map', "0:$stream", '-c:a', 'copy', '-frag_duration', (string) $micros]];
                continue;
            }
            $restart = $resume?->restartPipe($id, $samples);
            if (isset($restart['complete'])) continue;
            $trim = $restart ? 'start_sample='.$restart['base'].':' : '';
            $jobs[$id] = ['expectedTicks' => $samples, 'primingSamples' => 1024, 'arguments' => [
                '-map', "0:$stream", '-af', "aresample=$rate,atrim={$trim}end_sample=$samples,asetpts=N/SR/TB",
                '-c:a', 'aac', '-profile:a', 'aac_low', '-ar', (string) $rate, '-ac', (string) $output['channels'],
                '-b:a', (string) $output['bitrate'], '-threads', '1', '-frag_duration', (string) $micros,
            ]];
            if ($restart) $jobs[$id]['firstSequence'] = $restart['first'];
        }
        foreach ($jobs as $id => $job) {
            if (isset($job['firstSequence'])) array_push($jobs[$id]['arguments'], '-fragment_index', (string) ($job['firstSequence'] + 1));
        }
        if ($filters) array_push($input, '-filter_complex', implode(';', $filters));
        if (!$shared) {
            foreach ($jobs as $id => $job) $jobs[$id]['arguments'] = array_merge(isset($hardware[$id]) ? $videoInput : $input, $job['arguments']);
        }
        foreach ($seeks as $id => $seconds) {
            if (!$shared || $id === $isolated) array_unshift($jobs[$id]['arguments'], '-copyts', '-ss', (string) $seconds);
        }
        $release = new ReleasePlan($plan['versionId'], $tracks, $plan['layout'], $plan['join'], $plan['limit']);
        $nominal = [];
        foreach ($tracks as $id => $track) $nominal[$id] = intdiv($track['bandwidth'] * $micros + 7999999, 8000000);
        return [$release, $jobs, $shared ? $input : null, ['inputPixels' => $inputPixels, 'outputPixels' => $outputPixels,
            'encoderThreads' => $allocation, 'nominalFragmentBytes' => $nominal, 'fragmentMicros' => $micros,
        ] + ($seekVideo ? ['videoSeekSeconds' => $seeks] : []), $copies, $hardware];
    }

    private function duration(array $source, string $kind): array
    {
        $ticks = $source['duration_ts'] ?? null;
        if (($source['codec_type'] ?? '') !== $kind || ($source['start_pts'] ?? null) !== 0
            || !preg_match('~^1/([1-9][0-9]{0,6})$~D', $source['time_base'] ?? '', $match)
            || !is_int($ticks) || $ticks < 1 || $ticks > 86400 * (int) $match[1]) {
            throw new \UnexpectedValueException('Expected a zero-origin '.$kind.' stream with known duration up to 24 hours.');
        }
        return [$ticks, (int) $match[1]];
    }

    public function width(array $source, int $height): int
    {
        foreach ($source['side_data_list'] ?? [] as $data) {
            if ($data['rotation'] ?? 0) throw new \UnexpectedValueException('Rotated input requires normalization.');
        }
        $sar = $source['sample_aspect_ratio'] ?? '1:1';
        if (!preg_match('/^([1-9]\d{0,4}):([1-9]\d{0,4})$/D', $sar, $ratio)
            || ($source['width'] ?? 0) < 1 || ($source['height'] ?? 0) < 1) {
            throw new \UnexpectedValueException('Invalid input geometry.');
        }
        $width = 2 * self::rounded($height * $source['width'] * (int) $ratio[1], 2 * $source['height'] * (int) $ratio[2]);
        if ($width < 16 || $width > 8192) throw new \InvalidArgumentException('Unsupported output width.');
        return $width;
    }

    private static function rounded(int $value, int $divisor): int
    {
        return intdiv($value + intdiv($divisor, 2), $divisor);
    }
}
