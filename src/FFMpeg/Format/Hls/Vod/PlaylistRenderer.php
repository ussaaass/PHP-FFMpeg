<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

final class PlaylistRenderer
{
    public function __construct(private bool $measuredBandwidth = false) {}

    /** @param callable(string,string):string $resolve Receives kind ('playlist' or 'object') and ID. */
    public function render(MediaIndex $index, array $selection, callable $resolve): array
    {
        [$selected, $audio, $video] = $this->select($index, $selection);
        $uri = $this->resolver($resolve);
        $target = $this->target($selected);
        $master = $this->master($audio, $video, $uri, $target);
        $media = [];
        foreach ($selected as $id => $track) {
            $media[$id] = $this->media($track, $index->sizes(), $target, $uri);
        }
        return compact('master', 'media');
    }

    public function renderMaster(MediaIndex $index, array $selection, callable $resolve): string
    {
        [$selected, $audio, $video] = $this->select($index, $selection);
        return $this->master($audio, $video, $this->resolver($resolve), $this->measuredBandwidth ? $this->target($selected) : 0);
    }

    /** Pass the same authorized selection used for the master to preserve its shared target duration. */
    public function renderMedia(MediaIndex $index, array $selection, string $trackId, callable $resolve): string
    {
        [$selected] = $this->select($index, $selection);
        if (!isset($selected[$trackId])) throw new \InvalidArgumentException('Track outside selection.');
        return $this->media($selected[$trackId], $index->sizes(), $this->target($selected), $this->resolver($resolve));
    }

    /** Parameters for vodAacConfig in playlist order. Audio-only selections must follow player level order. */
    public function aacTiming(MediaIndex $index, array $selection): ?array
    {
        [, $audio, $video] = $this->select($index, $selection);
        if (!$audio) return null;
        $tracks = [];
        $first = reset($audio);
        $rate = $first['timescale'];
        $ticks = $first['durationTicks'];
        foreach ($audio as $track) {
            // Only cross-multiply subsecond remainders to stay within 64-bit integers.
            $scale = $track['timescale'];
            $duration = $track['durationTicks'];
            if (intdiv($ticks, $rate) !== intdiv($duration, $scale)
                || ($ticks % $rate) * $scale !== ($duration % $scale) * $rate
                || ($track['paddingSamples'] > 0 && $track['packetTicks'] % 1024 !== 0)) {
                throw new \UnexpectedValueException('Incompatible AAC playback timing.');
            }
            $segments = $track['segments'];
            $tracks[] = ['sampleRate' => $track['timescale'], 'primingSamples' => $track['primingSamples'],
                'validSamples' => $track['durationTicks'], 'paddingSamples' => $track['paddingSamples'],
                'lastSequence' => $segments[array_key_last($segments)]['sequence']];
        }
        return ['tracks' => $tracks, 'audioOnly' => !$video];
    }

    private function select(MediaIndex $index, array $selection): array
    {
        $tracks = $index->tracks();
        $audio = $video = $selected = [];
        foreach ($selection as $id) {
            if (!is_string($id) || !isset($tracks[$id]) || isset($selected[$id])) {
                throw new \InvalidArgumentException('Unknown or duplicate selection.');
            }
            $track = $selected[$id] = $tracks[$id];
            if ($track['codec'] === 'mp4a.40.2') {
                $audio[$id] = $track;
            } else {
                $video[$id] = $track;
            }
        }
        if (!$selected) {
            throw new \InvalidArgumentException('Empty selection.');
        }
        return [$selected, $audio, $video];
    }

    private function target(array $selected): int
    {
        $target = 1;
        foreach ($selected as $track) {
            $target = max($target, 1 + intdiv(max(array_column($track['segments'], 'durationTicks')) - 1, $track['timescale']));
        }
        return $target;
    }

    private function resolver(callable $resolve): callable
    {
        $urls = [];
        return static function (string $kind, string $id) use (&$urls, $resolve): string {
            $url = $urls[$kind][$id] ??= $resolve($kind, $id);
            if (!is_string($url) || $url === '' || preg_match('/[\x00-\x20\x7f"#\\\\]/', $url)) {
                throw new \InvalidArgumentException('Unsafe HLS URI.');
            }
            return $url;
        };
    }

