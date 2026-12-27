<?php

declare(strict_types=1);

namespace FFMpeg\Benchmark;

use Composer\Autoload\ClassLoader;
use FFMpeg\Capabilities\CpuCapacity;
use Symfony\Component\Process\Process;

/** @internal Private workspace and run-wide monotonic deadline. */
final class BenchmarkHost
{
    private string $dir;
    private int $origin;
    private ?string $stop = null;

    public function __construct(private array $plan, private ?\Closure $cancel = null)
    {
        $this->origin = hrtime(true);
        $this->dir = sys_get_temp_dir().'/f21-'.bin2hex(random_bytes(16));
        if (!mkdir($this->dir, 0700)) throw new \RuntimeException('Workspace unavailable.');
    }

    public function path(string $id): string { return $this->dir.'/'.$id.'.mp4'; }
    public function now(): int { return hrtime(true) - $this->origin; }

    public function stopReason(): ?string
    {
        if (!$this->stop) {
            try {
                if ($this->cancel && ($this->cancel)()) $this->stop = 'cancelled';
            } catch (\Throwable $e) {
                $this->stop = 'cancelled';
            }
            if ($this->now() >= $this->plan['deadline'] * 1000000000) $this->stop = 'deadline';
        }
        return $this->stop;
    }

    public function remove(string $id): void
    {
        $file = $this->path($id);
        if (is_file($file)) unlink($file);
    }

    public function bytes(): int
    {
        clearstatcache();
        $total = 0;
        foreach (new \FilesystemIterator($this->dir) as $file) $total += $file->getSize();
        return $total;
    }

