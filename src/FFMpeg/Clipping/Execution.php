<?php

declare(strict_types=1);

namespace FFMpeg\Clipping;

/** @internal Per invocation, including both candidates. */
final class Execution
{
    public array $report = ['verified'=>false,'published'=>false,'attempts'=>[],'processes'=>0,'seconds'=>[],'digestSeconds'=>0.0];
    private int $begin;
    private int $mark;
    private string $stage = 'request';

    public function __construct(private float $timeout, private $progress)
    {
        $this->begin = $this->mark = hrtime(true);
    }

    public function stage(string $stage, bool $notify = true): void
    {
        $this->record();
        $this->stage = $stage;
        $this->check();
        if ($notify && $this->progress !== null) {
            try { $result = ($this->progress)($stage); }
            catch (\Throwable $e) { $this->fail('callback'); }
            $this->check();
            if ($result === false) $this->fail('cancelled');
        }
    }

    public function record(): void
    {
        $now = hrtime(true);
        $s = &$this->report['seconds'];
        $s[$this->stage] = ($s[$this->stage] ?? 0) + ($now - $this->mark)/1e9;
        $this->report['elapsed'] = ($now - $this->begin)/1e9;
        $this->mark = $now;
    }

    public function fail(string $reason): void
    {
        $this->record();
        throw new ClipException($this->report + ['stage'=>$this->stage, 'reason'=>$reason]);
    }

    public function check(): void
    {
        if ((hrtime(true)-$this->begin)/1e9 >= $this->timeout) $this->fail('timeout');
    }

    public function run(array $argv, ?callable $consume = null): string
    {
        $this->check();
        $pipes = [];
        $proc = @proc_open($argv, [['file','/dev/null','r'],['pipe','w'],['pipe','w']], $pipes);
        if (!$proc) $this->fail('launch');
        ++$this->report['processes'];
        $out = $err = '';
        try {
            foreach ($pipes as $pipe) stream_set_blocking($pipe, false);
            while ($pipes) {
                $this->check();
                $read = $pipes;
                $w = $x = null;
                if (@stream_select($read, $w, $x, 0, 50000) === false) $this->fail('pipe');
                foreach ($read as $i=>$pipe) {
                    $chunk = fread($pipe, 65536);
                    if ($chunk === false) $this->fail('pipe');
                    if ($i === 2) $err .= $chunk;
                    elseif ($consume) $consume($chunk);
                    else $out .= $chunk;
                    if (strlen($err)>65536 || strlen($out)>1048576) $this->fail('buffer');
                    if (feof($pipe)) { fclose($pipe); unset($pipes[$i]); }
                }
            }
            do {
                $this->check();
                $status = proc_get_status($proc);
                if ($status['running']) usleep(1000);
            } while ($status['running']);
            if ($status['exitcode'] !== 0) $this->fail('process');
            if (trim($err) !== '') $this->fail('diagnostic');
        } finally {
            foreach ($pipes as $pipe) fclose($pipe);
            if (!isset($status) || $status['running']) @proc_terminate($proc, 9);
            proc_close($proc);
        }
        $this->check();

        return $out;
    }

    public function rows(array $argv, string $kind, callable $consume): void
    {
        $tail = '';
        $this->run($argv, function ($chunk) use (&$tail,$consume,$kind) {
            $lines = explode("\n", $tail.$chunk);
            $tail = array_pop($lines);
            if (strlen($tail)>8192) $this->fail('row');
            foreach ($lines as $line) {
                if ($line === '') continue;
                if (strlen($line)>8192) $this->fail('row');
                $fields = explode('|', $line);
                if (array_shift($fields) !== $kind) $this->fail('row');
                // FFprobe 6.1 can leave one separator after filtering frame side data.
                if ($kind === 'frame' && count($fields) > 1 && end($fields) === '') array_pop($fields);
                $row = [];
                foreach ($fields as $field) {
                    if (str_starts_with($field,'side_')) break;
                    $pair = explode('=', $field, 2);
                    if (count($pair)!==2 || isset($row[$pair[0]])) $this->fail('row');
                    $row[$pair[0]] = $pair[1];
                }
                $consume($row);
            }
        });
        if ($tail !== '') $this->fail('truncated');
    }
}
