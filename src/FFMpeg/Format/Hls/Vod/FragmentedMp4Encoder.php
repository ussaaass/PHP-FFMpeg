<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

/** Single-track FFmpeg pipes. The caller owns release completion and publication. */
final class FragmentedMp4Encoder
{
    public function __construct(private int $stagingBytes, private float $timeoutSeconds, private string $binary = 'ffmpeg')
    {
        if ($stagingBytes < 1 || !is_finite($timeoutSeconds) || $timeoutSeconds <= 0 || $binary === '') {
            throw new \InvalidArgumentException('Invalid encoder budget or binary.');
        }
    }

    /**
     * @param string[] $arguments Trusted input and codec arguments only. This runner owns the output.
     * @param iterable<int> $packetTicks Expected packet spans in the track timebase, checked by the session.
     * @param null|callable():bool $cancelled Cooperative cancellation, including while the sink is busy.
     * @param null|callable():void $wait Bounded readiness step after WOULD_BLOCK.
     */
    public function run(PackagingSession $session, string $track, array $arguments, iterable $packetTicks,
        int $firstSequence = 0, ?callable $cancelled = null, ?callable $wait = null): void
    {
        try {
            $this->encode($session, $track, $arguments, $packetTicks, $firstSequence, $cancelled, $wait);
        } catch (\Throwable $error) {
            $session->abort();
            throw $error;
        }
    }

    /** Encode and finish one untrimmed video track. The caller still finishes the release. */
    public function runVideo(PackagingSession $session, string $track, array $arguments, int $expectedTicks,
        int $firstSequence = 0, ?callable $cancelled = null, ?callable $wait = null): void
    {
        try {
            if ($expectedTicks < 1 || $expectedTicks > ReleasePlan::MAX_SAFE) {
                throw new \InvalidArgumentException('Invalid expected video duration.');
            }
            $this->encode($session, $track, $arguments, null, $firstSequence, $cancelled, $wait);
            $session->finishProbedVideo($track, $expectedTicks);
        } catch (\Throwable $error) {
            $session->abort();
            throw $error;
        }
    }

    /**
     * One trusted argument list per track. AAC requires encoder priming and an explicit fragment duration
     * in arguments; expectedTicks excludes priming. All jobs share the staging quota and deadline.
     * @param array<string,array{arguments:string[],expectedTicks:int,primingSamples?:int,firstSequence?:int}> $jobs
     * @return int Peak reserved staging bytes, excluding pipes, memory and the sink.
     */
    public function runConcurrent(PackagingSession $session, array $jobs, ?callable $cancelled = null, ?callable $wait = null): int
    {
        return $this->runPipes($session, $jobs, null, $cancelled, $wait, null);
    }

