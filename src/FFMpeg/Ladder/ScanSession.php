<?php
declare(strict_types=1);

namespace FFMpeg\Ladder;

use Symfony\Component\Process\{ExecutableFinder, Process};
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/** @internal Per-call deadline, file identities and bounded pipe consumption. */
final class ScanSession
{
    private int $start;
    private array $pins = [];
    private array $tools = [];
    private int $bytes = 0;
    private int $calls = 0;

    public function __construct(private float $timeout, private ?\Closure $cancelled)
    {
        $this->start = hrtime(true);
    }

    public function cost(): array
    {
        return ['wallNs'=>hrtime(true)-$this->start, 'processes'=>$this->calls, 'outputBytes'=>$this->bytes];
    }

    private function remaining(bool $poll = false): float
    {
        if ($poll && $this->cancelled) {
            try { $stop = ($this->cancelled)(); }
            catch (\Throwable $e) { throw new \RuntimeException('callback'); }
            if ($stop) throw new \RuntimeException('cancelled');
        }
        $left = $this->timeout - (hrtime(true)-$this->start)/1e9;
        if ($left <= 0) throw new \RuntimeException('timeout');
        return $left;
    }

    public function pin(string $path, int $limit = 67108864, bool $poll = false): string
    {
        clearstatcache(true);
        if (realpath($path) !== $path || !is_file($path) || !($s = @stat($path))) throw new \RuntimeException('identity');
        if ($s['size'] > $limit) throw new \RuntimeException('budget');
        $fp = @fopen($path, 'rb');
        if (!$fp) throw new \RuntimeException('identity');
        try {
            $hash = hash_init('sha256');
            for ($left = $s['size']; $left > 0; $left -= $size) {
                $this->remaining($poll && $left % 16777216 === $s['size'] % 16777216);
                $size = min($left, 1048576);
                if (hash_update_stream($hash, $fp, $size) !== $size) throw new \RuntimeException('identity');
            }
            $digest = hash_final($hash);
            $id = [$limit, $s['dev'], $s['ino'], $s['size'], $digest];
            if (isset($this->pins[$path]) && $this->pins[$path] !== $id) throw new \RuntimeException('identity');
            $this->pins[$path] = $id;
            return $digest;
        } finally { fclose($fp); }
    }

    public function confirm(): void
    {
        $this->remaining(true);
        foreach ($this->pins as $path=>$id) $this->pin($path, $id[0]);
        $this->remaining();
    }

    public function tool(string $name, string $command): string
    {
        $path = str_starts_with($command, '/') ? $command : (new ExecutableFinder())->find($command);
        if (!$path || !($path = realpath($path)) || !is_file($path) || !is_executable($path)) {
            throw new \RuntimeException('tool.'.$name);
        }
        $this->tools[$name] = $path;
        return $this->pin($path, 268435456);
    }

    public function run(string $name, array $args, ?callable $consume = null, bool $ffmpeg = true, ?string $stdin = null, ?callable $stderr = null): string
    {
        $this->confirm();
        $prefix = $ffmpeg ? ['-v','error'] : [];
        $process = new Process([$this->tools[$name], ...$prefix, ...$args], null, ['FFREPORT'=>false], $stdin, $this->remaining());
        $process->disableOutput();
        ++$this->calls;
        $text = '';
        $bytes = 0;
        $closed = false;
        try {
            $process->start(function ($type, $chunk) use (&$closed, &$bytes, &$text, $consume, $stderr) {
                if ($closed) return;
                $this->remaining();
                $this->bytes += strlen($chunk);
                if (($bytes += strlen($chunk)) > ($consume ? 10485760 : 2097152)) throw new \RuntimeException('pressure');
                if ($type === Process::ERR) {
                    if (!$stderr) throw new \RuntimeException('diagnostic');
                    $stderr($chunk);
                    return;
                }
                if ($consume) $consume($chunk);
                else $text .= $chunk;
            });
            while ($process->isRunning()) {
                $this->remaining(true);
                usleep(1000);
            }
            if (!$process->isSuccessful()) throw new \RuntimeException('process');
            return $text;
        } catch (ProcessTimedOutException $e) {
            throw new \RuntimeException('timeout');
        } finally {
            $closed = true;
            if ($process->isRunning()) $process->stop(0);
        }
    }
}