    public function close(): void
    {
        foreach (new \FilesystemIterator($this->dir) as $file) {
            if ($file->isFile() || $file->isLink()) unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    public function command(array $args, ?int $until = null): string
    {
        if ($this->stopReason()) throw new \RuntimeException($this->stop);
        $until ??= $this->now() + $this->plan['timeout'] * 1000000000;
        $process = new Process($args, null, ['LC_ALL' => 'C'], null, null);
        try {
            $process->start();
            while ($process->isRunning()) {
                if ($this->stopReason() || $this->now() >= $until) throw new \RuntimeException($this->stop ?? 'timeout');
                if (strlen($process->getOutput()) + strlen($process->getErrorOutput()) > 2097152) {
                    throw new \RuntimeException('Output limit.');
                }
                usleep(5000);
            }
            if (!$process->isSuccessful() || strlen($process->getOutput()) > 2097152) throw new \RuntimeException('Tool failed.');
            if ($this->stopReason() || $this->now() >= $until) throw new \RuntimeException($this->stop ?? 'timeout');
            return $process->getOutput();
        } finally {
            if ($process->isRunning()) $process->stop(0.5);
        }
    }

    public function worker(string $action, array $args, ?int $until = null): array
    {
        $autoload = dirname((new \ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
        $output = $this->command([PHP_BINARY, __DIR__.'/worker.php', $autoload, $action, (string) $this->plan['timeout'], ...$args], $until);
        return json_decode($output, true, 32, JSON_THROW_ON_ERROR);
    }

    public static function orderedTrials(array $encoders, array $depths): array
    {
        $trials = [];
        foreach ($encoders as $encoder) {
            if (!isset($depths[$encoder])) throw new \UnexpectedValueException('Missing encoder trial.');
            $trials[$encoder] = $depths[$encoder];
        }
        return $trials;
    }

    public function environment(): array
    {
        $capacity = (new CpuCapacity())->inspect();
        $cpu = null;
        if (PHP_OS_FAMILY === 'Darwin') {
            try {
                $cpu = trim($this->command(['/usr/sbin/sysctl', '-n', 'machdep.cpu.brand_string']));
            } catch (\RuntimeException $e) {
                $cpu = null;
            }
        } elseif (is_readable('/proc/cpuinfo') && preg_match('/^model name\s*:\s*(.+)$/m', file_get_contents('/proc/cpuinfo'), $m)) {
            $cpu = trim($m[1]);
        }
        $build = explode("\n", $this->command(['ffmpeg', '-version']));
        $flags = preg_split('/\s+/', implode(' ', $build));
        $features = array_values(preg_grep('/^--(?:enable|disable)-[a-z0-9_-]+$/D', $flags));
        $memory = is_readable('/sys/fs/cgroup/memory.max') ? trim(file_get_contents('/sys/fs/cgroup/memory.max')) : '';
        // F01 enumerates its own inventory order. Keep the caller's execution order in evidence.
        $depths = $this->worker('trial', $this->plan['encoders'])['video'];
        $trials = self::orderedTrials($this->plan['encoders'], $depths);
        return ['php' => PHP_VERSION, 'os' => PHP_OS_FAMILY, 'release' => php_uname('r'), 'arch' => php_uname('m'),
            'cpu' => $cpu, 'capacity' => $capacity, 'memoryLimit' => ctype_digit($memory) ? (int) $memory : null,
            'ffmpeg' => $build[0], 'features' => $features, 'buildHash' => hash('sha256', implode("\n", $build)),
            'ffprobe' => explode("\n", $this->command(['ffprobe', '-version']))[0],
            'trials' => $trials];
    }

    public static function recipe(array $p): array
    {
        $height = $p['height'];
        $size = intdiv($height * 16, 9).'x'.$height;
        $base = 'testsrc2=size='.$size.':rate='.$p['fps'];
        $filter = match ($p['sample']) {
            'local' => 'scale='.$size.':out_color_matrix=bt709:out_range=tv,fps='.$p['fps'].',setsar=1,setpts=PTS-STARTPTS',
            'still' => $base.',trim=end_frame=1,loop=loop=-1:size=1:start=0',
            'motion' => $base,
            'fast' => $base.',scroll=h=0.09:v=0.06',
            'texture' => $base.',noise=alls=12:allf=t+u:all_seed=123',
        };
        return ['filter' => $filter, 'seed' => $p['sample'] === 'texture' ? 123 : null,
            'resolution' => $size, 'frames' => $p['fps'] * $p['seconds'], 'timeBase' => '1/90000',
            'pixelFormat' => 'yuv420p', 'depth' => 8, 'color' => 'bt709/tv', 'generator' => 'libx264/crf0/ultrafast'];
    }

    public static function colors(): array
    {
        return ['-pix_fmt', 'yuv420p', '-colorspace', 'bt709', '-color_range', 'tv', '-color_trc', 'bt709',
            '-color_primaries', 'bt709', '-video_track_timescale', '90000'];
    }

    public function prepare(?string $file): array
    {
        $p = $this->plan;
        $recipe = self::recipe($p);
        $input = ['-f', 'lavfi', '-i', $recipe['filter']];
        if ($file !== null) {
            // Do not let input manifests fetch network resources or follow auxiliary files.
            $input = ['-protocol_whitelist', 'file', '-format_whitelist', 'mov,matroska,webm,avi', '-threads', '1',
                '-i', $file, '-map', '0:v:0', '-vf', $recipe['filter']];
        }
        $ref = $this->path('ref');
        if ($p['diskMiB'] < 16 || disk_free_space($this->dir) < $p['diskMiB'] * 1048576) {
            throw new \RuntimeException('Insufficient workspace.');
        }
        $limit = min(1073741824, $p['diskMiB'] * 1048576);
        $this->command(['ffmpeg', '-nostdin', '-v', 'error', '-n', '-filter_threads', '1', ...$input,
            '-an', '-sn', '-dn', '-map_metadata', '-1', '-frames:v', (string) $recipe['frames'], '-threads', '1',
            '-c:v', 'libx264', '-preset', 'ultrafast', '-crf', '0', ...self::colors(), '-fs', (string) $limit, $ref]);
        $media = $this->inspect($ref, 'h264');
        if ($media['bytes'] > $limit || !chmod($ref, 0400)) throw new \RuntimeException('Invalid sample.');
        return $recipe + ['sha256' => hash_file('sha256', $ref), 'media' => $media];
    }

    /** Validate every packet on the constant frame grid. Encodes disable B frames. */
    public function inspect(string $path, string $codec, ?int $until = null): array
    {
        $json = $this->command(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-count_frames', '-show_entries',
            'stream=codec_name,width,height,nb_read_frames,pix_fmt,color_space,color_range,color_transfer,color_primaries,time_base,duration_ts,sample_aspect_ratio:packet=pts,duration,size',
            '-of', 'json', $path], $until);
        $probe = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        $stream = $probe['streams'][0] ?? [];
        $size = 0;
        $ticks = intdiv(90000, $this->plan['fps']);
        foreach ($probe['packets'] ?? [] as $i => $packet) {
            if (($packet['pts'] ?? null) !== $i * $ticks || ($packet['duration'] ?? null) !== $ticks
                || !ctype_digit((string) ($packet['size'] ?? '')) || (int) $packet['size'] < 1) throw new \RuntimeException('Packet mismatch.');
            $size += (int) $packet['size'];
        }
        $media = ['stream' => $stream, 'packets' => count($probe['packets'] ?? []), 'payload' => $size, 'bytes' => filesize($path)];
        self::checkMedia($media, $this->plan, $codec);
        return $media;
    }

    public static function checkMedia(array $media, array $p, string $codec): void
    {
        $frames = $p['fps'] * $p['seconds'];
        $s = $media['stream'];
        $expected = ['codec_name' => $codec, 'width' => intdiv($p['height'] * 16, 9), 'height' => $p['height'],
            'nb_read_frames' => (string) $frames, 'time_base' => '1/90000', 'duration_ts' => 90000 * $p['seconds'],
            'sample_aspect_ratio' => '1:1', 'pix_fmt' => 'yuv420p', 'color_space' => 'bt709', 'color_range' => 'tv',
        ];
        foreach (['color_primaries', 'color_transfer'] as $tag) {
            if (isset($s[$tag]) && !in_array($s[$tag], ['unknown', 'bt709'], true)) throw new \UnexpectedValueException('Invalid SDR tag.');
        }
        foreach ($expected as $key => $value) {
            if (($s[$key] ?? null) !== $value) throw new \UnexpectedValueException('Unexpected stream '.$key);
        }
        if ($media['packets'] !== $frames || !is_int($media['payload']) || !is_int($media['bytes'])
            || $media['payload'] <= 0 || $media['bytes'] <= $media['payload'] || $media['bytes'] > 1073741824) {
            throw new \UnexpectedValueException('Invalid media counts.');
        }
    }
}
