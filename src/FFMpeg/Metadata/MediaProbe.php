<?php

declare(strict_types=1);

namespace FFMpeg\Metadata;

use FFMpeg\Exception\RuntimeException;

/** @internal No result is cached, including when the pathname repeats. */
final class MediaProbe
{
    public function __construct(private MediaProcess $process, private string $binary) {}

    public function read(string $file): array
    {
        $json = $this->process->run([$this->binary, '-v', 'error', '-protocol_whitelist', 'file',
            '-show_format', '-show_streams', '-show_chapters', '-show_programs', '-show_data_hash', 'sha256', '-of', 'json', $file]);
        $info = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!isset($info['format']['format_name'], $info['streams'], $info['programs'], $info['chapters'])
            || !$info['streams'] || count($info['streams']) > 64 || count($info['chapters']) > 256) {
            throw new RuntimeException('Invalid or excessive media geometry.');
        }
        foreach ($info['streams'] as $i => $stream) {
            if (($stream['index'] ?? null) !== $i || !isset($stream['codec_type'], $stream['disposition'])) {
                throw new RuntimeException('Invalid stream identity.');
            }
        }

        return $info;
    }

    /** Hash packet payloads and timing per track, ignoring only physical offsets and interleaving. */
    public function packets(string $file, array $indices): array
    {
        $hashes = [];
        foreach ($indices as $index) {
            $hashes[$index] = hash_init('sha256');
        }
        $pending = '';
        $counts = array_fill_keys($indices, 0);
        $this->process->run([$this->binary, '-v', 'error', '-protocol_whitelist', 'file', '-show_packets',
            '-show_data_hash', 'sha256', '-of', 'compact=p=0', $file],
            static function (string $chunk) use (&$pending, &$counts, $hashes): void {
                $lines = explode("\n", $pending.$chunk);
                $pending = array_pop($lines);
                if (strlen($pending) > 65536) {
                    throw new RuntimeException('Packet description too long.');
                }
                foreach ($lines as $line) {
                    if (!preg_match('/^codec_type=\w+\|stream_index=(\d+)\|/', $line, $match)) {
                        throw new RuntimeException('Unexpected packet syntax.');
                    }
                    $i = (int) $match[1];
                    if (isset($hashes[$i])) {
                        if (!preg_match('/\|data_hash=SHA256:[a-f0-9]{64}(?:\||$)/D', $line)) {
                            throw new RuntimeException('Missing packet digest.');
                        }
                        ++$counts[$i];
                        hash_update($hashes[$i], preg_replace('/\|pos=-?\d+\|/', '|', substr($line, strlen($match[0])), 1)."\n");
                    }
                }
            });
        if ($pending !== '' || in_array(0, $counts, true)) {
            throw new RuntimeException('Incomplete packet scan.');
        }

        return array_values(array_map('hash_final', $hashes));
    }
}
