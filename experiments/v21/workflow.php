<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Workflow\{HlsOutput, Rendition, WorkflowCheckpoint, WorkflowControl, WorkflowPlan, WorkflowRunner};
use FFMpeg\Format\Hls\Workflow\Value\{ContainerPath, InputId, RenditionId};
use FFMpeg\Preview\{CoverSelector, MotionPreview, Storyboard};
use FFMpeg\Storage\{MultipartUploader, ObjectTarget, TransferControl, UploadCheckpoint, UploadException, UploadOptions};
use FFMpeg\Subtitle\SubtitleConverter;
use Symfony\Component\Process\Process;
use Tests\FFMpeg\Unit\Storage\FileObjectStorage;

require __DIR__.'/../../vendor/autoload.php';
require_once __DIR__.'/../../tests/FFMpeg/Unit/Storage/FileObjectStorage.php';

function expect(bool $ok, string $step): void
{
    if (!$ok) {
        throw new RuntimeException($step);
    }
}

umask(0077);
expect(mkdir($argv[1], 0700), 'Fresh directory required');
$root = realpath($argv[1]);
mkdir($root.'/private');
mkdir($root.'/remote');
$source = $root.'/clip.mp4';
(new Process(['ffmpeg', '-v', 'error', '-n', '-f', 'lavfi', '-i', 'testsrc2=size=640x360:rate=25:d=6',
    '-c:v', 'libx264', '-movflags', '+faststart', $source]))->mustRun();
$cover = (new CoverSelector())->generate($source, $root.'/cover', manualMs: 1000)[0];
$motion = (new MotionPreview())->generate($source, $root.'/motion', [$cover['timeMs']]);
$board = (new Storyboard())->generate($source, $root.'/board');
expect(array_column($board['cues'], 'endMs') === [5000, 6000], 'Storyboard tail');
$sub = (new SubtitleConverter())->convert("1\n00:00:00,000 --> 00:00:01,000\nCaption\n", 'srt', 'en', 'en', 'English', 6000, 250, true);
expect(str_contains($sub['webvtt'], '00:00:00.250 --> 00:00:01.250') && $sub['track']['forced'], 'Subtitle timing');
file_put_contents($root.'/caption.vtt', $sub['webvtt']);
$assets = [$root.'/caption.vtt', $root.'/motion/'.$motion['file'], $root.'/board/index.vtt'];
$hash = static fn (string $path): string => hash_file('sha256', $path);
$before = array_map($hash, $assets);

$output = HlsOutput::create(ContainerPath::from($root.'/target'))
    ->rendition(Rendition::create(RenditionId::named('low'), 320, 180, 300000))
    ->rendition(Rendition::create(RenditionId::named('high'), 640, 360, 750000));
$plan = WorkflowPlan::create()->input(InputId::named('source'), ContainerPath::from($source))->output($output);
$checkpoint = new WorkflowCheckpoint($root.'/private', 'encode', random_bytes(32));
$runner = new WorkflowRunner();
$control = new WorkflowControl(static function (array $event) use (&$control): void {
    if ($event['stage'] === 'encode:low' && $event['percent'] > 0) {
        $control->pause();
    }
});
try {
    $runner->executeResumable($plan, $checkpoint, control: $control);
} catch (RuntimeException $error) {
    if ($checkpoint->status()['status'] !== 'paused') {
        throw $error;
    }
}
expect(!file_exists($root.'/target') && $checkpoint->status()['status'] === 'paused', 'Premature publication');
$runner->executeResumable($plan, $checkpoint, true);
expect($checkpoint->status()['reused'] === ['low'], 'Missing stage reuse');

$store = new FileObjectStorage($root.'/remote');
$uploader = new MultipartUploader($store, new UploadOptions(1));
$part = $root.'/target/vlow/segment_00000.m4s';
$target = new ObjectTarget('test-bucket', 'vlow/segment_00000.m4s');
$job = new UploadCheckpoint($root.'/private', 'transfer', random_bytes(32));
$confirmed = 0;
$transfer = new TransferControl(static function () use (&$confirmed): ?string {
    return $confirmed ? 'cancelled' : null;
}, observe: static function (array $event) use (&$confirmed): void {
    $confirmed = $event['confirmedBytes'];
});
try {
    $uploader->upload($part, $target, $job, control: $transfer);
    throw new RuntimeException('Cancellation ignored');
} catch (UploadException $error) {
    expect($error->reason() === 'cancelled' && $confirmed === filesize($part), 'Transfer state');
}
$result = $uploader->resume($part, $target, $job);
expect($result->status()->state() === 'verified' && $result->metrics()['submittedBytes'] === 0, 'Unexpected resend');
expect($hash($part) === $hash($store->object($target).'/data'), 'Readback');
expect($before === array_map($hash, $assets), 'Sidecar changed');
echo json_encode(['reused' => $checkpoint->status()['reused'], 'bytes' => $confirmed, 'assets' => $before], JSON_THROW_ON_ERROR).PHP_EOL;
