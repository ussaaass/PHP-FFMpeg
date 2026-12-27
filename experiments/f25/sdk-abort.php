<?php

declare(strict_types=1);

use Aws\S3\S3Client;
use FFMpeg\Storage\{MultipartUploader, ObjectTarget, S3ObjectStorage, TransferControl, UploadCheckpoint, UploadCleanup, UploadException, UploadOptions};
use GuzzleHttp\Promise\{FulfilledPromise, RejectedPromise};
use GuzzleHttp\Psr7\Response;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require $argv[1];
if (!mkdir($argv[2], 0700)) exit(2);
$results = [];
foreach ([false, true] as $lost) {
    $dir = $argv[2].'/'.($lost ? 'lost' : 'acknowledged');
    mkdir($dir, 0700);
    $file = $dir.'/input';
    file_put_contents($file, 'abort fixture');
    $trace = [];
    $active = false;
    $handler = static function ($request) use (&$trace, &$active, $lost) {
        $method = $request->getMethod();
        $query = $request->getUri()->getQuery();
        $trace[] = $method.' '.$query;
        if ($request->getUri()->getPath() !== '/test-bucket/media/file') throw new LogicException('target');
        if ($method === 'HEAD') return new FulfilledPromise(new Response(404));
        if ($method === 'POST' && $query === 'uploads') {
            $active = true;
            return new FulfilledPromise(new Response(200, [], '<InitiateMultipartUploadResult><UploadId>owned</UploadId></InitiateMultipartUploadResult>'));
        }
        parse_str($query, $args);
        if (($args['uploadId'] ?? null) !== 'owned') throw new LogicException('upload ID');
        if ($method === 'GET') {
            return $active ? new FulfilledPromise(new Response(200, [], '<ListPartsResult><IsTruncated>false</IsTruncated></ListPartsResult>'))
                : new RejectedPromise(['exception' => new RuntimeException('fixture'), 'response' => new Response(404, ['Content-Type' => 'application/xml'],
                    '<Error><Code>NoSuchUpload</Code></Error>')]);
        }
        if ($method !== 'DELETE' || !$active) throw new LogicException('abort');
        $active = false;
        return $lost ? new RejectedPromise(['connection_error' => true, 'exception' => new RuntimeException('fixture')])
            : new FulfilledPromise(new Response(204));
    };
    $client = new S3Client(['version' => 'latest', 'region' => 'us-east-1', 'endpoint' => 'https://example.invalid',
        'use_path_style_endpoint' => true, 'retries' => 0, 'credentials' => false, 'http_handler' => $handler]);
    $storage = new S3ObjectStorage($client, 'fixture', true);
    $checkpoint = new UploadCheckpoint($dir, 'job', random_bytes(32));
    $target = new ObjectTarget('test-bucket', 'media/file');
    $pause = false;
    $control = new TransferControl(static function () use (&$pause) { return $pause ? 'paused' : null; },
        observe: static function ($event) use (&$pause) { $pause = $event['stage'] === 'uploading'; });
    try {
        (new MultipartUploader($storage, new UploadOptions(1)))->upload($file, $target, $checkpoint, null, $control);
        throw new LogicException('missing pause');
    } catch (UploadException $error) {
        if ($error->reason() !== 'paused') throw $error;
    }
    $cleanup = new UploadCleanup($storage);
    $status = $cleanup->abandon($target, $checkpoint);
    if ($status !== ($lost ? 'abort_unknown' : 'aborted') || $active || count(preg_grep('/^DELETE /', $trace)) !== 1) {
        throw new LogicException('abort result');
    }
    if ($lost && $cleanup->abandon($target, $checkpoint) !== 'abort_unknown') throw new LogicException('false abort success');
    if (count(preg_grep('/^DELETE /', $trace)) !== 1) throw new LogicException('ambiguous abort repeated');
    $results[] = ['lost' => $lost, 'status' => $status, 'state' => $checkpoint->status()->state(), 'trace' => $trace];
}
echo json_encode($results, JSON_THROW_ON_ERROR)."\n";
