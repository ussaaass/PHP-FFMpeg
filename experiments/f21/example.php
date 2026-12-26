<?php

declare(strict_types=1);

use FFMpeg\Benchmark\{BenchmarkPlan, BenchmarkReport, EncoderBenchmark};

require dirname(__DIR__, 2).'/vendor/autoload.php';

// 仅创建新文件；请使用私有目录。Create a new file only, inside a private directory.
if ($argc !== 2 || !stream_is_local($argv[1]) || str_contains($argv[1], '://')) {
    fwrite(STDERR, "用法 / Usage: php experiments/f21/example.php NEW.jsonl\n");
    exit(2);
}
$stream = @fopen($argv[1], 'xb');
if (!$stream) exit(2);
try {
    // 同一参考，每个并发度独立预热。One reference, separate warm-up at each width.
    $plan = new BenchmarkPlan(['sample' => 'motion', 'height' => 720, 'seconds' => 1,
        'encoders' => ['libx264'], 'concurrency' => [1, 2], 'warmup' => 1, 'repeat' => 3]);
    $report = (new EncoderBenchmark())->run($plan);
    $report->writeTo($stream);
} finally {
    fclose($stream);
}
// 离线重算，不调用 FFmpeg。Recompute offline without invoking FFmpeg.
$verified = BenchmarkReport::verify($argv[1]);
echo json_encode($verified->summary(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), "\n";
exit($verified->exitCode());
