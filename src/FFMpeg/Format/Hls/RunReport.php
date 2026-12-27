<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls;

use Symfony\Component\Process\Process;

/** One opt-in execution snapshot. Only SDK-selected fields belong here. */
final class RunReport implements \JsonSerializable
{
    private array $data = ['schema' => 1, 'status' => 'pending'];
    private int $started;
    private string $stage;

    public function jsonSerialize(): array { return $this->data; }

    /** @internal */
    public function isRunning(): bool { return $this->data['status'] === 'running'; }

    /** @internal */
    public function assertFresh(): void
    {
        if ($this->data['status'] !== 'pending') throw new \LogicException('Use a new report for each execution.');
    }

    /** @internal */
    public function begin(string $operation): void
    {
        $this->assertFresh();
        $this->data['status'] = 'running';
        $this->data['operation'] = $operation;
        $this->data['runtime'] = ['php' => PHP_VERSION, 'architecture' => php_uname('m')];
        $this->stage = 'prepare';
        $this->started = hrtime(true);
    }

    /** @internal */
    public function stage(string $next, array $fields = []): void
    {
        if (!$this->isRunning()) throw new \LogicException('A running report is required.');
        $now = hrtime(true);
        $this->data['elapsedMs'][$this->stage] = round(($now - $this->started) / 1e6, 3);
        $this->started = $now;
        $this->stage = $next;
        $this->data += $fields;
    }

    /** @internal */
    public function complete(array $artifacts): void
    {
        $this->stage('complete', ['artifacts' => $artifacts]);
        $this->data['status'] = 'success';
    }

    /** @internal */
    public function fail(\Throwable $error): void
    {
        if (!$this->isRunning()) throw new \LogicException('A running report is required.');
        $category = match (true) {
            $error instanceof \InvalidArgumentException => 'invalid_input',
            $error instanceof \LengthException => 'limit',
            $error instanceof \UnexpectedValueException => 'validation',
            $error instanceof \RuntimeException => 'runtime',
            default => 'other',
        };
        $this->stage('failed', ['failure' => ['stage' => $this->stage, 'category' => $category]]);
        $this->data['status'] = 'failed';
    }

    /** @internal Do not retain binary paths, build banners or stderr. */
    public static function version(string $banner): ?string
    {
        return preg_match('/^ff(?:mpeg|probe) version n?(\d+(?:\.\d+){1,3})\b/', $banner, $m) ? $m[1] : null;
    }

    /** @internal */
    public function probe(string $tool, string $binary, float $timeout): void
    {
        $process = new Process([$binary, '-version']);
        $process->setTimeout(min(5, $timeout));
        try {
            $version = $process->run() === 0 ? self::version($process->getOutput()) : null;
        } catch (\Symfony\Component\Process\Exception\RuntimeException $error) {
            $version = null;
        }
        $this->data['tools'][$tool] = $version;
        if ($version === null) $this->data['warnings'][] = $tool.'_version_unknown';
    }

    /** @internal */
    public static function fingerprint(string $path, ?callable $cancelled = null): string
    {
        $stream = fopen($path, 'rb');
        if (!$stream) throw new \RuntimeException('Cannot open recovery source.');
        $hash = hash_init('sha256');
        try {
            while (!feof($stream)) {
                if ($cancelled && $cancelled()) throw new \RuntimeException('Recovery cancelled.');
                if (!hash_update_stream($hash, $stream, 1048576) && !feof($stream)) {
                    throw new \RuntimeException('Cannot hash recovery source.');
                }
            }
        } finally {
            fclose($stream);
        }
        return hash_final($hash);
    }
}
