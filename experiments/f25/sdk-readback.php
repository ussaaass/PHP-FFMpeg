<?php

declare(strict_types=1);

use Aws\S3\S3Client;
use FFMpeg\Storage\{MultipartUploader, ObjectTarget, S3ObjectStorage, TransferControl, UploadCheckpoint, UploadException, UploadOptions};
use GuzzleHttp\Promise\{FulfilledPromise, PromiseInterface, RejectedPromise};
use GuzzleHttp\Psr7\{FnStream, Response, Utils};
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require $argv[1] ?? throw new InvalidArgumentException('Supply the SDK autoloader and a new results directory.');

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new LogicException($message);
    }
}

function run(string $root, array $case, string $mode): array
{
    $source = $root.'/source';
    $data = file_get_contents($source);
    $version = array_key_exists('version', $case) ? $case['version'] : '1';
    $gets = $case['gets'] ?? ['full'];
    $timeout = $case['timeout'] ?? 5;
    $trace = [];
    $queries = [];
    $ifMatches = [];
    $closed = 0;
    $heads = 0;
    $signal = null;
    $now = 0;
    $progress = $headVersions = [];
    $remote = $root.'/remote-object';
    $etag = $case['etag'] ?? '"same"';
    $commitResponse = static function (array $headers, string $body = '') use ($case, $root, $remote, &$trace, &$headVersions, &$progress): PromiseInterface {
        if ($case['commitExit'] ?? false) {
            file_put_contents($root.'/exit-trace', json_encode(['pid' => getmypid(), 'methods' => $trace,
                'headVersions' => $headVersions, 'commitVersion' => null, 'progress' => $progress, 'returnedReceipt' => false,
                'metrics' => ['requests' => count($trace), 'submittedBytes' => filesize($remote), 'readbackBytes' => 0]], JSON_THROW_ON_ERROR));
            exit(72);
        }
        if ($case['commit503'] ?? false) return new FulfilledPromise(new Response(503));
        if ($case['commitLost'] ?? false) {
            return new RejectedPromise(['exception' => new RuntimeException('fixture lost commit response'), 'connection_error' => true]);
        }
        if (isset($case['commitVersion'])) {
            $headers['x-amz-version-id'] = $case['commitVersion'];
        }
        return new FulfilledPromise(new Response(200, $headers, $body));
    };
    $handler = static function (RequestInterface $request, array $options) use ($root, $data, $case, $version, $timeout, $commitResponse, $remote, $etag, &$gets, &$trace, &$queries, &$ifMatches, &$closed, &$heads, &$signal, &$now, &$headVersions): PromiseInterface {
        $method = $request->getMethod();
        $query = $request->getUri()->getQuery();
        $trace[] = $method;
        $queries[] = $query;
        $ifMatches[] = $request->getHeaderLine('If-Match');
        $key = $case['key'] ?? 'a.bin';
        check((string) $request->getUri()->getHost() === 'example.invalid' && $request->getUri()->getPath() === '/test-bucket/'.$key, 'fixture target');
        check($options['timeout'] === $timeout && $options['connect_timeout'] === $timeout
            && $options['read_timeout'] === $timeout && $options['allow_redirects'] === false, 'request limits');
        $markerFile = $root.'/remote-marker';
        if ($method === 'HEAD' && !is_file($markerFile)) {
            $headVersions[] = ['status' => 404, 'version' => null];
            return new FulfilledPromise(new Response(404));
        }
        if ($case['multipart'] ?? false) {
            $xmlHeaders = ['Content-Type' => 'application/xml'];
            $parts = str_split($data, $case['partBytes'] ?? 8388608);
            $uploadId = 'fixture-upload';
            if ($method === 'POST' && $query === 'uploads') {
                check(!is_file($root.'/pending-marker'), 'single Create');
                file_put_contents($root.'/pending-marker', $request->getHeaderLine('x-amz-meta-ffmpeg-upload'));
                return new FulfilledPromise(new Response(200, $xmlHeaders,
                    '<InitiateMultipartUploadResult><UploadId>'.$uploadId.'</UploadId></InitiateMultipartUploadResult>'));
            }
            parse_str($query, $parameters);
            if (($parameters['uploadId'] ?? null) === $uploadId) {
                if ($method === 'PUT') {
                    $number = (int) ($parameters['partNumber'] ?? 0);
                    check(isset($parts[$number - 1]), 'planned part number');
                    $part = $root.'/remote-part-'.$number;
                    $bytes = $parts[$number - 1];
                    $checksum = base64_encode(hash('sha256', $bytes, true));
                    check((!is_file($part) || !empty($case['omitListChecksum']))
                        && $request->getHeaderLine('x-amz-checksum-sha256') === $checksum
                        && $request->getBody()->getContents() === $bytes, 'single UploadPart with exact bytes');
                    file_put_contents($part, $bytes);
                    return new FulfilledPromise(new Response(200, ['ETag' => '"part"', 'x-amz-checksum-sha256' => $checksum]));
                }
                $items = $committed = '';
                foreach (array_keys($parts) as $index) {
                    $number = $index + 1;
                    $part = $root.'/remote-part-'.$number;
                    if (!is_file($part)) continue;
                    $bytes = file_get_contents($part);
                    $checksum = base64_encode(hash('sha256', $bytes, true));
                    $items .= '<Part><PartNumber>'.$number.'</PartNumber><Size>'.strlen($bytes)
                        .'</Size><ETag>"part"</ETag>'
                        .(!empty($case['omitListChecksum']) ? '' : '<ChecksumSHA256>'.$checksum.'</ChecksumSHA256>').'</Part>';
                    $committed .= $bytes;
                }
                if ($method === 'GET') {
                    if (is_file($root.'/remote-marker-retained')) {
                        return new FulfilledPromise(new Response(404, $xmlHeaders, '<Error><Code>NoSuchUpload</Code></Error>'));
                    }
                    return new FulfilledPromise(new Response(200, $xmlHeaders,
                        '<ListPartsResult><IsTruncated>false</IsTruncated>'.$items.'</ListPartsResult>'));
                }
                $body = $request->getBody()->getContents();
                check($method === 'POST' && !is_file($markerFile) && $request->getHeaderLine('If-None-Match') === '*'
                    && $committed === $data, 'single conditional Complete');
                foreach ($parts as $index => $bytes) {
                    check(str_contains($body, '<PartNumber>'.($index + 1).'</PartNumber>')
                        && str_contains($body, base64_encode(hash('sha256', $bytes, true))), 'Complete part identity');
                }
                file_put_contents($remote, $committed);
                rename($root.'/pending-marker', $markerFile);
                return $commitResponse($xmlHeaders,
                    '<CompleteMultipartUploadResult><Bucket>test-bucket</Bucket><Key>'.$key.'</Key><ETag>'.$etag.'</ETag></CompleteMultipartUploadResult>');
            }
        }
        if ($method === 'PUT') {
            $body = $request->getBody()->getContents();
            check(!is_file($markerFile) && $request->getHeaderLine('If-None-Match') === '*'
                && $body === $data && $request->getHeaderLine('x-amz-checksum-sha256') === base64_encode(hash('sha256', $body, true)), 'Put bytes and condition');
            file_put_contents($remote, $body);
            file_put_contents($markerFile, $request->getHeaderLine('x-amz-meta-ffmpeg-upload'));
            return $commitResponse(['ETag' => $case['commitTag'] ?? $etag]);
        }
        $data = file_get_contents($remote);
        $headers = ['Content-Length' => (string) strlen($data), 'ETag' => $etag,
            'x-amz-meta-ffmpeg-upload' => file_get_contents($markerFile)];
        if ($version !== null) {
            $headers['x-amz-version-id'] = $version;
        }
        if ($method === 'HEAD') {
            if ($case['headUnavailable'] ?? false) {
                return new RejectedPromise(['exception' => new RuntimeException('fixture HEAD unavailable'),
                    'response' => new Response(503)]);
            }
            if (++$heads === 2 && isset($case['last'])) {
                $headers['x-amz-version-id'] = $case['last'];
            }
            if ($heads === ($case['stopHead'] ?? 0)) {
                $stop = $case['stop'] ?? null;
                if ($stop === 'wall') usleep(280000);
                if (in_array($stop, ['overall', 'verify', 'request', 'object', 'verify-503'], true)) $now += 280000000;
                if (in_array($stop, ['paused', 'cancelled', 'signal-time'], true)) $signal = $stop;
                if ($stop === 'verify-503') {
                    $headVersions[] = ['status' => 503, 'version' => null];
                    return new FulfilledPromise(new Response(503));
                }
                if ($stop === 'marker') $headers['x-amz-meta-ffmpeg-upload'] = str_repeat('0', 64);
                if ($stop === 'length') $headers['Content-Length'] = (string) (strlen($data) + 1);
            }
            $headVersions[] = ['status' => 200, 'version' => $headers['x-amz-version-id'] ?? null];
            return new FulfilledPromise(new Response(200, $headers));
        }
        check($method === 'GET' && $gets !== [], 'unexpected request');
        $query = $version === null || $version === 'null' ? '' : 'versionId='.rawurlencode($version);
        check($request->getUri()->getQuery() === $query && $request->getHeaderLine('If-Match') === $etag
            && $request->getHeaderLine('Range') === '' && $options['stream'] === true, 'conditional full GET');
        $step = array_shift($gets);
        if (is_array($step)) {
            $headers = $step + $headers;
        }
        $code = is_int($step) ? $step : ($step === 'slowdown' ? 400 : 200);
        $body = match ($step) {
            'short', 'throw', 'empty', 'broken-response' => substr($data, 0, 7),
            'shorter' => substr($data, 0, 11),
            'corrupt' => (~$data[0]).substr($data, 1),
            'extra' => $data.'!',
            default => $data,
        };
        if ($code >= 400) {
            $xml = $step === 'slowdown' ? '<Error><Code>SlowDown</Code></Error>' : '<Error/>';
            return new RejectedPromise(['exception' => new RuntimeException('fixture HTTP error'),
                'response' => new Response($code, ['Content-Type' => 'application/xml'], $xml)]);
        }
        $stream = Utils::streamFor($body);
        $stream = FnStream::decorate($stream, [
            'close' => static function () use ($stream, &$closed): void {
                if ($stream->isReadable()) {
                    ++$closed;
                    $stream->close();
                }
            },
            'eof' => static fn (): bool => !in_array($step, ['throw', 'empty'], true) && $stream->eof(),
            'read' => static function (int $length) use ($stream, $step): string {
                if ($step === 'throw' && $stream->eof()) {
                    throw new RuntimeException('fixture stream interrupted');
                }
                if ($step === 'timeout') {
                    usleep(1050000);
                }
                return $stream->read($length);
            },
        ]);
        $response = new Response($code, $headers, $stream);
        return $step === 'broken-response'
            ? new RejectedPromise(['exception' => new RuntimeException('fixture interrupted HTTP transfer'), 'response' => $response])
            : new FulfilledPromise($response);
    };
    $checkpoint = new UploadCheckpoint($root, 'job', getenv('F25_HEAD_FIXTURE_KEY') ?: str_repeat('local-sdk-fixture-', 3));
    $client = new S3Client(['version' => 'latest', 'region' => 'us-east-1', 'endpoint' => 'https://example.invalid',
        'use_path_style_endpoint' => true, 'retries' => 0, 'credentials' => false, 'http_handler' => $handler]);
    $uploader = new MultipartUploader(new S3ObjectStorage($client, 'readback-fixture', true, $timeout,
        strictMultipart: empty($case['disableMultipart'])),
        new UploadOptions(multipartThreshold: ($case['multipart'] ?? false) ? 1 : 16777216,
            partBytes: $case['partBytes'] ?? 8388608, maxRetries: $case['retries'] ?? 2));
    $stop = $case['stop'] ?? null;
    $control = !isset($case['stopHead']) ? null : new TransferControl(
        signal: static function () use (&$signal, &$now): ?string {
            if ($signal === 'signal-time') {
                $now += 280000000;
                return 'paused';
            }
            return $signal;
        }, seconds: in_array($stop, ['wall', 'overall', 'signal-time'], true) ? 0.15 : null,
        observe: static function (array $event) use (&$progress, $stop, &$heads): void {
            $progress[] = [$event['stage'], $event['percent']];
            if ($stop === 'observer' && $heads === 1 && $event['stage'] === 'verifying') {
                throw new RuntimeException('fixture observer');
            }
        }, stageSeconds: in_array($stop, ['verify', 'verify-503'], true) ? ['verify' => 0.15]
            : ($stop === 'request' ? ['request' => 0.15] : []), objectSeconds: $stop === 'object' ? 0.15 : null,
        clock: $stop === 'wall' ? null : static function () use (&$now): int { return $now; });
    if ($stop === 'object') $control = $control->forObject();
    $reason = null;
    $errorStage = null;
    $returnedReceipt = false;
    $retryable = false;
    try {
        $result = $uploader->$mode($source, new ObjectTarget('test-bucket', $case['key'] ?? 'a.bin'), $checkpoint, null, $control);
        $returnedReceipt = $result->receipt() !== null;
        $metrics = $result->metrics();
    } catch (UploadException $e) {
        $reason = $e->reason();
        $errorStage = $e->stage();
        $retryable = $e->retryable();
        $metrics = $e->metrics();
    }
    $status = $checkpoint->status();
    $saved = $status->state() === 'new' ? null : json_decode(substr(file_get_contents($root.'/job.json'), 65), true, 12, JSON_THROW_ON_ERROR);
    $operations = ['put' => 0, 'create' => 0, 'part' => 0, 'complete' => 0, 'abort' => 0, 'delete' => 0];
    foreach ($trace as $index => $method) {
        $query = $queries[$index];
        $operation = match ($method) {
            'PUT' => $query === '' ? 'put' : 'part',
            'POST' => $query === 'uploads' ? 'create' : 'complete',
            'DELETE' => $query === '' ? 'delete' : 'abort',
            default => null,
        };
        if ($operation !== null) {
            ++$operations[$operation];
        }
    }
    return ['pid' => getmypid(), 'state' => $status->state(), 'object' => $status->verifiedObject(), 'reason' => $reason,
        'errorStage' => $errorStage, 'returnedReceipt' => $returnedReceipt, 'progress' => $progress, 'headVersions' => $headVersions,
        'commitVersion' => $case['commitVersion'] ?? null, 'remoteSha256' => is_file($remote) ? hash_file('sha256', $remote) : null,
        'retainedSha256' => is_file($remote.'-retained') ? hash_file('sha256', $remote.'-retained') : null,
        'retryable' => $retryable, 'methods' => $trace, 'queries' => $queries, 'ifMatches' => $ifMatches, 'closed' => $closed,
        'attempt' => $status->attempt(), 'revision' => $status->revision(), 'parts' => $status->confirmedParts(),
        'evidence' => $saved['evidence'] ?? null, 'operations' => $operations,
        'checkpointBytes' => $saved === null ? 0 : filesize($root.'/job.json'),
        'phpPeakBytes' => memory_get_peak_usage(true), 'metrics' => $metrics];
}

