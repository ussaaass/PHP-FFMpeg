<?php

declare(strict_types=1);

namespace FFMpeg\Metadata;

use FFMpeg\Exception\RuntimeException;

/** @internal One direct POSIX child. Never log command arguments or diagnostics. */
final class MediaProcess
{
    private int $started;

    public function __construct(private float $timeout)
    {
        $this->started = hrtime(true);
    }

    public function check(): void
    {
        if ((hrtime(true) - $this->started) / 1e9 >= $this->timeout) {
            throw new RuntimeException('Metadata operation timed out.');
        }
    }

    public function run(array $command, ?callable $consume = null): string
    {
        $this->check();
        $child = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
            null, ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'LC_ALL' => 'C']);
        if (!is_resource($child)) {
            throw new RuntimeException('Media process unavailable.');
        }
        $output = '';
        $errors = false;
        $exit = null;
        try {
            foreach ($pipes as $pipe) {
                if (!stream_set_blocking($pipe, false)) {
                    throw new RuntimeException('Pipe configuration failed.');
                }
            }
            while ($pipes) {
                $this->check();
                $ready = $pipes;
                $write = $except = null;
                if (@stream_select($ready, $write, $except, 0, 50000) === false) {
                    throw new RuntimeException('Pipe select failed.');
                }
                foreach ($ready as $fd => $pipe) {
                    $chunk = fread($pipe, 65536);
                    if ($chunk === false) {
                        throw new RuntimeException('Pipe read failed.');
                    }
                    if ($chunk === '' && feof($pipe)) {
                        fclose($pipe);
                        unset($pipes[$fd]);
                    } elseif ($fd === 2) {
                        $errors = $errors || $chunk !== '';
                    } elseif ($consume !== null) {
                        $consume($chunk);
                    } elseif (strlen($output) + strlen($chunk) > 2097152) {
                        throw new RuntimeException('Probe limit exceeded.');
                    } else {
                        $output .= $chunk;
                    }
                }
            }
            do {
                $this->check();
                $state = proc_get_status($child);
                if ($state['running']) {
                    usleep(5000);
                }
            } while ($state['running']);
            $exit = $state['exitcode'];
            if ($exit !== 0 || $errors) {
                throw new RuntimeException('Media process failed.');
            }

            return $output;
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            if ($exit === null && proc_get_status($child)['running']) {
                proc_terminate($child, 9);
            }
            proc_close($child);
        }
    }
}
