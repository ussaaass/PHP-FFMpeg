<?php

declare(strict_types=1);

namespace FFMpeg\Capabilities;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessException;
use Symfony\Component\Process\Process;

/** The command prefix must come from trusted local configuration. No cross-call cache. */
final class FFMpegCapabilities
{
    private const TRIALS = [
        'mjpeg' => ['-f', 'image2pipe'],
        'libwebp' => ['-f', 'image2pipe'],
        'h264_videotoolbox' => ['-allow_sw', '0', '-f', 'h264'],
    ];

    public function __construct(private array $command = ['ffmpeg'], private float $timeout = 10.0)
    {
        if (!$command || array_values($command) !== $command || !is_finite($timeout) || $timeout <= 0) {
            throw new \InvalidArgumentException('Expected a command and a positive finite timeout.');
        }
        foreach ($command as $part) {
            if (!is_string($part) || $part === '' || str_contains($part, "\0")) throw new \InvalidArgumentException('Invalid command prefix.');
        }
    }

    public function inspect(bool $trial = false): array
    {
        $version = $this->inventory('version');
        if (!preg_match('/^ffmpeg version (\S+)/', $version, $match)) {
            throw new \RuntimeException('version: unexpected output');
        }
        $report = ['version' => $match[1]];
        foreach (['encoders', 'decoders', 'filters', 'hwaccels'] as $section) {
            $report[$section] = $this->names($section, $this->inventory($section));
        }
        foreach (self::TRIALS as $name => $options) {
            $listed = in_array($name, $report['encoders'], true);
            $result = $listed && $trial ? $this->trial($name, $options)
                : ['status' => $listed ? 'untested' : 'missing'];
            $report['trials'][$name] = ['listed' => $listed] + $result;
        }

        return $report;
    }

    private function names(string $section, string $output): array
    {
        $header = $section === 'hwaccels' ? 'Hardware acceleration methods:' : ucfirst($section).':';
        $lines = preg_split('/\R/', trim($output));
        if (array_shift($lines) !== $header) {
            throw new \RuntimeException("$section: unexpected header");
        }
        $pattern = match ($section) {
            'hwaccels' => '/^([\w-]+)$/',
            'filters' => '/^[A-Z.]{2,3}\s+([\w.-]+)\s+[AVN|]+->[AVN|]+/',
            default => '/^[VAS][A-Z.]{5}\s+([\w.-]+)(?:\s|$)/',
        };
        $names = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || preg_match('/^(?:-+|[A-Z.|]+\s+=.*)$/', $line)) {
                continue;
            }
            if (!preg_match($pattern, $line, $match)) {
                throw new \RuntimeException("$section: unrecognized row");
            }
            $names[] = $match[1];
        }
        if (!$names && $section !== 'hwaccels') {
            throw new \RuntimeException("$section: empty inventory");
        }
        sort($names, SORT_STRING);

        return $names;
    }

    private function inventory(string $section): string
    {
        $result = $this->run(['-'.$section]);
        if (isset($result['reason'])) {
            throw new \RuntimeException($section.': '.$result['reason']);
        }

        return $result['output'];
    }

    private function trial(string $encoder, array $options): array
    {
        $encoded = $this->run([
            '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=10:duration=1',
            '-frames:v', '1', '-c:v', $encoder, ...$options, 'pipe:1',
        ]);
        if (isset($encoded['reason'])) {
            return ['status' => 'failed', 'stage' => 'encode'] + $encoded;
        }
        $decoded = $this->run(['-i', 'pipe:0', '-frames:v', '1', '-f', 'framemd5', 'pipe:1'], $encoded['output']);
        if (isset($decoded['reason'])) {
            return ['status' => 'failed', 'stage' => 'readback'] + $decoded;
        }
        // The muxer can emit headers even when no frame was decoded.
        if (!preg_match('/^#dimensions 0:\s*320x180\s*$/m', $decoded['output'])
            || !preg_match('/^0,\s*-?\d+,\s*-?\d+,\s*\d+,\s*[1-9]\d*,\s*[a-f0-9]{32}\s*$/m', $decoded['output'])) {
            return ['status' => 'failed', 'stage' => 'readback', 'reason' => 'invalid_frame', 'exitCode' => 0];
        }

        return ['status' => 'passed', 'bytes' => strlen($encoded['output'])];
    }

    private function run(array $args, ?string $input = null): array
    {
        $process = new Process([...$this->command, '-nostdin', '-hide_banner', '-v', 'error', ...$args], null, null, $input, $this->timeout);
        try {
            $code = $process->run();
        } catch (ProcessTimedOutException $e) {
            return ['reason' => 'timeout', 'exitCode' => null];
        } catch (ProcessException $e) {
            return ['reason' => 'process_error', 'exitCode' => null];
        }
        if ($code !== 0 || $process->getOutput() === '') {
            return ['reason' => $code !== 0 ? 'nonzero_exit' : 'empty_output', 'exitCode' => $code];
        }

        return ['output' => $process->getOutput()];
    }
}
