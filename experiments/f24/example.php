<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\RunReport;
use FFMpeg\Format\Hls\Workflow\{HlsOutput, Rendition, WorkflowCheckpoint, WorkflowControl, WorkflowPlan, WorkflowRunner};
use FFMpeg\Format\Hls\Workflow\Value\{ContainerPath, InputId, RenditionId};

require dirname(__DIR__, 2).'/vendor/autoload.php';

// Each invocation is a new PHP process. Supply a stable secret and job ID from your application.
[$script, $command, $workspace] = array_pad($argv, 3, null);
if ($argc !== 3 || !in_array($command, ['default', 'start', 'resume', 'status', 'preview', 'release', 'abandon'], true)
    || !($workspace = realpath($workspace)) || !is_dir($workspace)) {
    fwrite(STDERR, "Usage: php experiments/f24/example.php default|start|resume|status|preview|release|abandon WORKSPACE\n");
    exit(2);
}
$checkpoint = $control = null;
try {
    if ($command !== 'default') {
        $key = getenv('F24_KEY');
        $job = getenv('F24_JOB');
        if ($key === false || $job === false) throw new InvalidArgumentException('Supply a stable key and job ID.');
        putenv('F24_KEY');
        unset($_SERVER['F24_KEY'], $_ENV['F24_KEY']);
        $private = $workspace.'/private';
        if ($command === 'start' && !is_dir($private) && !mkdir($private, 0700)) {
            throw new RuntimeException('Cannot create private checkpoint root.');
        }
        $checkpoint = new WorkflowCheckpoint($private, $job, $key);
        unset($key);
        if ($command === 'status') {
            echo json_encode(array_intersect_key($checkpoint->status() ?? [], array_flip([
                'status', 'stage', 'reason', 'attempt', 'revision', 'disposal', 'reused',
            ])), JSON_THROW_ON_ERROR), PHP_EOL;
            exit;
        }
        if (in_array($command, ['preview', 'release', 'abandon'], true)) {
            $summary = match ($command) {
                'preview' => $checkpoint->previewCleanup(),
                'release' => $checkpoint->cleanup(),
                'abandon' => $checkpoint->abandon(),
            };
            echo json_encode($summary, JSON_THROW_ON_ERROR), PHP_EOL;
            exit($summary['failed'] ? 1 : 0);
        }
    }
    $output = HlsOutput::create(ContainerPath::from($workspace.'/published'))
        ->rendition(Rendition::create(RenditionId::named('low'), 320, 180, 300000))
        ->rendition(Rendition::create(RenditionId::named('high'), 640, 360, 750000));
    $plan = WorkflowPlan::create()->input(InputId::named('source'), ContainerPath::from($workspace.'/input.mp4'))->output($output);
    $runner = new WorkflowRunner();
    $report = new RunReport();
    if ($command === 'default') {
        $result = $runner->execute($plan, $report);
    } else {
        $control = new WorkflowControl(
            observer: static fn (array $event) => fwrite(STDERR, json_encode(array_intersect_key($event, array_flip([
                'status', 'stage', 'rendition', 'percent', 'renditionPercent', 'stagePercent', 'etaSeconds', 'etaScope',
            ])), JSON_THROW_ON_ERROR).PHP_EOL),
            signal: static function () use ($workspace): ?string {
                clearstatcache();
                if (is_file($workspace.'/private/cancel')) return 'cancel';
                return is_file($workspace.'/private/pause') ? 'pause' : null;
            },
            timeout: 7200,
            renditionTimeout: 3600,
            stageTimeout: 3000,
        );
        $result = $runner->executeResumable($plan, $checkpoint, $command === 'resume', $report, $control);
    }
    echo json_encode(['status' => 'completed', 'report' => $result->runReport()], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (Throwable $error) {
    $status = null;
    try {
        $status = $checkpoint?->status()['status'] ?? $control?->outcome();
    } catch (Throwable $stateError) {
        $status = 'conflict';
    }
    // For publishing, use resume with the same plan. For completed, inspect or release; never retry encoding.
    echo json_encode(['status' => $status, 'error' => get_class($error)], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(1);
}
