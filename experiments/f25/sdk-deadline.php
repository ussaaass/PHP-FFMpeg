<?php

declare(strict_types=1);

use Aws\S3\S3Client;
use FFMpeg\Storage\{MultipartUploader, ObjectTarget, S3ObjectStorage, TransferControl, UploadCheckpoint, UploadException};
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\{FnStream, Response, Utils};

require dirname(__DIR__, 2).'/vendor/autoload.php';
require $argv[1];
[, , $dir, $mode] = $argv;
$resume = $mode === 'resume';
if (!$resume && !mkdir($dir, 0700)) exit(2);
$key = getenv('F25_FIXTURE_KEY');
$job = new UploadCheckpoint($dir, 'job', $key);
$target = new ObjectTarget('test-bucket', 'media/file');
$trace = $progress = [];
$signal = null;
$closed = 0;
$handler = static function ($request) use ($dir, $mode, &$trace, &$signal, &$closed) {
    $method = $request->getMethod();
    $trace[] = $method;
    if ($request->getUri()->getPath() !== '/test-bucket/media/file') throw new LogicException('target');
    $file = $dir.'/object';
    if ($method === 'PUT') {
        if (file_exists($file)) throw new LogicException('duplicate submission');
        $body = (string) $request->getBody();
        file_put_contents($file, $body);
        $headers = ['ETag' => '"fixture"', 'x-amz-version-id' => '1', 'Content-Length' => (string) strlen($body),
            'x-amz-meta-ffmpeg-upload' => $request->getHeaderLine('x-amz-meta-ffmpeg-upload')];
        file_put_contents($dir.'/headers', json_encode($headers));
        if ($mode === 'put') usleep(280000);
        return new FulfilledPromise(new Response(200, array_diff_key($headers, ['Content-Length' => 1])));
    }
    if (!file_exists($file)) return new FulfilledPromise(new Response(404));
    $headers = json_decode(file_get_contents($dir.'/headers'), true);
    if ($method === 'GET') {
        $stream = Utils::streamFor(fopen($file, 'rb'));
        $body = FnStream::decorate($stream, ['close' => static function () use ($stream, &$closed, $mode): void {
            $stream->close();
            ++$closed;
            if ($mode === 'get') usleep(280000);
        }]);
        return new FulfilledPromise(new Response(200, $headers, $body));
    }
    if ($method !== 'HEAD') throw new LogicException('method');
    if (count($trace) === 5) {
        if (in_array($mode, ['cancelled', 'paused'], true)) $signal = $mode;
        elseif (!in_array($mode, ['get', 'observer'], true)) usleep(280000);
        if ($mode === 'stage-error') return new FulfilledPromise(new Response(503));
    }
    return new FulfilledPromise(new Response(200, $headers));
};
$client = new S3Client(['version' => 'latest', 'region' => 'us-east-1', 'endpoint' => 'https://example.invalid',
    'use_path_style_endpoint' => true, 'retries' => 0, 'credentials' => false, 'http_handler' => $handler]);
$uploader = new MultipartUploader(new S3ObjectStorage($client, 'fixture', true));
$control = new TransferControl(static function () use (&$signal) { return $signal; }, in_array($mode, ['overall', 'get', 'put'], true) ? 0.15 : null,
    static function ($event) use (&$progress, $mode) {
        if ($mode === 'observer' && $event['percent'] === 100) throw new RuntimeException('fixture observer');
        $progress[] = [$event['stage'], $event['percent'], $event['elapsedSeconds']];
    }, in_array($mode, ['stage', 'stage-error'], true) ? ['verify' => 0.15] : ($mode === 'request' ? ['request' => 0.15] : []), $mode === 'object' ? 0.15 : null);
if ($mode === 'object') $control = $control->forObject();
$reason = null;
try {
    $uploader->{$resume ? 'resume' : 'upload'}(dirname(__DIR__, 2).'/composer.json', $target, $job, null, $control);
} catch (UploadException $error) {
    $reason = $error->reason();
}
$state = $job->status()->state();
$elapsed = $control->elapsed();
echo json_encode(['pid' => getmypid()] + compact('mode', 'reason', 'trace', 'state', 'progress', 'elapsed', 'closed'))."\n";
$expected = $resume ? null : (in_array($mode, ['cancelled', 'paused'], true) ? $mode : 'deadline');
$expectedTrace = $resume ? ['HEAD', 'GET', 'HEAD'] : ['HEAD', 'PUT', 'HEAD', 'GET', 'HEAD'];
if ($mode === 'get') array_pop($expectedTrace);
if ($mode === 'put') $expectedTrace = ['HEAD', 'PUT'];
if ($mode === 'observer') $expected = 'observer_failed';
if ($reason !== $expected || $closed !== ($mode === 'put' ? 0 : 1)
    || $state !== ($resume || $mode === 'observer' ? 'verified' : 'verifying')
    || in_array(100, array_column($progress, 1), true) !== $resume
    || $trace !== $expectedTrace) exit(1);
