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
        'h264_nvenc' => ['-f', 'h264'],
        'h264_amf' => ['-f', 'h264'],
        'h264_qsv' => ['-pix_fmt', 'nv12', '-f', 'h264'],
        'h264_vaapi' => ['-vf', 'format=nv12,hwupload', '-f', 'h264'],
        'libx264' => ['-f', 'h264'],
        'hevc_nvenc' => ['-f', 'hevc'],
        'hevc_amf' => ['-f', 'hevc'],
        'hevc_qsv' => ['-pix_fmt', 'nv12', '-f', 'hevc'],
        'hevc_vaapi' => ['-vf', 'format=nv12,hwupload', '-f', 'hevc'],
        'libx265' => ['-f', 'hevc'],
        'hevc_videotoolbox' => ['-allow_sw', '0', '-f', 'hevc'],
        'av1_nvenc' => ['-f', 'obu'],
        'av1_amf' => ['-f', 'obu'],
        'av1_qsv' => ['-pix_fmt', 'nv12', '-f', 'obu'],
        'av1_vaapi' => ['-vf', 'format=nv12,hwupload', '-f', 'obu'],
        'libsvtav1' => ['-f', 'obu'],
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

    public function inspect(bool $trial = false, ?array $encoders = null, string $vaapiDevice = '/dev/dri/renderD128'): array
    {
        if ($encoders !== null && array_diff($encoders, array_keys(self::TRIALS))) {
            throw new \InvalidArgumentException('Unknown trial encoder.');
        }
        if ($vaapiDevice === '' || str_contains($vaapiDevice, "\0")) {
            throw new \InvalidArgumentException('Invalid VAAPI device.');
        }
        $version = $this->inventory('version');
        if (!preg_match('/^ffmpeg version (\S+)/', $version, $match)) {
            throw new \RuntimeException('version: unexpected output');
        }
        $report = ['version' => $match[1]];
        foreach (['encoders', 'decoders', 'filters', 'hwaccels'] as $section) {
            $report[$section] = self::inventoryNames($section, $this->inventory($section));
        }
        foreach (self::TRIALS as $name => $options) {
            if ($encoders !== null && !in_array($name, $encoders, true)) continue;
            $listed = in_array($name, $report['encoders'], true);
            $result = $listed && $trial ? $this->trial($name, $options, $vaapiDevice)
                : ['status' => $listed ? 'untested' : 'missing'];
            $report['trials'][$name] = ['listed' => $listed] + $result;
        }

        return $report;
    }

    /** Actual 4:2:0 trials. The device path selects VAAPI only. */
    public function videoTrials(?array $encoders = null, string $vaapiDevice = '/dev/dri/renderD128',
        ?int $nvencGpu = null): array
    {
        if ($nvencGpu !== null && $nvencGpu < 0) throw new \InvalidArgumentException('Expected a GPU ordinal.');
        $encoders ??= array_diff(array_keys(self::TRIALS), ['mjpeg', 'libwebp']);
        if (array_intersect($encoders, ['mjpeg', 'libwebp'])) throw new \InvalidArgumentException('Expected video encoders.');
        $inventory = $this->inspect(false, $encoders, $vaapiDevice);
        $rows = [];
        foreach ($inventory['trials'] as $name => $inventoryRow) {
            foreach ([8, 10] as $depth) {
                $row = ['listed' => $inventoryRow['listed'], 'depth' => $depth, 'vodVerified' => false,
                    'deviceSelection' => str_ends_with($name, '_nvenc') && $nvencGpu !== null ? 'gpu:'.$nvencGpu
                        : (str_ends_with($name, '_vaapi') ? 'vaapi_node' : 'default'),
                    'parameters' => 'unknown', 'encoded' => false, 'readback' => false];
                if (!$row['listed']) {
                    $result = ['status' => 'missing', 'reason' => 'encoder_missing'];
                } elseif ($depth === 10 && $name === 'h264_videotoolbox') {
                    $result = ['status' => 'unsupported', 'reason' => 'unsupported_profile', 'parameters' => 'unsupported'];
                } else {
                    $options = self::TRIALS[$name];
                    if ($nvencGpu !== null && str_ends_with($name, '_nvenc')) array_push($options, '-gpu', (string) $nvencGpu);
                    $result = $this->trial($name, $options, $vaapiDevice, $depth);
                }
                $rows[$name][$depth] = $result + $row;
            }
        }
        return ['version' => $inventory['version'], 'video' => $rows];
    }

    /** @internal Share parsing with operations that enforce a single process budget. */
    public static function inventoryNames(string $section, string $output): array
    {
        if ($section === 'bsfs' || $section === 'demuxers' || $section === 'muxers') {
            $pattern = match ($section) {
                'bsfs' => '/^([\w-]+)\s*$/m',
                'demuxers' => '/^\s*D\s+([\w,.-]+)\s/m',
                'muxers' => '/^\s*E\s+([\w,.-]+)\s/m',
            };
            if (!preg_match_all($pattern, $output, $rows)) throw new \RuntimeException('Unknown inventory');

            return explode(',', implode(',', $rows[1]));
        }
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

    private function trial(string $encoder, array $options, string $vaapiDevice, ?int $depth = null): array
    {
        $device = str_ends_with($encoder, '_vaapi') ? ['-vaapi_device', $vaapiDevice] : [];
        $format = 'testsrc2=size=320x180:rate=10:duration=1';
        if ($depth !== null) {
            $format .= $depth === 10 ? ',format=yuv420p10le' : ',format=yuv420p';
            $pixel = $depth === 10 ? 'p010le' : 'nv12';
            if ($device) {
                $options[1] = "format=$pixel,hwupload";
            } elseif (str_starts_with($encoder, 'lib')) {
                array_push($options, '-pix_fmt', $depth === 10 ? 'yuv420p10le' : 'yuv420p');
            } elseif (str_ends_with($encoder, '_qsv')) {
                $options[1] = $pixel;
            } else {
                array_push($options, '-pix_fmt', $pixel);
            }
            if ($encoder === 'hevc_videotoolbox' && $depth === 10) array_push($options, '-profile:v', 'main10');
        }
        $encoded = $this->run([
            ...$device,
            '-f', 'lavfi', '-i', $format,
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
            return ['status' => 'failed', 'stage' => 'readback', 'encoded' => true, 'reason' => 'invalid_frame', 'exitCode' => 0];
        }

        if ($depth !== null) {
            // Raw decoded yuv420 frames occupy 1.5 or 3 bytes per pixel. Never request a conversion on readback.
            $bytes = $depth === 10 ? 172800 : 86400;
            if (!preg_match('/^0,\s*-?\d+,\s*-?\d+,\s*\d+,\s*'.$bytes.',/m', $decoded['output'])) {
                return ['status' => 'failed', 'encoded' => true, 'stage' => 'readback', 'reason' => 'unexpected_depth'];
            }
            return ['status' => 'passed', 'encoded' => true, 'readback' => true, 'parameters' => 'verified',
                'bytes' => strlen($encoded['output'])];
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
            $stderr = $process->getErrorOutput();
            if ($code !== 0 && preg_match('/Cannot create compression session:\s*(-12908|-12915)\b|No capable devices found|No device available|Cannot load libcuda|No VA display found/i', $stderr, $match)) {
                return ['reason' => 'device_unavailable', 'exitCode' => $code,
                    'sessionStatus' => isset($match[1]) ? (int) $match[1] : null];
            }
            return ['reason' => $code !== 0 ? 'nonzero_exit' : 'empty_output', 'exitCode' => $code];
        }

        return ['output' => $process->getOutput()];
    }
}
