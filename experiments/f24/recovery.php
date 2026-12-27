<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Workflow\{HlsOutput, Rendition, WorkflowPlan, WorkflowRunner, WorkflowCheckpoint};
use FFMpeg\Format\Hls\Workflow\Value\{ContainerPath, InputId, RenditionId};
use FFMpeg\Format\Hls\RunReport;

require dirname(__DIR__, 2).'/vendor/autoload.php';

// Private test workspace only. 仅使用独立测试目录。
if ($argc !== 3 || !in_array($argv[2], ['start', 'resume', 'status'], true)) exit(2);
$dir = realpath($argv[1]);
if (!$dir || !is_dir($dir.'/private')) exit(2);
$key = getenv('F24_KEY');
if (!is_string($key) || strlen($key) < 32) exit(2);
putenv('F24_KEY');
unset($_SERVER['F24_KEY'], $_ENV['F24_KEY']);
$checkpoint = new WorkflowCheckpoint($dir.'/private', 'demo', $key);
if ($argv[2] === 'status') {
    echo json_encode($checkpoint->status(), JSON_THROW_ON_ERROR), "\n";
    exit;
}
$output = HlsOutput::create(ContainerPath::from($dir.'/published'))
    ->rendition(Rendition::create(RenditionId::named('low'), 320, 180, 300000))
    ->rendition(Rendition::create(RenditionId::named('high'), 640, 360, 750000));
$plan = WorkflowPlan::create()->input(InputId::named('source'), ContainerPath::from($dir.'/input.mp4'))->output($output);
$report = new RunReport();
try {
    (new WorkflowRunner())->executeResumable($plan, $checkpoint, $argv[2] === 'resume', $report);
    $code = 0;
} catch (Throwable $error) {
    $code = 1;
}
$state = $checkpoint->status();
echo json_encode(['pid' => getmypid(), 'code' => $code, 'status' => $state['status'] ?? null, 'stage' => $state['stage'] ?? null,
    'attempt' => $state['attempt'] ?? null, 'reused' => $state['reused'] ?? [], 'report' => $report], JSON_THROW_ON_ERROR), "\n";
exit($code);
