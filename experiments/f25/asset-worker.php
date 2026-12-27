<?php

declare(strict_types=1);

use Aws\S3\S3Client;
use FFMpeg\Format\Hls\Workflow\WorkflowCheckpoint;
use FFMpeg\Storage\{AssetManifest, AssetPublisher, ObjectRange, PublicationCheckpoint, S3ObjectStorage, TransferControl, UploadException};
use GuzzleHttp\Promise\{FulfilledPromise, RejectedPromise};
use GuzzleHttp\Psr7\Response;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require $argv[1];
[, , $root, $action, $version, $fault] = $argv;
$job = $root.'/'.$version;
$remote = $root.'/store';
$clock = 0;
$verifying = false;
$key = getenv('F25_FIXTURE_KEY');
if (!$key || !is_dir($remote) || !preg_match('/^[A-Za-z0-9_-]+$/D', $version)) exit(2);
$log = $root.'/trace.ndjson';
$record = static function (array $row) use ($log, $version): void {
    file_put_contents($log, json_encode(['pid' => getmypid(), 'job' => $version, 'time' => microtime(true)] + $row, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);
};
$blockJournal = static function () use ($job): void {
    $path = $job.'/jobs/publication-publish.json';
    $parked = $path.'.parked';
    if (!rename($path, $parked) || !mkdir($path, 0700)) throw new LogicException('journal fault');
    register_shutdown_function(static function () use ($path, $parked): void {
        rmdir($path);
        rename($parked, $path);
    });
};
$handler = static function ($request, $options) use ($remote, $record, $fault, $job, $root, $blockJournal, &$clock, &$verifying) {
    $method = $request->getMethod();
    $name = substr($request->getUri()->getPath(), strlen('/test-bucket/'));
    if ($request->getUri()->getHost() !== 'example.invalid' || !str_starts_with($name, 'assets/demo/')) throw new LogicException('fixture target');
    $path = $remote.'/'.hash('sha256', $name);
    $pointer = $name === 'assets/demo/current.json';
    $condition = $request->getHeaderLine('If-Match');
    $create = $request->getHeaderLine('If-None-Match');
    $range = $request->getHeaderLine('Range');
    $faultPath = getenv('F25_FIXTURE_PUT_PATH');
    $failure = $method === 'PUT' && (($fault === 'manifest-unavailable' && str_ends_with($name, '/manifest.json'))
        || ($fault === 'object-unavailable' && $faultPath !== false && $name === $faultPath));
    $record(compact('method', 'name', 'condition', 'create', 'range', 'failure') + ['bytes' => (int) $request->getHeaderLine('Content-Length')]);
    if ($pointer && $method === 'PUT' && $fault === 'lost-before-write') {
        return new RejectedPromise(['connection_error' => true, 'exception' => new RuntimeException('fixture')]);
    }
    if ($failure) return new FulfilledPromise(new Response(503));
    if ($pointer && $method === 'PUT' && $fault === 'race') {
        touch($job.'/ready');
        $until = microtime(true) + 20;
        while (!file_exists($root.'/release')) {
            if (microtime(true) > $until) throw new LogicException('race barrier');
            usleep(10000);
        }
    }
    $lock = fopen($remote.'/lock', 'c+');
    flock($lock, LOCK_EX);
    try {
        clearstatcache();
        $headers = is_file($path.'.json') ? json_decode(file_get_contents($path.'.json'), true) : null;
        if ($method === 'PUT') {
            if ($headers === null ? $create !== '*' : $condition !== $headers['ETag']) {
                return new FulfilledPromise(new Response(412, [], '<Error><Code>PreconditionFailed</Code></Error>'));
            }
            $body = $request->getBody();
            $file = fopen($path, 'wb');
            while (!$body->eof()) fwrite($file, $body->read(65536));
            fclose($file);
            $sha = hash_file('sha256', $path);
            if (base64_encode(hex2bin($sha)) !== $request->getHeaderLine('x-amz-checksum-sha256')) throw new LogicException('checksum');
            $headers = ['Content-Length' => (string) filesize($path), 'ETag' => '"'.$sha.'"',
                'x-amz-meta-ffmpeg-upload' => $request->getHeaderLine('x-amz-meta-ffmpeg-upload'), 'x-amz-version-id' => bin2hex(random_bytes(8))];
            file_put_contents($path.'.json', json_encode($headers));
            if ($pointer && $fault === 'killed') exit(72);
            if ($pointer && $fault === 'late-cancel') touch($job.'/cancelled');
            if ($pointer && in_array($fault, ['late-deadline', 'lost-deadline'], true)) $clock = 2000000000;
            if ($pointer && $fault === 'save-after-pointer') $blockJournal();
            if ($pointer && in_array($fault, ['lost', 'lost-deadline'], true)) return new RejectedPromise(['connection_error' => true, 'exception' => new RuntimeException('fixture')]);
            return new FulfilledPromise(new Response(200, array_diff_key($headers, ['Content-Length' => 1])));
        }
        if (!$headers) return new FulfilledPromise(new Response(404));
        if ($method === 'HEAD') {
            if ($verifying && (($fault === 'asset-head-deadline' && str_ends_with($name, '/vhigh/segment_00014.m4s'))
                || ($fault === 'manifest-deadline' && str_ends_with($name, '/manifest.json')))) $clock = 2000000000;
            if ($fault === 'replaced' && $name === 'assets/demo/versions/V2/master.m3u8') {
                $headers['x-amz-version-id'] = 'replacement';
            }
            return new FulfilledPromise(new Response(200, $headers));
        }
        parse_str($request->getUri()->getQuery(), $query);
        if ($method !== 'GET' || $condition !== $headers['ETag'] || ($query['versionId'] ?? null) !== $headers['x-amz-version-id']) {
            throw new LogicException('unconditional read');
        }
        if ($range !== '') {
            if (!preg_match('/^bytes=(\d+)-(\d+)$/D', $range, $match)) throw new LogicException('range');
            $headers['Content-Range'] = 'bytes '.$match[1].'-'.$match[2].'/'.$headers['Content-Length'];
            $headers['Content-Length'] = (string) ($match[2] - $match[1] + 1);
            $response = new Response(206, $headers, file_get_contents($path, false, null, (int) $match[1], (int) $headers['Content-Length']));
            ($options['on_headers'])($response);
            return new FulfilledPromise($response);
        }
        return new FulfilledPromise(new Response(200, $headers, fopen($path, 'rb')));
    } finally {
        fclose($lock);
    }
};
$live = getenv('F25_ASSET_RUSTFS') === '1';
$bucket = 'test-bucket';
if ($live) {
    require __DIR__.'/rustfs-client.php';
    require __DIR__.'/rustfs-asset-handler.php';
    $client = rustfsClient(rustfsAssetHandler($fault, $job, $root, $record, $blockJournal));
    $bucket = 'f25-'.rustfsRunId().'-media';
} else {
    $client = new S3Client(['region' => 'us-east-1', 'version' => 'latest', 'endpoint' => 'https://example.invalid',
        'use_path_style_endpoint' => true, 'credentials' => false, 'retries' => 0, 'http_handler' => $handler]);
}
$storage = new S3ObjectStorage($client, 'fixture', true, 5, true, true);
$publisher = new AssetPublisher($storage, $bucket);
$checkpoint = new PublicationCheckpoint($job.'/jobs', 'publish', $key);
$control = new TransferControl(static function (string $stage) use ($fault, $blockJournal, $job, &$clock, &$verifying): ?string {
    if ($stage === 'asset_verify') $verifying = true;
    if ($stage === 'publish_commit' && $fault === 'before-deadline') $clock = 2000000000;
    if ($fault === 'late-cancel' && file_exists($job.'/cancelled')) return 'cancelled';
    if ($fault === 'cancel-before-pointer' && $stage === 'publish_commit') return 'cancelled';
    if ($stage === 'publish_prepare' && $fault === 'save-before-pointer') $blockJournal();
    return $fault === 'pause-before-pointer' && $stage === 'publish_commit' ? 'paused' : null;
}, 240, static function (array $event) use ($record, $fault) {
    $record(['progress' => $event]);
    if ($fault === 'interrupt' && ($event['verifiedObjects'] ?? 0) === 4) exit(71);
}, str_ends_with($fault, '-deadline') ? ['publish_commit' => 1, 'asset_verify' => 1] : [],
    clock: str_ends_with($fault, '-deadline') ? static function () use (&$clock): int { return $clock; } : null);
$start = hrtime(true);
try {
    if ($action === 'inspect-legacy') {
        $result = $publisher->inspectLegacy($checkpoint);
    } elseif ($action === 'rollback-current') {
        $session = $publisher->open('demo');
        $session->read($session->entry(), static function (): void {});
        if ($session->hasMediaCoverage()) throw new LogicException('expected legacy session');
        $result = $publisher->rollback($session, new PublicationCheckpoint($job.'/jobs', 'rollback', $key));
    } elseif ($action === 'resume-sealed') {
        $result = $publisher->publish(AssetManifest::restore(file_get_contents($job.'/sealed'), $key), $checkpoint, $control);
    } elseif ($action === 'publish-against-legacy') {
        $result = $publisher->publish(AssetManifest::restore(file_get_contents($root.'/V1/sealed'), $key), $checkpoint, $control);
    } elseif ($action === 'publish') {
        $manifest = AssetManifest::fromWorkflow($job.'/published', new WorkflowCheckpoint($job.'/private', 'demo', $key), 'demo', $version);
        $sealed = $manifest->seal($key);
        if ($fault === 'seal-only') {
            file_put_contents($job.'/sealed', $sealed);
            echo json_encode(['status' => 'sealed'])."\n";
            exit;
        }
        if ($fault === 'bad-seal') $sealed[0] = $sealed[0] === 'a' ? 'b' : 'a';
        $manifest = AssetManifest::restore($sealed, $key);
        $result = $publisher->publish($manifest, $checkpoint, $control);
    } elseif ($action === 'session') {
        $session = $publisher->open('demo');
        if ($session->version() !== $version) throw new LogicException('wrong version');
        touch($job.'/opened');
        $until = microtime(true) + 240;
        while (!file_exists($job.'/restore')) {
            if (microtime(true) > $until) throw new LogicException('session timeout');
            usleep(10000);
        }
        $dest = $job.'/restore-media';
        mkdir($dest, 0700);
        $bytes = 0;
        $ranges = 0;
        foreach ($session->files() as $path) {
            $file = $dest.'/'.$path;
            if (!is_dir(dirname($file))) mkdir(dirname($file), 0700);
            $out = fopen($file, 'xb');
            $session->read($path, static function ($chunk) use ($out) {
                if (fwrite($out, $chunk) !== strlen($chunk)) throw new LogicException('restore');
            });
            fclose($out);
            if (hash_file('sha256', $file) !== hash_file('sha256', $job.'/published/'.$path)) throw new LogicException('digest');
            $bytes += filesize($file);
            $length = min(filesize($file), 719);
            $offset = random_int(0, filesize($file) - $length);
            $out = '';
            $metric = $session->range($path, new ObjectRange($offset, $length), static function ($chunk) use (&$out) { $out .= $chunk; });
            if ($out !== file_get_contents($file, false, null, $offset, $length)) throw new LogicException('range');
            $ranges += $metric['deliveredBytes'];
        }
        $rollback = file_exists($job.'/rollback') ? $publisher->rollback($session,
            new PublicationCheckpoint($job.'/jobs', 'rollback', $key), $control) : null;
        $result = ['rollback' => $rollback, 'version' => $version, 'objects' => count($session->files()), 'bytes' => $bytes, 'ranges' => $ranges];
    } else {
        $result = ['version' => $publisher->open('demo')->version()];
    }
} catch (UploadException $error) {
    echo json_encode(['reason' => $error->reason(), 'stage' => $error->stage(), 'pid' => getmypid(),
        'diagnosis' => $error->diagnosis()])."\n";
    exit(10);
} catch (RuntimeException $error) {
    if ($action !== 'publish' || $fault !== 'local-invalid') throw $error;
    echo json_encode(['reason' => 'invalid_local_workflow', 'pid' => getmypid()])."\n";
    exit(10);
}
echo json_encode($result + ['pid' => getmypid(), 'seconds' => (hrtime(true) - $start) / 1e9, 'peak' => memory_get_peak_usage(true)], JSON_THROW_ON_ERROR)."\n";
