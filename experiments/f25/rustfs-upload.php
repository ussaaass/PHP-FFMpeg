<?php

declare(strict_types=1);

use FFMpeg\Storage\{MultipartUploader, ObjectRange, ObjectReader, ObjectTarget, S3ObjectStorage, TransferControl,
    UploadCheckpoint, UploadCleanup, UploadException, UploadOptions};

[, $sdk, $directory, $bucketSuffix, $job, $mode, $threshold, $partBytes, $fault] = $argv;
require $sdk;
require dirname(__DIR__, 2).'/vendor/autoload.php';
require __DIR__.'/rustfs-client.php';

$id = rustfsRunId();
if (!in_array($bucketSuffix, ['', '-media', '-transfer'], true) || !preg_match('/\A[a-z0-9-]+\z/', $job)) exit(2);
if ($fault === 'wrong-bucket') $bucketSuffix = '-media';
$bucket = 'f25-'.$id.$bucketSuffix;
$key = $id.'/'.$job;
$target = new ObjectTarget($bucket, $fault === 'wrong-target' ? $key.'-other' : $key);
$checkpoint = new UploadCheckpoint($directory, $job, (string) getenv('F25_LIVE_CHECKPOINT_KEY'));
$trace = $directory.'/'.$job.'-'.$mode.'-'.getmypid().'.ndjson';
$start = hrtime(true);
$sampleTemp = static function (): array {
    $logical = $allocated = $count = 0;
    foreach (new FilesystemIterator(sys_get_temp_dir(), FilesystemIterator::SKIP_DOTS) as $file) {
        clearstatcache(true, $file->getPathname());
        $sample = stat($file->getPathname());
        if ($sample === false) continue;
        $logical += $sample['size'];
        $allocated += $sample['blocks'] * 512;
        ++$count;
    }
    return ['visibleBytes' => $logical, 'visibleAllocatedBytes' => $allocated, 'visibleFiles' => $count];
};
$write = static function (array $row) use ($trace, $start): void {
    file_put_contents($trace, json_encode(['pid' => getmypid(), 'seconds' => (hrtime(true) - $start) / 1e9] + $row, JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
};
$signal = null;
$heads = 0;
$parts = 0;
$verificationTime = 0;
$readbackFinished = false;
$observe = static function ($request, $options, $http) use ($write, $sampleTemp, $fault, &$signal, &$heads, &$parts, &$verificationTime, &$readbackFinished) {
    $method = $request->getMethod();
    parse_str($request->getUri()->getQuery(), $query);
    $operation = match (true) {
        isset($query['partNumber']) => 'UploadPart',
        isset($query['uploads']) => 'CreateMultipartUpload',
        isset($query['uploadId']) => match ($method) {'GET' => 'ListParts', 'POST' => 'CompleteMultipartUpload', 'DELETE' => 'AbortMultipartUpload'},
        default => $method,
    };
    $ordinal = $method === 'HEAD' ? ++$heads : ($operation === 'UploadPart' ? ++$parts : null);
    if ($fault === 'exit-before-complete' && $operation === 'CompleteMultipartUpload') exit(74);
    if ($fault === 'exit-before-get' && $operation === 'GET') exit(76);
    if ($fault === 'late-final-head' && $operation === 'HEAD' && $readbackFinished) $verificationTime = 2000000000;
    if ($fault === 'exit-final-head' && $operation === 'HEAD' && $readbackFinished) exit(77);
    $write(['request' => $operation, 'ordinal' => $ordinal, 'part' => $query['partNumber'] ?? null,
        'uploadIdHash' => isset($query['uploadId']) ? hash('sha256', $query['uploadId']) : null,
        'pinnedVersion' => $query['versionId'] ?? null, 'checksum' => $request->getHeaderLine('x-amz-checksum-sha256'),
        'ifMatch' => $request->getHeaderLine('If-Match'), 'ifNoneMatch' => $request->getHeaderLine('If-None-Match'),
        'range' => $request->getHeaderLine('Range'), 'bytes' => (int) $request->getHeaderLine('Content-Length'),
        'temp' => $sampleTemp()]);
    if (($fault === 'hold-put' && $operation === 'PUT') || ($fault === 'hold-complete' && $operation === 'CompleteMultipartUpload')) {
        $gate = sys_get_temp_dir().'/held';
        touch($gate);
        $until = microtime(true) + 20;
        while (!is_file($gate.'.release')) {
            if (microtime(true) > $until) throw new RuntimeException('PUT barrier expired');
            usleep(10000);
        }
    }
    return $http($request, $options)->then(static function ($response) use ($write, $operation, $ordinal, $fault, &$signal, &$verificationTime, &$readbackFinished) {
        $status = $response->getStatusCode();
        $write(['response' => $operation, 'status' => $status, 'etag' => $response->getHeaderLine('ETag'),
            'version' => $response->getHeaderLine('x-amz-version-id'), 'checksum' => $response->getHeaderLine('x-amz-checksum-sha256')]);
        if ($status >= 200 && $status < 300) {
            if ($operation === 'ListParts' && $fault === 'omit-list-sha') {
                $xml = preg_replace('~<ChecksumSHA256>[^<]+</ChecksumSHA256>~', '', (string) $response->getBody(), -1, $removed);
                $write(['omittedChecksums' => $removed]);
                return $response->withBody(GuzzleHttp\Psr7\Utils::streamFor($xml))->withHeader('Content-Length', (string) strlen($xml));
            }
            if ($fault === 'hold' && $operation === 'UploadPart' && $ordinal === 1) {
                $gate = sys_get_temp_dir().'/held';
                touch($gate);
                $until = microtime(true) + 20;
                while (!is_file($gate.'.release')) {
                    if (microtime(true) > $until) throw new RuntimeException('Owner barrier expired');
                    usleep(10000);
                }
            }
            if ($fault === 'exit-create' && $operation === 'CreateMultipartUpload') exit(71);
            if ($fault === 'exit-part-'.$ordinal && $operation === 'UploadPart') exit(72);
            if (in_array($fault, ['lost-put', 'lost-abort', 'lost-complete'], true)
                && $operation === match ($fault) {'lost-put' => 'PUT', 'lost-complete' => 'CompleteMultipartUpload', default => 'AbortMultipartUpload'}) {
                return new GuzzleHttp\Promise\RejectedPromise(['connection_error' => true,
                    'exception' => new RuntimeException('Test client dropped a successful HTTP response')]);
            }
            if ($operation === 'HEAD' && $ordinal === 2) {
                if ($fault === 'pause-head') $signal = 'paused';
                if ($fault === 'cancel-head') $signal = 'cancelled';
                if ($fault === 'exit-first-head') exit(79);
                if ($fault === 'wall-head') usleep(1100000);
                if (in_array($fault, ['late-head', 'late-verify'], true)) $verificationTime = 2000000000;
            }
            if ($operation === 'GET' && in_array($fault, ['short-get', 'exit-mid-get', 'exit-final-head', 'late-final-head'], true)) {
                $stream = $response->getBody();
                $used = false;
                $body = GuzzleHttp\Psr7\FnStream::decorate($stream, ['read' => static function (int $length) use ($stream, $fault, &$used) {
                    if ($fault === 'short-get') $length = min(7, $length);
                    if ($fault === 'exit-mid-get' && $used) exit(78);
                    $used = true;
                    return $stream->read($length);
                }, 'eof' => static function () use ($stream, $fault, &$used, &$readbackFinished): bool {
                    if ($fault === 'short-get' && $used) return true;
                    $eof = $stream->eof();
                    if ($eof) $readbackFinished = true;
                    return $eof;
                }]);
                return $response->withBody($body);
            }
        }
        return $response;
    }, static function ($reason) use ($write, $operation): GuzzleHttp\Promise\RejectedPromise {
        $response = is_array($reason) ? ($reason['response'] ?? null) : null;
        if ($response !== null) $write(['response' => $operation, 'status' => $response->getStatusCode()]);
        return new GuzzleHttp\Promise\RejectedPromise($reason);
    });
};
$client = rustfsClient($observe);
$storage = new S3ObjectStorage($client, $fault === 'wrong-scope' ? $id.'-other' : $id, true, 30,
    stableRanges: true, strictMultipart: $fault !== 'disable-multipart');
$options = new UploadOptions(multipartThreshold: (int) $threshold, partBytes: (int) $partBytes, maxRetries: 0);
$uploader = new MultipartUploader($storage, $options);
if (in_array($fault, ['commit-evidence-write', 'exit-before-verified', 'verified-write', 'exit-before-snapshot'], true)) {
    require dirname(__DIR__, 2).'/tests/FFMpeg/Unit/Storage/checkpoint-fault.php';
    $GLOBALS['fault'] = $fault;
}
$control = new TransferControl(static function (string $stage) use (&$signal): ?string { return $signal; },
    in_array($fault, ['late-head', 'wall-head'], true) ? 1.0 : null, static function (array $event) use ($write, $fault): void {
        $write(['progress' => $event]);
        if (isset($event['confirmedParts']) && $fault === 'exit-saved-'.$event['confirmedParts'] && $event['confirmedParts'] > 0) exit(73);
    }, stageSeconds: in_array($fault, ['late-verify', 'late-final-head'], true) ? ['verify' => 1] : [],
    clock: in_array($fault, ['late-head', 'late-verify', 'late-final-head'], true) ? static function () use (&$verificationTime): int { return $verificationTime; } : null);
$source = $directory.'/source';
$report = ['pid' => getmypid(), 'mode' => $mode, 'fault' => $fault];
try {
    if ($mode === 'remote') {
        $plain = rustfsClient();
        $report['sessions'] = [];
        foreach ($plain->getPaginator('ListMultipartUploads', ['Bucket' => $bucket, 'Prefix' => $key]) as $page) {
            foreach ($page['Uploads'] ?? [] as $entry) {
                if ($entry['Key'] === $key) $report['sessions'][] = hash('sha256', $entry['UploadId']);
            }
        }
        $report['present'] = $storage->head($target) !== null;
    } elseif ($mode === 'cleanup') {
        $cleanup = new UploadCleanup($storage);
        $report['preview'] = $cleanup->previewCleanup($checkpoint);
        if ($fault === 'release-local' || !$report['preview']['localRelease']) $cleanup->cleanup($checkpoint);
    } elseif ($mode === 'abort') {
        $report['abort'] = (new UploadCleanup($storage))->abandon($target, $checkpoint);
    } elseif ($mode === 'audit') {
        $audit = rustfsClient()->getObject(['Bucket' => $bucket, 'Key' => $key, '@http' => ['stream' => true]]);
        $report['audit'] = rustfsResult($audit);
        if ($report['audit']['sdk']['bodySha256'] !== hash_file('sha256', $source)) throw new LogicException('Independent digest mismatch');
        $receipt = $storage->head($target);
        $length = filesize($source);
        $rangeControl = new TransferControl(observe: static function (array $event) use ($write, $sampleTemp): void {
            $write(['rangeProgress' => $event, 'temp' => $sampleTemp()]);
        });
        foreach (array_unique([0, max(0, $length - 19), max(0, min($length - 1, (int) $partBytes - 7))]) as $offset) {
            if ($length === 0) break;
            $span = min($length - $offset, 37);
            $bytes = '';
            $metrics = (new ObjectReader($storage))->read($target, $receipt, new ObjectRange($offset, $span),
                static function ($chunk) use (&$bytes): void { $bytes .= $chunk; }, $rangeControl);
            if ($bytes !== file_get_contents($source, false, null, $offset, $span)) throw new LogicException('Range mismatch');
            $report['ranges'][] = ['offset' => $offset, 'length' => $span, 'sha256' => hash('sha256', $bytes), 'metrics' => $metrics];
        }
    } elseif ($mode !== 'status') {
        $result = $uploader->$mode($source, $target, $checkpoint, control: $control);
        $report['metrics'] = $result->metrics();
        $report['returnedReceipt'] = $result->receipt() !== null;
    }
} catch (UploadException $error) {
    $report['reason'] = $error->reason();
    $report['stage'] = $error->stage();
    $report['metrics'] = $error->metrics();
}
$status = $checkpoint->status();
$report['checkpoint'] = ['state' => $status->state(), 'parts' => $status->confirmedParts(),
    'revision' => $status->revision(), 'verified' => $status->verifiedObject()];
if (is_file($directory.'/'.$job.'.json')) {
    $saved = json_decode(substr(file_get_contents($directory.'/'.$job.'.json'), 65), true, 12, JSON_THROW_ON_ERROR);
    $report['checkpoint']['uploadIdHash'] = isset($saved['upload']) ? hash('sha256', $saved['upload']) : null;
    $report['checkpoint']['snapshot'] = isset($saved['evidence']['bytes']);
    $report['checkpoint']['identity'] = isset($saved['evidence']['etag']) ? hash('sha256', $saved['evidence']['etag']) : null;
}
$report['checkpointBytes'] = is_file($directory.'/'.$job.'.json') ? filesize($directory.'/'.$job.'.json') : 0;
$report['peakPhpBytes'] = memory_get_peak_usage(true);
$report['seconds'] = (hrtime(true) - $start) / 1e9;
rustfsRecord($report);
