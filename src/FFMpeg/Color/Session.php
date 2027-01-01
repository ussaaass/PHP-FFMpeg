<?php
declare(strict_types=1);

namespace FFMpeg\Color;

use Symfony\Component\Process\{ExecutableFinder, Process};
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/** @internal Shared deadline for a single inspection. */
final class Session
{
    private int $start;
    private array $files = [];
    private array $tools = [];
    private int $bytes = 0;
    private int $calls = 0;

    public function __construct(private float $timeout, private ?\Closure $cancel)
    {
        $this->start = hrtime(true);
    }

    public function cost(): array
    {
        return ['wallNs'=>hrtime(true)-$this->start, 'processes'=>$this->calls, 'outputBytes'=>$this->bytes];
    }

    private function tick(bool $poll = true): float
    {
        if ($poll && $this->cancel) {
            $this->tick(false);
            try { $stop = ($this->cancel)(); }
            catch (\Throwable $e) { throw new \RuntimeException('callback'); }
            if ($stop) throw new \RuntimeException('cancelled');
        }
        $remaining = $this->timeout - (hrtime(true)-$this->start)/1e9;
        if ($remaining <= 0) throw new \RuntimeException('timeout');
        return $remaining;
    }

    private function fingerprint(string $path): array
    {
        clearstatcache(true);
        if (realpath($path) !== $path || !is_file($path) || !($s = @stat($path)) || $s['nlink'] !== 1) {
            throw new \RuntimeException('identity');
        }
        if ($s['size'] > 268435456) throw new \RuntimeException('budget');
        $file = @fopen($path, 'rb');
        if (!$file) throw new \RuntimeException('identity');
        try {
            $hash = hash_init('sha256');
            for ($left = $s['size']; $left > 0; $left -= $size) {
                $this->tick(false);
                $size = min(1048576, $left);
                if (hash_update_stream($hash, $file, $size) !== $size) throw new \RuntimeException('identity');
            }
            return [$s['dev'], $s['ino'], $s['size'], hash_final($hash)];
        } finally { fclose($file); }
    }

    public function bind(string $path): void
    {
        $this->files[$path] = $this->fingerprint($path);
    }

    public function tool(string $name, string $command): void
    {
        $path = str_starts_with($command, '/') ? $command : (new ExecutableFinder())->find($command);
        if (!$path || !($path = realpath($path)) || !is_file($path) || !is_executable($path)) {
            throw new \RuntimeException('tool.'.$name);
        }
        $this->bind($path);
        $this->tools[$name] = $path;
    }

    public function confirm(): void
    {
        $this->tick();
        foreach ($this->files as $path=>$id) {
            if ($this->fingerprint($path) !== $id) throw new \RuntimeException('identity');
        }
        $this->tick(false);
    }

    public function run(string $tool, array $args, ?callable $consume = null, bool $trace = false): string
    {
        $remaining = $this->tick();
        $process = new Process([$this->tools[$tool], ...$args], null, ['FFREPORT'=>false, 'AV_LOG_FORCE_NOCOLOR'=>'1'], null, $remaining);
        $process->disableOutput();
        ++$this->calls;
        $text = ''; $bytes = 0; $err = false; $closed = false;
        try {
            $process->start(function ($type, $chunk) use (&$closed, &$bytes, &$text, &$err, $consume, $trace) {
                if ($closed) return;
                $this->tick(false);
                $this->bytes += strlen($chunk);
                if (($bytes += strlen($chunk)) > ($consume ? 134217728 : 1048576)) throw new \RuntimeException('pressure');
                if ($type === 'err' && !$trace) $err = true;
                elseif ($consume) $consume($chunk);
                else $text .= $chunk;
            });
            while ($process->isRunning()) {
                $this->tick();
                usleep(1000);
            }
            $this->tick(false);
            if (!$process->isSuccessful()) {
                if ($trace && str_contains($text, 'Bitstream filter not found')) throw new \RuntimeException('tool.trace_headers');
                throw new \RuntimeException('process');
            }
            if ($err) throw new \RuntimeException('diagnostic');
            return $text;
        } catch (ProcessTimedOutException $e) {
            throw new \RuntimeException('timeout');
        } finally {
            $closed = true;
            if ($process->isRunning()) $process->stop(0);
        }
    }

    public function rows(string $path, int $index, string $entries, callable $consume): void
    {
        $rows = new CompactRows($entries, $consume);
        $this->run('ffprobe', ['-v','error','-threads','2','-protocol_whitelist','file','-f','mov','-select_streams',(string)$index,
            '-show_entries',$entries,'-of','compact=p=0:nk=0',$path], [$rows,'push']);
        $rows->finish();
    }
}
