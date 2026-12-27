<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Workflow\{HlsOutput, Rendition, WorkflowPlan, WorkflowRunner, WorkflowCheckpoint, WorkflowControl};
use FFMpeg\Format\Hls\Workflow\Value\{ContainerPath, InputId, RenditionId};
use FFMpeg\Format\Hls\RunReport;

require dirname(__DIR__, 2).'/vendor/autoload.php';

// Private test workspace only. 仅使用独立测试目录。
if ($argc !== 3 || !in_array($argv[2], ['start', 'resume', 'status', 'default', 'previewCleanup', 'cleanup', 'abandon'], true)) exit(2);
$dir = realpath($argv[1]);
if (!$dir || !is_dir($dir.'/private')) exit(2);
$key = getenv('F24_KEY');
if (!is_string($key) || strlen($key) < 32) exit(2);
putenv('F24_KEY');
unset($_SERVER['F24_KEY'], $_ENV['F24_KEY']);
$checkpoint = new WorkflowCheckpoint($dir.'/private', getenv('F24_JOB') ?: 'demo', $key);
if ($argv[2] === 'status') {
    echo json_encode($checkpoint->status(), JSON_THROW_ON_ERROR), "\n";
    exit;
}
if (in_array($argv[2], ['previewCleanup', 'cleanup', 'abandon'], true)) {
    $summary = $checkpoint->{$argv[2]}();
    echo json_encode($summary, JSON_THROW_ON_ERROR), "\n";
    exit;
}
$output = HlsOutput::create(ContainerPath::from($dir.'/published'))
    ->rendition(Rendition::create(RenditionId::named('low'), 320, 180, 300000))
    ->rendition(Rendition::create(RenditionId::named('high'), 640, 360, 750000));
if (getenv('F24_LADDER') === 'three') {
    $variation = getenv('F24_VARIATION');
    [$width, $height] = $variation === 'size' ? [640, 360] : [960, 540];
    $renditions = [
        Rendition::create(RenditionId::named('low'), 640, 360, 700000),
        Rendition::create(RenditionId::named('mid'), $width, $height, $variation === 'rate' ? 1600000 : 1500000),
        Rendition::create(RenditionId::named('high'), 1280, 720, 3000000),
    ];
    $output = HlsOutput::create(ContainerPath::from($dir.($variation === 'target' ? '/other-target' : '/published')));
    foreach ($variation === 'order' ? array_reverse($renditions) : $renditions as $rendition) {
        $output = $output->rendition($rendition);
    }
}
if (getenv('F24_LADDER') === 'one') {
    $output = HlsOutput::create(ContainerPath::from($dir.'/published'))
        ->rendition(Rendition::create(RenditionId::named('low'), 320, 180, 300000));
}
$input = getenv('F24_VARIATION') === 'relocated' ? '/relocated.mp4' : '/input.mp4';
$plan = WorkflowPlan::create()->input(InputId::named('source'), ContainerPath::from($dir.$input))->output($output);
$report = new RunReport();
$signal = static function () use ($dir) {
    clearstatcache();
    if (is_file($dir.'/cancel')) return 'cancel';
    if (is_file($dir.'/pause')) return 'pause';
    return null;
};
$cancelPercent = getenv('F24_CANCEL_PERCENT');
$observer = static function (array $event) use ($dir, $cancelPercent) {
    if ($event['stage'] === 'publish_prepare' && $event['status'] === 'running' && getenv('F24_EXPIRE_PREPARE') === 'yes') {
        usleep(2200000);
    }
    if ($event['status'] === 'running' && $event['stage'] === getenv('F24_PAUSE_AT')) touch($dir.'/pause');
    if ($event['status'] === 'running' && $event['stage'] === getenv('F24_CANCEL_AT')) touch($dir.'/cancel');
    if ($cancelPercent !== false && $event['stage'] === 'encode:high' && $event['status'] === 'running'
        && $event['renditionPercent'] >= (float) $cancelPercent) touch($dir.'/cancel');
    if ($event['stage'] === getenv('F24_BREAK') && $event['status'] === 'publishing') {
        if (getenv('F24_HOLD') === 'yes') {
            touch($dir.'/ready');
            while (!file_exists($dir.'/release')) {
                clearstatcache();
                usleep(10000);
            }
        }
        if (getenv('F24_WRITE_FAILURE') === 'yes') {
            $job = $dir.'/private/'.hash('sha256', 'demo');
            rename($job, $job.'.parked');
            register_shutdown_function(static fn () => rename($job.'.parked', $job));
            return;
        }
        exit(73);
    }
    if (getenv('F24_EVENTS') === 'yes') fwrite(STDERR, json_encode($event, JSON_THROW_ON_ERROR)."\n");
    if ($event['status'] === 'completed' && getenv('F24_THROW_AFTER_COMPLETE') === 'yes') {
        throw new RuntimeException('synthetic observer failure');
    }
};
$stageTimeout = getenv('F24_STAGE_TIMEOUT');
$control = new WorkflowControl($observer, $signal, interval: $cancelPercent === false ? 0.2 : 0.0,
    stageTimeout: getenv('F24_EXPIRE_PREPARE') === 'yes' ? 2.0 : ($stageTimeout === false ? null : (float) $stageTimeout));
try {
    if ($argv[2] === 'default') (new WorkflowRunner())->execute($plan, $report);
    else (new WorkflowRunner(ffmpegBinary: getenv('F24_ENCODER') ?: 'ffmpeg', ffprobeBinary: getenv('F24_PROBE') ?: 'ffprobe'))
        ->executeResumable($plan, $checkpoint, $argv[2] === 'resume', $report, $control);
    $code = 0;
} catch (Throwable $error) {
    if (getenv('F24_WRITE_FAILURE') === 'yes') {
        echo json_encode(['report' => $report, 'error' => get_class($error)], JSON_THROW_ON_ERROR), "\n";
        exit(74);
    }
    $code = 1;
}
$state = $checkpoint->status();
echo json_encode(['pid' => getmypid(), 'code' => $code, 'status' => $state['status'] ?? null, 'stage' => $state['stage'] ?? null,
    'attempt' => $state['attempt'] ?? null, 'reused' => $state['reused'] ?? [], 'report' => $report,
    'error' => isset($error) ? get_class($error) : null,
    'phpPeakBytes' => memory_get_peak_usage(true)], JSON_THROW_ON_ERROR), "\n";
exit($code);