if (in_array($argv[3] ?? '', ['upload', 'resume'], true)) {
    $case = json_decode($argv[4], true, 12, JSON_THROW_ON_ERROR);
    if (($case['commitSaveFails'] ?? false) || ($case['snapshotSaveFails'] ?? false)) {
        require dirname(__DIR__, 2).'/tests/FFMpeg/Unit/Storage/checkpoint-fault.php';
        $GLOBALS['fault'] = ($case['commitSaveFails'] ?? false) ? 'commit-evidence-write' : 'snapshot-write';
    }
    $result = run($argv[2], $case, $argv[3]);
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
    exit(($argv[5] ?? '') === 'status-exit' ? ($result['reason'] !== null ? 10 : ($result['state'] === 'verified' ? 0 : 11)) : 0);
}

$root = $argv[2] ?? throw new InvalidArgumentException('Supply a new results directory.');
check(!file_exists($root) && mkdir($root, 0700), 'create isolated results directory');
if (($argv[3] ?? '') === 'snapshots') {
    require __DIR__.'/sdk-snapshots.php';
}
if (($argv[3] ?? '') === 'first-head') {
    require __DIR__.'/sdk-first-head.php';
}
$version01 = ['x-amz-version-id' => '01'];
$cases = [
    'normal' => [], 'ordinary-swap' => ['last' => '2', 'state' => 'conflict'],
    'last-swap' => ['last' => '01', 'state' => 'conflict'],
    'get-swap' => ['gets' => [$version01], 'state' => 'conflict', 'lastHead' => false, 'bytes' => 0],
    'absent-version' => ['version' => null], 'null-version' => ['version' => 'null'],
    'numeric-zero' => ['version' => '0'], 'numeric-double-zero' => ['version' => '00'],
    'zero-swap' => ['version' => '0', 'last' => '00', 'state' => 'conflict'],
    'long-swap' => ['version' => str_repeat('9', 128), 'last' => str_repeat('9', 127).'8', 'state' => 'conflict'],
    'null-swap' => ['version' => null, 'last' => 'null', 'state' => 'conflict'],
    'escaped-version' => ['version' => 'opaque+/=Z'],
    'short-once' => ['gets' => ['short', 'full'], 'extraBytes' => 7],
    'multipart-short-once' => ['multipart' => true, 'gets' => ['short', 'full'], 'extraBytes' => 7],
    'multipart-last-swap' => ['multipart' => true, 'last' => '01', 'state' => 'conflict'],
    'short-twice' => ['gets' => ['short', 'shorter', 'full'], 'extraBytes' => 18],
    'short-exhausted' => ['gets' => ['short', 'shorter', 'short'], 'reason' => 'short_read', 'bytes' => 25, 'resume' => true],
    'short-no-retries' => ['gets' => ['short'], 'retries' => 0, 'reason' => 'short_read', 'bytes' => 7, 'resume' => true],
    'short-then-version' => ['gets' => ['short', $version01], 'state' => 'conflict', 'lastHead' => false, 'bytes' => 7],
    'short-then-corrupt' => ['gets' => ['short', 'corrupt'], 'state' => 'conflict', 'lastHead' => false, 'extraBytes' => 7],
    'corrupt' => ['gets' => ['corrupt'], 'state' => 'conflict', 'lastHead' => false],
    'extra' => ['gets' => ['extra'], 'reason' => 'invalid_response', 'extraBytes' => 1],
    'stream-error' => ['gets' => ['throw', 'full'], 'extraBytes' => 7],
    'broken-response' => ['gets' => ['broken-response', 'full']],
    'empty-without-eof' => ['gets' => ['empty', 'full'], 'extraBytes' => 7],
    'stream-deadline-retry' => ['gets' => ['timeout', 'full'], 'timeout' => 1, 'doubleBytes' => true],
    'stream-deadline-exhausted' => ['gets' => ['timeout'], 'timeout' => 1, 'retries' => 0, 'reason' => 'transport_timeout'],
    'zero-byte' => ['emptySource' => true],
    'partial-status' => ['gets' => [206], 'reason' => 'invalid_response', 'bytes' => 0],
    'content-range' => ['gets' => [['Content-Range' => 'bytes 0-6/7']], 'reason' => 'invalid_response', 'bytes' => 0],
    'empty-version-header' => ['gets' => [['x-amz-version-id' => '']], 'version' => null, 'reason' => 'invalid_response', 'bytes' => 0],
    'malformed-version' => ['gets' => [['x-amz-version-id' => 'not a version']], 'reason' => 'invalid_response', 'bytes' => 0],
    'malformed-length' => ['gets' => [['Content-Length' => 'junk']], 'emptySource' => true, 'reason' => 'invalid_response', 'bytes' => 0],
    'length-leading-zero' => ['gets' => [['Content-Length' => '00']], 'emptySource' => true],
    'changed-length' => ['gets' => [['Content-Length' => '1']], 'state' => 'conflict', 'lastHead' => false, 'bytes' => 0],
    'changed-marker' => ['gets' => [['x-amz-meta-ffmpeg-upload' => 'foreign']], 'state' => 'conflict', 'lastHead' => false, 'bytes' => 0],
    'changed-etag' => ['gets' => [['ETag' => '"other"']], 'state' => 'conflict', 'lastHead' => false, 'bytes' => 0],
    'malformed-tag' => ['gets' => [['ETag' => 'unquoted']], 'reason' => 'invalid_response', 'bytes' => 0],
    'condition-failed' => ['gets' => [412], 'state' => 'conflict', 'lastHead' => false, 'bytes' => 0],
    'disappeared' => ['gets' => [404], 'state' => 'conflict', 'lastHead' => false, 'bytes' => 0],
    'denied' => ['gets' => [403], 'reason' => 'permission', 'bytes' => 0],
    'unauthorized' => ['gets' => [401], 'reason' => 'permission', 'bytes' => 0],
    'transient-status' => ['gets' => [503, 429, 'full']],
    'slowdown-code' => ['gets' => ['slowdown', 'full']],
    'request-timeout-status' => ['gets' => [408, 'full']],
];
$errors = 0;
$requests = 0;
foreach ($cases as $name => $case) {
    $directory = $root.'/'.$name;
    mkdir($directory, 0700);
    $data = ($case['emptySource'] ?? false) ? '' : file_get_contents(dirname(__DIR__, 2).'/composer.json');
    file_put_contents($directory.'/source', $data);
    $result = run($directory, $case, 'upload');
    $requests += count($result['methods']);
    echo json_encode(['case' => $name] + $result, JSON_THROW_ON_ERROR), PHP_EOL;
    try {
        $reason = $case['reason'] ?? null;
        $state = $case['state'] ?? ($reason === null ? 'verified' : 'verifying');
        $getSteps = $case['gets'] ?? ['full'];
        $prefix = ($case['multipart'] ?? false) ? ['HEAD', 'POST', 'GET', 'PUT', 'GET', 'POST', 'HEAD'] : ['HEAD', 'PUT', 'HEAD'];
        $expected = array_merge($prefix, array_fill(0, count($getSteps), 'GET'),
            ($case['lastHead'] ?? ($reason === null)) ? ['HEAD'] : []);
        $streams = count(array_filter($getSteps, static fn ($step): bool => $step !== 'slowdown' && (!is_int($step) || $step < 400)));
        check($result['state'] === $state && $result['reason'] === $reason
            && $result['retryable'] === in_array($reason, ['short_read', 'transport_timeout'], true), 'wrong outcome');
        check($result['methods'] === $expected && $result['metrics']['requests'] === count($expected), 'request trace');
        check($result['closed'] === $streams, 'stream closure');
        $readBytes = ($case['doubleBytes'] ?? false) ? 2 * strlen($data) : strlen($data) + ($case['extraBytes'] ?? 0);
        check($result['metrics']['submittedBytes'] === strlen($data) && $result['metrics']['readbackBytes'] === ($case['bytes'] ?? $readBytes), 'byte counters');
        $version = array_key_exists('version', $case) ? $case['version'] : '1';
        check($state === 'verified' ? $result['object'] === ['bytes' => strlen($data), 'sha256' => hash('sha256', $data),
            'etag' => '"same"', 'version' => $version] : $result['object'] === null, 'receipt outcome');
        if ($case['resume'] ?? false) {
            $child = new Process([PHP_BINARY, __FILE__, $argv[1], $directory, 'resume', '{}'], timeout: 15);
            $child->mustRun();
            $resumed = json_decode($child->getOutput(), true, 12, JSON_THROW_ON_ERROR);
            echo json_encode(['resume' => $name, 'exit' => $child->getExitCode()] + $resumed, JSON_THROW_ON_ERROR), PHP_EOL;
            $requests += count($resumed['methods']);
            check($resumed['pid'] !== $result['pid'] && $resumed['state'] === 'verified' && $resumed['reason'] === null
                && $resumed['closed'] === 1 && $resumed['object']['sha256'] === hash('sha256', $data), 'fresh-process receipt');
            check($resumed['methods'] === ['HEAD', 'GET', 'HEAD'] && $resumed['metrics']['requests'] === 3
                && $resumed['metrics']['submittedBytes'] === 0 && $resumed['metrics']['readbackBytes'] === strlen($data), 'resume is read-only');
        }
    } catch (LogicException $e) {
        fwrite(STDERR, $name.': '.$e->getMessage().PHP_EOL);
        ++$errors;
    }
}
echo json_encode(['cases' => count($cases), 'httpRequests' => $requests, 'failed' => $errors]), PHP_EOL;
exit($errors === 0 ? 0 : 1);
