<?php

declare(strict_types=1);

namespace FFMpeg\Metadata;

use FFMpeg\Exception\RuntimeException;

/** Explicit local source operation, independent of save(), filters and FFProbe caches. */
final class MetadataSanitizer
{
    public function __construct(private string $ffmpeg = 'ffmpeg', private string $ffprobe = 'ffprobe', private float $timeout = 300)
    {
        if (PHP_OS_FAMILY === 'Windows' || PHP_INT_SIZE !== 8 || !is_finite($timeout) || $timeout <= 0 || !$ffmpeg || !$ffprobe) {
            throw new RuntimeException('Invalid metadata runtime.');
        }
    }

    public function inspect(string $source, ?MetadataPolicy $policy = null): MetadataReport
    {
        return $this->operate($source, null, $policy);
    }

    public function sanitize(string $source, string $target, ?MetadataPolicy $policy = null): MetadataReport
    {
        return $this->operate($source, $target, $policy);
    }

    private function operate(string $source, ?string $target, ?MetadataPolicy $policy): MetadataReport
    {
        $start = hrtime(true);
        $last = $start;
        $times = [];
        $stage = 'input';
        $advance = static function (string $next) use (&$times, &$last, &$stage): void {
            $now = hrtime(true);
            $times[$stage] = ($now - $last) / 1e9;
            $last = $now;
            $stage = $next;
        };
        $process = new MediaProcess($this->timeout);
        $probe = new MediaProbe($process, $this->ffprobe);
        $directory = $temp = $staged = null;
        try {
            if (str_contains($source, "\0") || str_contains($source, '://') || is_link($source)
                || !($source = realpath($source)) || !is_file($source) || !is_readable($source)) {
                throw new RuntimeException('Local source required.');
            }
            $original = stat($source);
            $input = $probe->read($source);
            $advance('plan');
            $summary = ['schema' => 1, 'policy' => 'allowlist-v1', 'inputBytes' => $original['size'],
                'streams' => count($input['streams']), 'programs' => count($input['programs']),
                'chapters' => count($input['chapters']), 'tagCounts' => self::inventory($input),
                'warnings' => ['probe-visible-only', 'content-not-sanitized', 'private-fields-unverified']];
            try {
                $plan = new RemuxPlan($source, $input, $policy ?? MetadataPolicy::privacy());
            } catch (RuntimeException|\InvalidArgumentException $unsupported) {
                if ($target === null) {
                    return new MetadataReport($summary + ['status' => 'unsupported', 'verified' => false]);
                }
                throw $unsupported;
            }
            $summary += $plan->summary;
            if ($target === null) {
                return new MetadataReport($summary + ['status' => 'planned', 'verified' => false]);
            }
            $advance('stage');
            [$destination, $directory] = self::stage($source, $target);
            $temp = $directory.'/media.'.strtolower(pathinfo($source, PATHINFO_EXTENSION));
            $advance('remux');
            $process->run($plan->command($this->ffmpeg, $source, $temp));
            $staged = new StagedOutput($temp);
            $staged->pin();
            $advance('digestBefore');
            $digest = $staged->digest($process);
            $advance('probeOutput');
            $output = $probe->read($temp);
            $advance('verify');
            $staged->check();
            if (($output['format']['filename'] ?? null) !== $temp || ($output['format']['size'] ?? null) !== (string) filesize($temp)) {
                throw new RuntimeException('Output probe identity mismatch.');
            }
            $generated = RemuxVerifier::verify($plan, $output);
            $before = $probe->packets($source, array_column($plan->streams, 'index'));
            $staged->check();
            $after = $probe->packets($temp, array_keys($plan->streams));
            $staged->check();
            if ($before !== $after) {
                throw new RuntimeException('Packet mismatch.');
            }
            $decode = [$this->ffmpeg, '-nostdin', '-v', 'error', '-xerror', '-protocol_whitelist', 'file', '-i', $temp];
            foreach ($plan->streams as $i => $stream) {
                if ($stream['codec_type'] !== 'subtitle') {
                    array_push($decode, '-map', '0:'.$i);
                }
            }
            $process->run([...$decode, '-f', 'null', '-']);
            $staged->check();
            $advance('digestAfter');
            if ($digest !== $staged->digest($process)) {
                throw new RuntimeException('Output content changed.');
            }
            clearstatcache(true, $source);
            $current = stat($source);
            $identity = array_flip(['dev', 'ino', 'size', 'mtime', 'ctime']);
            if (!$current || array_intersect_key($original, $identity) !== array_intersect_key($current, $identity)) {
                throw new RuntimeException('Source changed.');
            }
            $advance('publish');
            $process->check();
            $size = $staged->publish($destination);
            $advance('done');

            return new MetadataReport($summary + ['status' => 'published', 'verified' => true, 'generated' => $generated,
                'checks' => ['freshProbe', 'tags', 'playback', 'packetTimelineAndPayload', 'audioVideoDecode', 'fileDigest', 'publishedIdentity'],
                'outputBytes' => $size, 'seconds' => $times, 'totalSeconds' => ($last - $start) / 1e9]);
        } catch (\Throwable $error) {
            // Do not chain process diagnostics, source paths or retained values.
            throw new RuntimeException('Metadata sanitization failed: '.$stage.'.');
        } finally {
            $staged?->close();
            if ($temp !== null) {
                @unlink($temp);
            }
            if ($directory !== null) {
                @rmdir($directory);
            }
        }
    }

    private static function inventory(array $input): array
    {
        $counts = ['format' => count($input['format']['tags'] ?? [])];
        foreach (['streams', 'chapters'] as $key) {
            foreach ($input[$key] as $item) {
                $type = $item['codec_type'] ?? 'chapter';
                $counts[$type] = ($counts[$type] ?? 0) + count($item['tags'] ?? []);
            }
        }

        return $counts;
    }

    private static function stage(string $source, string $target): array
    {
        if ($target === '' || str_contains($target, "\0") || str_contains($target, '://') || str_ends_with($target, '/')
            || strtolower(pathinfo($target, PATHINFO_EXTENSION)) !== strtolower(pathinfo($source, PATHINFO_EXTENSION))
            || !($parent = realpath(dirname($target))) || !is_dir($parent) || !is_writable($parent)) {
            throw new RuntimeException('Invalid destination.');
        }
        $destination = $parent.'/'.basename($target);
        clearstatcache(true, $destination);
        if (file_exists($destination) || is_link($destination)) {
            throw new RuntimeException('Destination exists.');
        }
        $directory = $parent.'/.f09-'.bin2hex(random_bytes(16));
        if (!@mkdir($directory, 0700)) {
            throw new RuntimeException('Cannot stage.');
        }

        return [$destination, $directory];
    }
}