    /** @internal A shared input prefix starts one child with one independent descriptor per output. */
    public function runPipes(PackagingSession $session, array $jobs, ?array $sharedInput, ?callable $cancelled,
        ?callable $wait, ?callable $progress, ?string $isolated = null, int $memoryStagingBytes = 0, array $copyPadding = [],
        ?callable $preflight = null): int
    {
        $processes = $pipes = $readers = $files = $sequences = [];
        $reserved = $peak = 0;
        $started = hrtime(true);
        $exited = [];
        $check = function () use ($started, $cancelled, &$processes, &$pipes, &$exited, $sharedInput): void {
            if ($cancelled && $cancelled()) throw new \RuntimeException('Encoding cancelled.');
            if ((hrtime(true) - $started) / 1e9 >= $this->timeoutSeconds) throw new \RuntimeException('Encoding timed out.');
            foreach ($processes as $id => $process) {
                // Cache the first exit code on PHP < 8.3. proc_close also closes unread stdout.
                if (!isset($exited[$id])) {
                    $status = proc_get_status($process);
                    if ($status['running']) continue;
                    if ($status['exitcode'] !== 0) throw new \RuntimeException('Encoder exited unsuccessfully: '.$id);
                    $exited[$id] = true;
                }
                if ($sharedInput !== null ? $pipes : isset($pipes[$id])) continue;
                proc_close($process);
                unset($processes[$id]);
            }
        };
        try {
            if (PHP_OS_FAMILY === 'Windows') throw new \RuntimeException('Nonblocking POSIX pipes required.');
            if (!$jobs || count($jobs) > 64) throw new \InvalidArgumentException('Invalid pipe count.');
            $memoryPerPipe = intdiv($memoryStagingBytes, count($jobs));
            foreach ($jobs as $id => $job) {
                if (!is_string($id) || !is_array($job) || !is_array($job['arguments'] ?? null)
                    || !is_int($job['expectedTicks'] ?? null) || $job['expectedTicks'] < 1
                    || array_diff(array_keys($job), ['arguments', 'expectedTicks', 'primingSamples', 'firstSequence'])) {
                    throw new \InvalidArgumentException('Invalid pipe job.');
                }
                $audio = array_key_exists('primingSamples', $job);
                $session->checkPipeTrack($id, $audio);
                $sequence = $job['firstSequence'] ?? 0;
                $priming = $audio ? $job['primingSamples'] : 0;
                if (!is_int($sequence) || $sequence < 0 || $sequence > ReleasePlan::MAX_SAFE
                    || !is_int($priming) || $priming < 0 || $job['expectedTicks'] > ReleasePlan::MAX_SAFE - $priming) {
                    throw new \InvalidArgumentException('Invalid pipe timing.');
                }
                $sequences[$id] = null;
            }
            if ($sharedInput !== null) {
                $check();
                $outputs = [];
                foreach ($jobs as $id => $job) {
                    if ($id === $isolated) continue;
                    $outputs[$id] = [$job['arguments'], !isset($job['primingSamples']) && $session->usesNativeTiming()];
                }
                [$processes['shared'], $pipes] = $this->launch($sharedInput, $outputs);
                if ($isolated !== null) {
                    $check();
                    [$processes['isolated'], $pipes[$isolated]] = $this->start($jobs[$isolated]['arguments'], $session->usesNativeTiming());
                }
            } else {
                foreach ($jobs as $id => $job) {
                    $check();
                    [$processes[$id], $pipes[$id]] = $this->start($job['arguments'], !isset($job['primingSamples']) && $session->usesNativeTiming());
                }
            }
            // Only kernel pipes buffer speculative output. Do not touch the sink until all copy streams pass.
            if ($preflight !== null) {
                $copyPadding = $preflight();
                $preflight = null;
            }
            while ($pipes || $processes) {
                $check();
                if (!$pipes) { usleep(10000); continue; }
                $ready = $pipes;
                $write = $except = null;
                if (stream_select($ready, $write, $except, 0, 50000) === false) throw new \RuntimeException('Encoder select failed.');
                foreach ($ready as $id => $pipe) {
                    if (!isset($readers[$id])) {
                        $files[$id] = null;
                        $readers[$id] = $this->stage($files[$id], $sequences[$id] === null, true, $reserved, $memoryPerPipe);
                    }
                    $reader = $readers[$id];
                    $chunk = fread($pipe, $reader->current());
                    if ($chunk === false) throw new \RuntimeException('Encoder read failed.');
                    if ($chunk === '' && !feof($pipe)) continue;
                    $reader->send($chunk);
                    $peak = max($peak, $reserved);
                    if ($reader->valid()) continue;
                    $staged = $reader->getReturn();
                    $length = is_string($staged) ? strlen($staged) : $staged;
                    if (!$length) {
                        fclose($pipe);
                        unset($pipes[$id]);
                    } else {
                        $unit = is_string($staged) ? $staged : new ClosedUnit(stream_get_meta_data($files[$id])['uri'], $length);
                        $sequence = $sequences[$id];
                        do {
                            $check();
                            $status = $session->pushPipe($id, $unit, $sequence, isset($jobs[$id]['primingSamples']));
                            if ($status === PackagingSession::ACCEPTED) break;
                            if ($wait) $wait();
                            else usleep(10000);
                        } while (true);
                        if ($progress && $sequence !== null && !$session->isPreroll($id, $sequence)) $progress($id, $sequence, $length);
                        $sequences[$id] = $sequence === null ? ($jobs[$id]['firstSequence'] ?? 0) : $sequence + 1;
                    }
                    if ($files[$id]) fclose($files[$id]);
                    unset($files[$id], $readers[$id], $unit, $staged, $reader);
                    $reserved -= $length;
                }
            }
            foreach ($jobs as $id => $job) {
                $check();
                if (isset($job['primingSamples'])) $session->finishProbedAudio($id, $job['expectedTicks'], $job['primingSamples'], $copyPadding[$id] ?? 0);
                else $session->finishProbedVideo($id, $job['expectedTicks']);
            }
            $check();
            return $peak;
        } catch (\Throwable $error) {
            foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
            foreach ($files as $file) if (is_resource($file)) fclose($file);
            foreach ($processes as $process) if (proc_get_status($process)['running']) proc_terminate($process, 9);
            foreach ($processes as $process) proc_close($process);
            if ($preflight === null) $session->abort();
            throw $error;
        }
    }