    /** RFC 8216 §4.1: consecutive media segments spanning 0.5 to 1.5 target durations. */
    private function rates(array $track, int $target, int &$budget): array
    {
        $scale = $track['timescale'];
        $segments = $track['segments'];
        $count = count($segments);
        $half = $target * $scale / 2;
        $peak = $total = 0;
        foreach ($segments as $start => $segment) {
            $total += $segment['lengthBytes'];
            $bytes = $ticks = 0;
            for ($i = $start; $i < $count; ++$i) {
                if (--$budget < 0) throw new \LengthException('Excessive HLS bandwidth windows.');
                $ticks += $segments[$i]['durationTicks'];
                if ($ticks > 3 * $half) break;
                $bytes += $segments[$i]['lengthBytes'];
                if ($ticks >= $half) $peak = max($peak, $bytes * 8 * $scale / $ticks);
            }
        }
        $average = $total * 8 * $scale / $track['durationTicks'];
        if (max($peak, $average) > ReleasePlan::MAX_SAFE / 2) throw new \LengthException('Excessive HLS bandwidth.');
        return [(int) ceil($peak ?: $average), (int) ceil($average)];
    }

    private function master(array $audio, array $video, callable $uri, int $target): string
    {
        $rates = [];
        $peak = $average = 0;
        $budget = 4000000;
        foreach ($audio + $video as $id => $track) {
            $rates[$id] = $this->measuredBandwidth ? $this->rates($track, $target, $budget) : [$track['bandwidth'], 0];
            if (isset($audio[$id])) {
                $peak = max($peak, $rates[$id][0]);
                $average = max($average, $rates[$id][1]);
            }
        }
        $master = ['#EXTM3U', '#EXT-X-VERSION:7'];
        if ($video) {
            foreach ($audio as $id => $track) {
                $master[] = sprintf('#EXT-X-MEDIA:TYPE=AUDIO,GROUP-ID="audio",NAME="%s",LANGUAGE="%s",CHANNELS="%d",DEFAULT=%s,AUTOSELECT=YES,URI="%s"',
                    $track['name'], $track['language'], $track['channels'], $track['default'] ? 'YES' : 'NO', $uri('playlist', $id));
            }
        }
        foreach ($video ?: $audio as $id => $track) {
            $shared = $video && $audio;
            $master[] = '#EXT-X-STREAM-INF:BANDWIDTH='.($rates[$id][0] + ($shared ? $peak : 0))
                .($this->measuredBandwidth ? ',AVERAGE-BANDWIDTH='.($rates[$id][1] + ($shared ? $average : 0)) : '')
                .',CODECS="'.$track['codec'].($shared ? ',mp4a.40.2' : '').'"'
                .($video ? ',RESOLUTION='.$track['resolution'] : '').($shared ? ',AUDIO="audio"' : '');
            $master[] = $uri('playlist', $id);
        }
        return implode("\n", $master)."\n";
    }

    private function media(array $track, array $sizes, int $target, callable $uri): string
    {
        $lines = ['#EXTM3U', '#EXT-X-VERSION:7', '#EXT-X-TARGETDURATION:'.$target, '#EXT-X-PLAYLIST-TYPE:VOD',
            '#EXT-X-MEDIA-SEQUENCE:'.$track['segments'][0]['sequence']];
        foreach (array_merge([$track['init']], $track['segments']) as $i => $unit) {
            $key = $unit['objectId'];
            $url = $uri('object', $key);
            $range = $unit['lengthBytes'] < $sizes[$key] ? $unit['lengthBytes'].'@'.$unit['offsetBytes'] : null;
            if (!$i) {
                $lines[] = '#EXT-X-MAP:URI="'.$url.'"'.($range ? ',BYTERANGE="'.$range.'"' : '');
                continue;
            }
            $lines[] = sprintf('#EXTINF:%.9F,', $unit['durationTicks'] / $track['timescale']);
            if ($range) $lines[] = '#EXT-X-BYTERANGE:'.$range;
            $lines[] = $url;
        }
        return implode("\n", $lines)."\n#EXT-X-ENDLIST\n";
    }
}
