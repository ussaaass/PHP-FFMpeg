<?php

declare(strict_types=1);

use Aws\Handler\Guzzle\GuzzleHandler;
use Aws\S3\S3Client;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Handler\Proxy;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;

/** Local test client only. Credentials are supplied by the isolated instance owner. */
function rustfsClient(?Closure $observe = null): S3Client
{
    $access = getenv('RUSTFS_ACCESS_KEY');
    $secret = getenv('RUSTFS_SECRET_KEY');
    if (!preg_match('/\A[a-f0-9]{24}\z/', (string) $access) || !preg_match('/\A[a-f0-9]{48}\z/', (string) $secret)) {
        throw new LogicException('Isolated RustFS credentials required');
    }
    $transport = Proxy::wrapStreaming(new CurlMultiHandler(), new StreamHandler());
    $http = new GuzzleHandler(new Client(['handler' => HandlerStack::create($transport),
        'proxy' => '', 'allow_redirects' => false, 'connect_timeout' => 2, 'timeout' => 60]));
    $port = getenv('F25_LIVE_PORT') ?: '19045';
    if (!in_array($port, ['19045', '19046', '19047'], true)) throw new LogicException('Invalid isolated port');
    return new S3Client(['region' => 'us-east-1', 'version' => 'latest', 'endpoint' => 'http://127.0.0.1:'.$port,
        'use_path_style_endpoint' => true, 'credentials' => ['key' => $access, 'secret' => $secret],
        'retries' => 0, 'request_checksum_calculation' => 'when_required', 'response_checksum_validation' => 'when_required',
        'http_handler' => $observe === null ? $http : static function ($request, array $options) use ($http, $observe) {
            return $observe($request, $options, $http);
        }]);
}

function rustfsRunId(): string
{
    $id = getenv('F25_LIVE_ID');
    if (!preg_match('/\A[a-f0-9]{16}\z/', (string) $id)) {
        throw new LogicException('Isolated RustFS run identity required');
    }
    return $id;
}

function rustfsRecord(array $record): void
{
    echo json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
}

function rustfsResult($result): array
{
    $metadata = $result['@metadata'] ?? [];
    $headers = array_intersect_key($metadata['headers'] ?? [], array_flip(['server', 'etag', 'content-length',
        'content-range', 'x-amz-version-id', 'x-amz-meta-f25-probe', 'x-amz-checksum-sha256', 'x-amz-checksum-type']));
    $parsed = [];
    foreach (['ETag', 'ContentLength', 'ContentRange', 'VersionId', 'ChecksumSHA256', 'ChecksumType', 'Status', 'Parts', 'Metadata'] as $field) {
        if (isset($result[$field])) $parsed[$field] = $result[$field];
    }
    if (isset($result['Body'])) {
        $body = $result['Body'];
        $digest = hash_init('sha256');
        $bytes = 0;
        try {
            while (!$body->eof()) {
                $chunk = $body->read(65536);
                if ($chunk === '' && !$body->eof()) throw new RuntimeException('Empty read before EOF');
                $bytes += strlen($chunk);
                hash_update($digest, $chunk);
            }
        } finally {
            $body->close();
        }
        $parsed['bodyBytes'] = $bytes;
        $parsed['bodySha256'] = hash_final($digest);
    }
    return ['http' => $metadata['statusCode'] ?? null, 'headers' => $headers, 'sdk' => $parsed];
}
