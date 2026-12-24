<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

use Symfony\Component\Process\Process;

/** @internal Full packet preflight for trusted, immutable MP4 input. */
final class CopyProbe
{
    public function __construct(private string $binary, private float $timeout) {}

    /** One streaming pass, one independent timeline per selected absolute stream index. */
    public function check(string $path, array $copies, callable $cancelled): array
    {
        if (!$copies) return [];
        $streams = array_unique(array_map(static fn ($copy) => $copy['source']['index'], $copies));
        $select = count($streams) === 1 ? ['-select_streams', (string) reset($streams)] : [];
        $probe = new Process([$this->binary, '-v', 'error', '-protocol_whitelist', 'file', ...$select,
            '-show_entries', 'packet=stream_index,pts,dts,duration,flags,pos,size:packet_side_data=side_data_type,skip_samples,discard_padding',
            '-of', 'compact=p=0:nk=0', $path]);
        $probe->setTimeout($this->timeout);
        $probe->disableOutput();
        $file = fopen($path, 'rb');
        if (!$file) throw new \RuntimeException('Cannot read copy source.');
        $pending = '';
        $readers = [];
        $closing = false;
        try {
            foreach ($streams as $id => $index) {
                $readers[$index] = $this->timeline($file, $id, $copies[$id]);
                $readers[$index]->rewind();
            }
            $status = $probe->run(function ($type, $chunk) use (&$pending, &$closing, $readers, $cancelled) {
                if ($closing) return;
                if ($cancelled()) throw new \RuntimeException('Transcoding cancelled.');
                if ($type !== Process::OUT) throw new \UnexpectedValueException('Copy packet probe failed.');
                $lines = explode("\n", $pending.$chunk);
                $pending = array_pop($lines);
                if (strlen($pending) > 4096) throw new \UnexpectedValueException('Excessive copy packet data.');
                foreach ($lines as $line) {
                    if (trim($line) === '') continue;
                    if (!preg_match('/(?:^|\|)stream_index=(\d+)(?:\||$)/D', trim($line), $match)) {
                        throw new \UnexpectedValueException('Missing copy stream index.');
                    }
                    $index = (int) $match[1];
                    if (isset($readers[$index])) $readers[$index]->send($this->packet($line));
                }
            });
        } finally {
            // Process::stop drains unread output and may re-enter the callback after a validation failure.
            $closing = true;
            fclose($file);
            $probe->stop(0);
        }
        if ($status !== 0 || trim($pending) !== '') throw new \UnexpectedValueException('Incomplete copy packet probe.');
        foreach ($readers as $reader) $reader->send(null);
        $padding = [];
        foreach ($copies as $id => $copy) {
            $tail = $readers[$copy['source']['index']]->getReturn();
            if ($tail !== null) $padding[$id] = $tail;
        }
        return $padding;
    }

    private function timeline($file, string $id, array $copy): \Generator
    {
        $source = $copy['source'];
        $audio = $source['codec_type'] === 'audio';
        $cursor = $audio ? -1024 : null;
        $count = $padding = 0;
        if (!$audio) {
            $scaled = (int) substr($source['time_base'], 2) * $copy['den'];
            if ($scaled % $copy['num']) throw new CopyIncompatible($id, 'Inexact video copy timebase.', 'timebase');
            $step = intdiv($scaled, $copy['num']);
        }
        while (($p = yield) !== null) {
            $cursor ??= $p['dts'];
            $key = str_contains($p['flags'], 'K');
            if ($p['dts'] !== $cursor || $padding || str_contains($p['flags'], 'C')
                || (str_contains($p['flags'], 'D') && (!$audio || $count))) {
                throw new \UnexpectedValueException('Discontinuous or discarded copy packet.');
            }
            if ($audio) {
                $padding = $p['discard_padding'] ?? 0;
                if (!$key || $p['pts'] !== $cursor || ($p['skip_samples'] ?? 0) !== ($count ? 0 : 1024)
                    || $padding < 0 || $padding >= 1024 || $p['duration'] < 1 || $p['duration'] > 1024
                    || ($p['duration'] !== 1024 && ($padding || $cursor + $p['duration'] !== $source['duration_ts']))) {
                    throw new \UnexpectedValueException('Unverified AAC copy timing.');
                }
            } else {
                $first = $count % $copy['gop'] === 0;
                $frame = intdiv($p['pts'], $step);
                if ($first) $slots = [];
                if (isset($p['skip_samples']) || isset($p['discard_padding']) || $p['pts'] < 0 || isset($slots[$frame])) {
                    throw new \UnexpectedValueException('Invalid video copy presentation timestamps.');
                }
                if ($p['duration'] !== $step || $p['pts'] % $step || $frame >= $copy['frames']
                    || intdiv($frame, $copy['gop']) !== intdiv($count, $copy['gop']) || $key !== $first || ($first && $frame !== $count)) {
                    throw new CopyIncompatible($id, 'Video copy requires aligned closed GOPs and constant frame rate.', 'gop_or_rate');
                }
                $slots[$frame] = true;
                if ($first) $this->checkIdr($file, $id, $p, $source['codec_name'] === 'hevc');
            }
            $cursor += $p['duration'];
            ++$count;
        }
        if (!$count || ($audio ? $cursor - $padding !== $source['duration_ts']
            : $count !== $copy['frames'] || $count * $step !== $source['duration_ts'])) {
            throw new \UnexpectedValueException('Unverified copy endpoint.');
        }
        return $audio ? $padding : null;
    }

    private function packet(string $line): array
    {
        $packet = [];
        foreach (explode('|', trim($line)) as $field) {
            if ($field === '') continue;
            [$name, $value] = explode('=', $field, 2) + [1 => ''];
            // FFprobe 9 qualifies side-data keys; earlier releases use bare names.
            $separator = strrpos($name, ':');
            if ($separator !== false) $name = substr($name, $separator + 1);
            if ($name === 'side_data_type' && $value === 'Skip Samples') continue;
            if (isset($packet[$name]) || ($name !== 'flags' && !preg_match('/^-?\d+$/D', $value))) {
                throw new \UnexpectedValueException('Unsupported copy packet metadata.');
            }
            $packet[$name] = $name === 'flags' ? $value : (int) $value;
        }
        if (!isset($packet['pts'], $packet['dts'], $packet['duration'], $packet['flags'], $packet['pos'], $packet['size'])
            || $packet['pos'] < 0 || $packet['size'] < 1) {
            throw new \UnexpectedValueException('Missing copy packet metadata.');
        }
        return $packet;
    }

    private function checkIdr($file, string $id, array $packet, bool $hevc): void
    {
        $pos = $packet['pos'];
        $left = $packet['size'];
        // The container sync flag alone also admits HEVC CRA and non-IDR intra frames.
        while ($left >= 5 && $pos >= 0 && fseek($file, $pos) === 0) {
            $header = fread($file, 5);
            if (strlen($header) !== 5) break;
            $size = unpack('N', $header)[1];
            if (!$size || $size > $left - 4) break;
            $type = $hevc ? (ord($header[4]) >> 1) & 63 : ord($header[4]) & 31;
            if ($hevc ? in_array($type, [19, 20], true) : $type === 5) return;
            if ($hevc ? $type === 21 : $type === 1) throw new CopyIncompatible($id, 'Non-IDR copy boundary.', 'non_idr');
            if ($hevc ? $type < 32 : $type < 6) break;
            $pos += $size + 4;
            $left -= $size + 4;
        }
        throw new \UnexpectedValueException('Expected a length-prefixed IDR at the copy boundary.');
    }
}
