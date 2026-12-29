<?php

declare(strict_types=1);

namespace FFMpeg\Waveform;

use FFMpeg\Exception\RuntimeException;

/** @internal Owns a direct child and never stores its stdout. */
final class PipedProcess
{
    private const CHUNK = 65536;
    private const STDERR_TAIL = 8192;

    public static function checkTimeout(int $started, float $timeout, string $name): void
    {
        if ((hrtime(true) - $started) / 1e9 >= $timeout) {
            throw new RuntimeException("Waveform {$name} timed out.");
        }
    }

    /** @return \Generator<int, string> */
    public static function read(array $command, int $started, float $timeout, string $name): \Generator
    {
        if (PHP_OS_FAMILY === 'Windows' || !function_exists('proc_open') || PHP_INT_SIZE < 8) {
            throw new RuntimeException('Waveform peaks require 64-bit PHP with POSIX process pipes.');
        }
        self::checkTimeout($started, $timeout, $name);
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException("Unable to start waveform {$name}.");
        }

        $stderr = '';
        $exit = null;
        try {
            foreach ($pipes as $pipe) {
                if (!stream_set_blocking($pipe, false)) {
                    throw new RuntimeException("Unable to configure waveform {$name} pipes.");
                }
            }
            while ($pipes !== []) {
                self::checkTimeout($started, $timeout, $name);
                // Read stderr first when both pipes are ready, before yielding control to the consumer.
                $ready = array_reverse($pipes, true);
                $write = $except = null;
                if (@stream_select($ready, $write, $except, 0, 50000) === false) {
                    throw new RuntimeException("Unable to select waveform {$name} pipes.");
                }
                foreach ($ready as $fd => $pipe) {
                    $data = fread($pipe, self::CHUNK);
                    if ($data === false) {
                        throw new RuntimeException("Unable to read waveform {$name} output.");
                    }
                    if ($data === '' && feof($pipe)) {
                        fclose($pipe);
                        unset($pipes[$fd]);
                    } elseif ($fd === 2) {
                        $stderr = substr($stderr.$data, -self::STDERR_TAIL);
                    } elseif ($data !== '') {
                        yield $data;
                    }
                }
            }
            do {
                self::checkTimeout($started, $timeout, $name);
                $status = proc_get_status($process);
                if ($status['running']) {
                    usleep(10000);
                }
            } while ($status['running']);
            $exit = $status['exitcode'];
            if ($exit !== 0) {
                $detail = rtrim($stderr);
                throw new RuntimeException("Waveform {$name} failed (exit {$exit}).".($detail === '' ? '' : " {$detail}"));
            }
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            if ($exit === null && proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            proc_close($process);
        }
    }
}
