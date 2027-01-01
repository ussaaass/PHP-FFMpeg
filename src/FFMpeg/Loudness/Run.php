<?php

declare(strict_types=1);

namespace FFMpeg\Loudness;

/** @internal Per-invocation state, including the deadline for all children. */
final class Run
{
    private int $start;
    private int $since;
    private string $stage = 'probe';
    private array $seconds = [];
    public array $tracks = [];
    public float $digestSeconds = 0;
    private int $starts = 0;

    public function __construct(private float $timeout, private ?\Closure $progress)
    {
        $this->start = $this->since = hrtime(true);
    }

    public function fail(string $reason): void
    {
        foreach ($this->tracks as $i => $track) {
            if (($track['verificationStatus'] ?? null) === 'checking') $this->tracks[$i]['verificationStatus'] = 'failed';
        }
        throw new LoudnessException($this->stage, $reason, $this->tracks);
    }

    public function check(): void
    {
        if ((hrtime(true) - $this->start) / 1e9 >= $this->timeout) $this->fail('timeout');
    }

    public function phase(string $name, int $percent, ?int $index = null, int $stagePercent = 0): void
    {
        $this->check();
        $this->tick();
        $this->stage = $name;
        if ($this->progress) {
            try {
                ($this->progress)(['stage'=>$name,'streamIndex'=>$index,'totalTracks'=>count($this->tracks),
                    'stagePercent'=>$stagePercent,'percent'=>$percent]);
            } catch (\Throwable $e) {
                $this->fail('callback');
            }
        }
        $this->check();
    }

    private function tick(): void
    {
        $now = hrtime(true);
        $this->seconds[$this->stage] = ($this->seconds[$this->stage] ?? 0) + ($now - $this->since) / 1e9;
        $this->since = $now;
    }

    public function result(string $state, int $bytes = 0): LoudnessResult
    {
        $this->tick();
        return new LoudnessResult($this->tracks, $state, $this->seconds, $bytes, $this->digestSeconds, $this->starts);
    }

    public function execute(array $args, bool $diagnostics = false, ?callable $consume = null): string
    {
        $this->check();
        $child = @proc_open($args, [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes,
            null, ['PATH'=>getenv('PATH') ?: '/usr/bin:/bin','LC_ALL'=>'C','AV_LOG_FORCE_NOCOLOR'=>'1']);
        if (!is_resource($child)) $this->fail('start');
        ++$this->starts;
        $buffer = [1=>'',2=>''];
        $exit = null;
        try {
            foreach ($pipes as $pipe) if (!stream_set_blocking($pipe, false)) $this->fail('pipe');
            while ($pipes) {
                $this->check();
                $read = $pipes;
                $write = $except = null;
                if (@stream_select($read, $write, $except, 0, 50000) === false) $this->fail('select');
                foreach ($read as $fd => $pipe) {
                    $part = fread($pipe, 65536);
                    if ($part === false) $this->fail('read');
                    if ($part === '' && feof($pipe)) {
                        fclose($pipe);
                        unset($pipes[$fd]);
                    } elseif ($fd === 1 && $consume) {
                        $consume($part);
                    } else {
                        $buffer[$fd] .= $part;
                        if (strlen($buffer[$fd]) > 1048576) $this->fail('buffer');
                    }
                }
            }
            do {
                $this->check();
                $state = proc_get_status($child);
                if ($state['running']) usleep(2000);
            } while ($state['running']);
            $exit = $state['exitcode'];
            if ($exit !== 0 || (!$diagnostics && $buffer[2] !== '')) $this->fail('process');
            $this->check();
            return $buffer[$diagnostics ? 2 : 1];
        } finally {
            foreach ($pipes as $pipe) fclose($pipe);
            if ($exit === null && proc_get_status($child)['running']) proc_terminate($child, 9);
            proc_close($child);
        }
    }
}
