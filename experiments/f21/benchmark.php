<?php

declare(strict_types=1);

use FFMpeg\Benchmark\{BenchmarkPlan, BenchmarkReport, EncoderBenchmark};

require dirname(__DIR__, 2).'/vendor/autoload.php';

function options(array $args): array
{
    $result = [];
    foreach ($args as $arg) {
        if (!preg_match('/^--([a-z][a-zA-Z-]*)(?:=(.+))?$/D', $arg, $m) || isset($result[$m[1]])) {
            throw new InvalidArgumentException('Invalid or repeated option.');
        }
        $key = $m[1];
        $value = $m[2] ?? null;
        if (in_array($key, ['help', 'quick', 'matrix', 'no-quality'], true)) {
            if ($value !== null) throw new InvalidArgumentException('Flag takes no value.');
            $result[$key] = true;
        } elseif ($value === null) {
            throw new InvalidArgumentException('Missing option value.');
        } elseif (in_array($key, ['verify', 'format', 'source', 'sample', 'metric', 'mode', 'preset', 'profile'], true)) {
            $result[$key] = $value;
        } elseif ($key === 'encoders') {
            $result[$key] = explode(',', $value);
        } elseif (in_array($key, ['target', 'tolerance'], true)) {
            if (!is_numeric($value)) throw new InvalidArgumentException('Expected decimal.');
            $result[$key] = (float) $value;
        } else {
            $list = array_map(static function ($v) {
                if (!ctype_digit($v) || strlen($v) > 10) throw new InvalidArgumentException('Expected unsigned integer.');
                return (int) $v;
            }, explode(',', $value));
            if (in_array($key, ['rates', 'concurrency'], true)) $result[$key] = $list;
            elseif (count($list) === 1) $result[$key] = $list[0];
            else throw new InvalidArgumentException('Expected scalar.');
        }
    }
    return $result;
}

function output(BenchmarkReport $report, string $format): void
{
    if ($format === 'jsonl') $report->writeTo(STDOUT);
    elseif ($format === 'json') {
        $groups = [];
        foreach ($report as $row) if ($row['type'] === 'group_summary') $groups[] = $row;
        echo json_encode(['groups' => $groups, 'summary' => $report->summary()], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), "\n";
    } else {
        foreach ($report as $row) {
            if ($row['type'] !== 'group_summary') continue;
            printf("%s %s %d/%d %.2f fps%s\n", $row['caseId'], $row['accepted'] ? 'passed' : 'not accepted',
                $row['stats']['passed'], $row['stats']['tasks'], $row['stats']['weightedFps'], $row['stats']['unstable'] ? ' unstable' : '');
        }
        printf("%d/%d groups accepted; exit %d\n", $report->summary()['accepted'], $report->summary()['groups'], $report->exitCode());
    }
}

try {
    $args = options(array_slice($argv, 1));
    if ($args === ['help' => true]) {
        echo <<<'HELP'
F21 / 编码器基准测试 / Encoder benchmarks
php experiments/f21/benchmark.php --quick > quick.jsonl
php experiments/f21/benchmark.php --verify=quick.jsonl --format=text
php experiments/f21/benchmark.php --matrix --height=1080 --sample=texture --repeat=5
php experiments/f21/benchmark.php --mode=rate --bitrate=2500000 --rates=2000000,3000000
php experiments/f21/benchmark.php --mode=quality --metric=vmaf --target=95 --tolerance=1 --rates=2000000,4000000
--profile=device: 软件及两种严格硬编，与 --encoders 互斥。Software plus both strict VideoToolbox encoders; conflicts with --encoders.
--matrix: 默认 x264/x265、1,2,4 路、5 轮。Defaults to x264/x265 at 1,2,4 for 5 repeats; explicit selections override defaults.
--quick 与 --matrix 互斥。--quick and --matrix conflict. One sample per file.
启动失败不计启动数或并发。Launch failures count as neither started nor concurrent.
0 通过 / 1 完整未通过 / 2 参数或证据非法
--encoders=libx264,libx265 --concurrency=1,2,4 --preset=fast --threads=1 --warmup=1 --repeat=3
--source=LOCAL or --sample=still|motion|fast|texture --height=720|1080|2160 --fps=25|30 --seconds=2
--timeout=120 --deadline=900 --cpuSlots=8 --sessions=1 --memoryMiB=4096 --diskMiB=4096
--metric=ssim|psnrDb|vmaf --no-quality --format=jsonl|json|text (only JSONL is replayable)
0 passed / 1 complete but not accepted / 2 invalid options or evidence

HELP;
        exit(0);
    }
    $format = $args['format'] ?? (isset($args['verify']) ? 'json' : 'jsonl');
    unset($args['format']);
    if (!in_array($format, ['jsonl', 'json', 'text'], true)) throw new InvalidArgumentException();
    if (isset($args['verify'])) {
        if (count($args) !== 1) throw new InvalidArgumentException();
        $report = BenchmarkReport::verify($args['verify']);
    } else {
        if (isset($args['matrix'], $args['quick']) || ($args['profile'] ?? 'device') !== 'device') throw new InvalidArgumentException();
        if (isset($args['profile'], $args['encoders'])) {
            fwrite(STDERR, "设备配置与编码器列表互斥。--profile=device conflicts with --encoders.\n");
            exit(2);
        }
        if (isset($args['profile'])) {
            $args += ['encoders' => array_keys(BenchmarkPlan::CODECS), 'sessions' => 4];
        }
        if (isset($args['matrix'])) $args += ['encoders' => ['libx264', 'libx265'], 'concurrency' => [1, 2, 4], 'repeat' => 5];
        if (isset($args['no-quality'])) $args['quality'] = false;
        if (isset($args['preset'])) {
            foreach ($args['encoders'] ?? ['libx264'] as $name) {
                if (!BenchmarkPlan::hardware($name)) $args['presets'][$name] = $args['preset'];
            }
            if (!isset($args['presets'])) throw new InvalidArgumentException();
        }
        unset($args['matrix'], $args['quick'], $args['profile'], $args['no-quality'], $args['preset']);
        $plan = new BenchmarkPlan($args);
        $cancel = false;
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGINT, SIGTERM] as $sig) pcntl_signal($sig, static function () use (&$cancel) { $cancel = true; });
        }
        fwrite(STDERR, 'F21 scheduled slots: '.BenchmarkPlan::jobs($plan->options())."\n");
        $report = (new EncoderBenchmark())->run($plan, static function () use (&$cancel) { return $cancel; });
    }
    output($report, $format);
    exit($report->exitCode());
} catch (Throwable $e) {
    fwrite(STDERR, "Invalid F21 options, report or runtime evidence. See --help.\n");
    exit(2);
}