    private function start(array $arguments, bool $delay): array
    {
        [$process, $pipes] = $this->launch([], [[$arguments, $delay]]);
        return [$process, $pipes[0]];
    }

    private function launch(array $input, array $outputs): array
    {
        $command = array_merge([$this->binary, '-nostdin', '-v', 'error'], $input);
        $descriptors = [0 => ['file', '/dev/null', 'r'], 2 => ['file', '/dev/null', 'w']];
        $ids = $streams = [];
        foreach ($outputs as $id => [$arguments, $delay]) {
            $fd = $ids ? count($ids) + 2 : 1;
            $ids[$fd] = $id;
            $descriptors[$fd] = ['pipe', 'w'];
            $init = $delay ? '+delay_moov' : '+empty_moov';
            $command = array_merge($command, array_values($arguments), [
                '-movflags', $init.'+default_base_moof+frag_keyframe+skip_trailer', '-f', 'mp4', 'pipe:'.$fd,
            ]);
        }
        $process = proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) throw new \RuntimeException('Cannot start piped encoder.');
        foreach ($ids as $fd => $id) {
            if (!isset($pipes[$fd]) || !stream_set_blocking($pipes[$fd], false)) {
                foreach ($pipes as $pipe) fclose($pipe);
                proc_terminate($process, 9);
                proc_close($process);
                throw new \RuntimeException('Cannot configure encoder pipe.');
            }
            $streams[$id] = $pipes[$fd];
        }
        return [$process, $streams];
    }

    private function encode(PackagingSession $session, string $track, array $arguments, ?iterable $packetTicks,
        int $firstSequence, ?callable $cancelled, ?callable $wait): void
    {
        $process = null;
        $pipes = [];
        $started = hrtime(true);
        $check = function () use ($started, $cancelled): void {
            if ($cancelled && $cancelled()) throw new \RuntimeException('Encoding cancelled.');
            if ((hrtime(true) - $started) / 1e9 >= $this->timeoutSeconds) throw new \RuntimeException('Encoding timed out.');
        };
        try {
            if (PHP_OS_FAMILY === 'Windows') throw new \RuntimeException('Nonblocking POSIX pipes required.');
            $check();
            [$process, $pipes[1]] = $this->start($arguments, $packetTicks === null && $session->usesNativeTiming());
            $this->deliver($pipes[1], $session, $track, null, 0, 0, $check, $wait);
            if ($packetTicks === null) {
                while ($this->deliver($pipes[1], $session, $track, $firstSequence, 0, null, $check, $wait)) {
                    ++$firstSequence;
                }
            } else {
                $start = 0;
                foreach ($packetTicks as $ticks) {
                    if (!is_int($ticks) || $ticks < 1) throw new \InvalidArgumentException('Invalid packet span.');
                    $this->deliver($pipes[1], $session, $track, $firstSequence++, $start, $ticks, $check, $wait);
                    $start += $ticks;
                }
                if (!$start || $this->read($pipes[1], 1, $check) !== '') {
                    throw new \UnexpectedValueException('Empty track or unexpected trailing encoder output.');
                }
            }
            do {
                $check();
                $status = proc_get_status($process);
                if ($status['running']) usleep(10000);
            } while ($status['running']);
            if ($status['exitcode'] !== 0) throw new \RuntimeException('Encoder exited unsuccessfully.');
        } finally {
            if (isset($pipes[1])) fclose($pipes[1]);
            if (is_resource($process)) {
                if (proc_get_status($process)['running']) proc_terminate($process, 9);
                proc_close($process);
            }
        }
    }

    private function deliver($pipe, PackagingSession $session, string $track, ?int $sequence, int $start,
        ?int $ticks, callable $check, ?callable $wait): bool
    {
        $file = tmpfile();
        if (!$file) throw new \RuntimeException('Cannot stage encoder output.');
        try {
            $reserved = 0;
            $reader = $this->stage($file, $sequence === null, $ticks === null, $reserved);
            while ($reader->valid()) $reader->send($this->read($pipe, $reader->current(), $check));
            $length = $reader->getReturn();
            if (!$length) return false;
            $unit = new ClosedUnit(stream_get_meta_data($file)['uri'], $length);
            do {
                $check();
                $status = match (true) {
                    $sequence === null => $session->pushInit($track, $unit),
                    $ticks === null => $session->pushProbedVideo($track, $sequence, $unit),
                    default => $session->pushSegment($track, $sequence, $unit, $start, $ticks),
                };
                if ($status === PackagingSession::ACCEPTED) return true;
                if ($wait) $wait();
                else usleep(10000);
            } while (true);
        } finally {
            fclose($file);
        }
    }

    /** Yield the next read limit. Each pipe reserves a box before writing any of it. */
    private function stage(&$file, bool $init, bool $allowEnd, int &$reserved, int $memoryLimit = 0): \Generator
    {
        $length = 0;
        $buffer = '';
        foreach ($init ? ['ftyp', 'moov'] : ['moof', 'mdat'] as $type) {
            $header = '';
            while (strlen($header) < 8) {
                $chunk = yield 8 - strlen($header);
                if ($chunk === '') break;
                $header .= $chunk;
            }
            if ($allowEnd && $type === 'moof' && $header === '') return 0;
            if (substr($header, 4) !== $type || ($size = unpack('N', $header)[1]) < 8) {
                throw new \UnexpectedValueException('Missing or unsupported fMP4 box: '.$type);
            }
            if ($size > $this->stagingBytes - $reserved || ($init && $size > 1048576 - $length)) {
                throw new \LengthException('Encoder staging budget exceeded.');
            }
            $reserved += $size;
            $length += $size;
            // Spill once at a box boundary, before reading an oversized payload.
            if (!$file && $length > $memoryLimit) {
                $file = tmpfile();
                if (!$file) throw new \RuntimeException('Cannot stage encoder output.');
                if ($buffer !== '' && fwrite($file, $buffer) !== strlen($buffer)) throw new \RuntimeException('Short staging write.');
                $buffer = '';
            }
            if (!$file) $buffer .= $header;
            elseif (fwrite($file, $header) !== 8) throw new \RuntimeException('Short staging write.');
            for ($left = $size - 8; $left > 0; $left -= strlen($chunk)) {
                $chunk = yield min(65536, $left);
                if ($chunk === '') throw new \UnexpectedValueException('Truncated fMP4 box.');
                if (!$file) $buffer .= $chunk;
                elseif (fwrite($file, $chunk) !== strlen($chunk)) throw new \RuntimeException('Short staging write.');
            }
        }
        if (!$file) return $buffer;
        if (!fflush($file)) throw new \RuntimeException('Cannot flush staged unit.');
        return $length;
    }

    private function read($pipe, int $length, callable $check): string
    {
        $bytes = '';
        while (strlen($bytes) < $length && !feof($pipe)) {
            $check();
            $read = [$pipe];
            $write = $except = null;
            if (stream_select($read, $write, $except, 0, 50000) === false) throw new \RuntimeException('Encoder select failed.');
            if (!$read) continue;
            $chunk = fread($pipe, $length - strlen($bytes));
            if ($chunk === false) throw new \RuntimeException('Encoder read failed.');
            $bytes .= $chunk;
        }
        return $bytes;
    }
}
