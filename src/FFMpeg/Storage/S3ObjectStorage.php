<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/** Optional bridge for general-purpose S3 buckets. The caller owns credentials and client configuration. */
final class S3ObjectStorage implements ObjectStorageCommitReceipts, ConditionalObjectStorage, AbortableObjectStorage, MultipartStorageCapabilities
{
    private S3Client $client;
    private string $identity;

    public function __construct(object $client, string $scope, bool $conditionalWrites, private int $requestTimeout = 120,
        private bool $stableRanges = false, private bool $conditionalPublication = false, private bool $strictMultipart = true)
    {
        if (!class_exists(S3Client::class)) {
            throw new UploadException('missing_aws_sdk', 'configuration');
        }
        if (!$client instanceof S3Client || !$conditionalWrites || !extension_loaded('curl')
            || !preg_match('/\A[A-Za-z0-9._-]{1,128}\z/', $scope) || $requestTimeout < 1 || $requestTimeout > 3600) {
            throw new UploadException('unsupported_s3_configuration', 'configuration');
        }
        $handlers = $client->getHandlerList();
        $api = $client->getApi();
        if (!method_exists($handlers, 'hasMiddleware') || $handlers->hasMiddleware('retry')
            || !$api->getOperation('CompleteMultipartUpload')->getInput()->hasMember('IfNoneMatch')
            || !$api->getOperation('PutObject')->getInput()->hasMember('IfNoneMatch')
            || !$api->getOperation('UploadPart')->getOutput()->hasMember('ChecksumSHA256')) {
            throw new UploadException('unsupported_s3_configuration', 'configuration');
        }
        $endpoint = $client->getEndpoint();
        if (!in_array($endpoint->getScheme(), ['https', 'http'], true) || $endpoint->getHost() === ''
            || $endpoint->getUserInfo() !== '' || $endpoint->getQuery() !== '' || $endpoint->getFragment() !== '') {
            throw new UploadException('invalid_endpoint', 'configuration');
        }
        $this->client = $client;
        $this->identity = 's3:'.hash('sha256', serialize([$scope, (string) $endpoint, $client->getRegion(),
            $client->getConfig('use_path_style_endpoint'), $client->getConfig('use_accelerate_endpoint'),
            $client->getConfig('use_dual_stack_endpoint'), $client->getConfig('use_fips_endpoint')]));
    }

    public function identity(): string { return $this->identity; }

    public function supportsMultipart(): bool { return $this->strictMultipart; }

    public function initiate(ObjectTarget $target, string $marker): string
    {
        $this->requireMultipart();
        $result = $this->call('CreateMultipartUpload', $target, ['Metadata' => ['ffmpeg-upload' => $marker],
            'ChecksumAlgorithm' => 'SHA256']);
        if (!UploadCheckpoint::validUploadId($result['UploadId'])) {
            throw new UploadException('invalid_response', 'initiate');
        }
        return $result['UploadId'];
    }

    public function uploadPart(ObjectTarget $target, string $uploadId, int $number, $body, int $bytes, string $sha256): string
    {
        $this->requireMultipart();
        $sum = self::encodeDigest($sha256);
        $result = $this->send('UploadPart', $target, $body, $bytes, ['UploadId' => $uploadId, 'PartNumber' => $number,
            'ChecksumSHA256' => $sum]);
        if ($result['ChecksumSHA256'] !== $sum || !is_string($result['ETag']) || !StoredPart::validTag($result['ETag'])) {
            throw new UploadException('invalid_response', 'part');
        }
        return $result['ETag'];
    }

    public function listParts(ObjectTarget $target, string $uploadId, ?int $after): PartPage
    {
        $args = ['UploadId' => $uploadId, 'MaxParts' => 1000];
        if ($after !== null) {
            $args['PartNumberMarker'] = (string) $after;
        }
        $result = $this->call('ListParts', $target, $args);
        if (!is_bool($result['IsTruncated']) || !is_array($result['Parts'] ?? [])) {
            throw new UploadException('invalid_response', 'list');
        }
        $parts = [];
        foreach ($result['Parts'] ?? [] as $row) {
            if (!is_array($row) || !is_int($row['PartNumber'] ?? null) || !is_string($row['ETag'] ?? null)) {
                throw new UploadException('invalid_response', 'list');
            }
            $digest = null;
            if (isset($row['ChecksumSHA256'])) {
                $value = $row['ChecksumSHA256'];
                $raw = is_string($value) ? base64_decode($value, true) : false;
                if ($raw === false || strlen($raw) !== 32 || base64_encode($raw) !== $value) {
                    throw new UploadException('invalid_response', 'list');
                }
                $digest = bin2hex($raw);
            }
            $parts[] = new StoredPart($row['PartNumber'], self::byteCount($row['Size'] ?? null, 'list'), $row['ETag'], $digest);
        }
        $next = $result['NextPartNumberMarker'];
        if ($result['IsTruncated'] && !((is_string($next) || is_int($next)) && preg_match('/\A[1-9][0-9]{0,4}\z/', (string) $next))) {
            throw new UploadException('invalid_response', 'pagination');
        }
        return new PartPage($parts, $result['IsTruncated'] ? (int) $next : null);
    }

    public function complete(ObjectTarget $target, string $uploadId, array $parts): void
    {
        $this->completeWithReceipt($target, $uploadId, $parts);
    }

    public function completeWithReceipt(ObjectTarget $target, string $uploadId, array $parts): CommitReceipt
    {
        $this->requireMultipart();
        $manifest = [];
        foreach ($parts as $part) {
            $manifest[] = ['PartNumber' => $part->number(), 'ETag' => $part->etag(),
                'ChecksumSHA256' => self::encodeDigest($part->sha256())];
        }
        $result = $this->call('CompleteMultipartUpload', $target, ['UploadId' => $uploadId, 'IfNoneMatch' => '*',
            'MultipartUpload' => ['Parts' => $manifest]]);
        $version = $this->version($result, 'commit');
        if (!is_string($result['ETag']) || !StoredPart::validTag($result['ETag'])
            || $result['Bucket'] !== $target->bucket() || $result['Key'] !== $target->key()) {
            throw new UploadException($version === null ? 'invalid_response' : 'invalid_commit_identity', 'complete');
        }
        return new CommitReceipt($result['ETag'], $version);
    }

    private function requireMultipart(): void
    {
        if (!$this->strictMultipart) {
            throw new UploadException('unsupported_multipart', 'configuration');
        }
    }

    public function put(ObjectTarget $target, $body, int $bytes, string $sha256, string $marker): void
    {
        $this->putWithReceipt($target, $body, $bytes, $sha256, $marker);
    }

    public function putWithReceipt(ObjectTarget $target, $body, int $bytes, string $sha256, string $marker): CommitReceipt
    {
        $result = $this->send('PutObject', $target, $body, $bytes, ['IfNoneMatch' => '*',
            'Metadata' => ['ffmpeg-upload' => $marker], 'ChecksumSHA256' => self::encodeDigest($sha256)]);
        $version = $this->version($result, 'commit');
        if (!is_string($result['ETag']) || !StoredPart::validTag($result['ETag'])) {
            throw new UploadException($version === null ? 'invalid_response' : 'invalid_commit_identity', 'put');
        }
        return new CommitReceipt($result['ETag'], $version);
    }

    public function abortMultipart(ObjectTarget $target, string $uploadId): void
    {
        if (!UploadCheckpoint::validUploadId($uploadId)) throw new UploadException('invalid_upload_id', 'abort');
        $this->call('AbortMultipartUpload', $target, ['UploadId' => $uploadId], false, 204);
    }

    public function supportsPublication(): bool
    {
        return $this->stableRanges && $this->conditionalPublication
            && $this->client->getApi()->getOperation('PutObject')->getInput()->hasMember('IfMatch');
    }

    public function putPointer(ObjectTarget $target, string $content, string $commit, ?ObjectReceipt $previous): void
    {
        if (!$this->supportsPublication() || strlen($content) > AssetPublisher::MAX_POINTER_BYTES
            || !preg_match('/\A[a-f0-9]{64}\z/', $commit)) {
            throw new UploadException('unsupported_publication', 'publish');
        }
        $condition = $previous === null ? ['IfNoneMatch' => '*'] : ['IfMatch' => $previous->etag()];
        $this->call('PutObject', $target, $condition + ['Body' => $content, 'ContentLength' => strlen($content),
            'ContentType' => 'application/json', 'Metadata' => ['ffmpeg-upload' => $commit],
            'ChecksumSHA256' => self::encodeDigest(hash('sha256', $content))]);
    }

    public function head(ObjectTarget $target): ?ObjectReceipt
    {
        try {
            return $this->receipt($this->call('HeadObject', $target));
        } catch (UploadException $error) {
            if ($error->reason() === 'missing_object') {
                return null;
            }
            throw $error;
        }
    }

    public function read(ObjectTarget $target, ObjectReceipt $expected, \Closure $consume): ObjectReceipt
    {
        $start = hrtime(true);
        $args = ['IfMatch' => $expected->etag()];
        if ($expected->version() !== null && $expected->version() !== 'null') {
            $args['VersionId'] = $expected->version();
        }
        $result = $this->call('GetObject', $target, $args, true);
        $body = $result['Body'];
        if (!$body instanceof StreamInterface) {
            throw new UploadException('invalid_response', 'verify');
        }
        try {
            if (isset($result['ContentRange']) || array_key_exists('content-range', $result['@metadata']['headers'] ?? [])) {
                throw new UploadException('invalid_response', 'verify');
            }
            $actual = $this->receipt($result);
            if (!$expected->matches($actual)) {
                throw new UploadException('conflict', 'verify');
            }
            while (!$body->eof()) {
                if (hrtime(true) - $start >= $this->requestTimeout * 1e9) {
                    throw new UploadException('transport_timeout', 'verify', true);
                }
                try {
                    $chunk = $body->read(65536);
                } catch (\RuntimeException $error) {
                    throw new UploadException('transport_error', 'verify', true);
                }
                if ($chunk === '' && !$body->eof()) {
                    throw new UploadException('transport_error', 'verify', true);
                }
                $consume($chunk);
            }
            if (hrtime(true) - $start >= $this->requestTimeout * 1e9) {
                throw new UploadException('transport_timeout', 'verify', true);
            }
            return $actual;
        } finally {
            $body->close();
        }
    }

    public function readRange(ObjectTarget $target, ObjectReceipt $expected, ObjectRange $range, \Closure $consume): void
    {
        if (!$this->stableRanges) {
            throw new UploadException('unsupported_range', 'range');
        }
        if ($range->end() >= $expected->bytes()) {
            throw new UploadException('range_bounds', 'range');
        }
        $start = hrtime(true);
        $args = ['Range' => $range->header(), 'IfMatch' => $expected->etag()];
        if ($expected->version() !== null && $expected->version() !== 'null') {
            $args['VersionId'] = $expected->version();
        }
        $result = $this->call('GetObject', $target, $args, true, 206);
        $body = $result['Body'];
        if (!$body instanceof StreamInterface) {
            throw new UploadException('invalid_response', 'range');
        }
        try {
            $headers = $result['@metadata']['headers'] ?? [];
            $contentRange = 'bytes '.$range->offset().'-'.$range->end().'/'.$expected->bytes();
            if (($headers['content-range'] ?? null) !== $contentRange
                || ($headers['content-length'] ?? null) !== (string) $range->length()
                || (array_key_exists('content-encoding', $headers) && $headers['content-encoding'] !== 'identity')
                || str_starts_with(strtolower(ltrim($headers['content-type'] ?? '')), 'multipart/')
                || ($headers['etag'] ?? null) !== $result['ETag']
                || (array_key_exists('x-amz-version-id', $headers) && $expected->version() === null)
                || ($headers['x-amz-meta-ffmpeg-upload'] ?? null) !== $expected->marker()) {
                throw new UploadException('invalid_response', 'range');
            }
            $actual = $this->receipt($result);
            if ($actual->etag() !== $expected->etag() || $actual->version() !== $expected->version()
                || $actual->marker() !== $expected->marker()) {
                throw new UploadException('conflict', 'range');
            }
            $remaining = $range->length();
            while (!$body->eof()) {
                $this->checkRangeTimeout($start);
                try {
                    $chunk = $body->read($remaining > 0 ? min(65536, $remaining) : 1);
                } catch (\RuntimeException $error) {
                    throw new UploadException('transport_error', 'range', true);
                }
                $this->checkRangeTimeout($start);
                if ($chunk === '' && !$body->eof()) {
                    throw new UploadException('transport_error', 'range', true);
                }
                $remaining -= strlen($chunk);
                if ($chunk !== '') {
                    $consume($chunk);
                }
                if ($remaining < 0) {
                    throw new UploadException('range_overrun', 'range');
                }
            }
            if ($remaining !== 0) {
                throw new UploadException('short_read', 'range', true);
            }
        } finally {
            $body->close();
        }
    }

    private function checkRangeTimeout(int $start): void
    {
        if (hrtime(true) - $start >= $this->requestTimeout * 1e9) {
            throw new UploadException('transport_timeout', 'range', true);
        }
    }

    private function receipt(\ArrayAccess $result): ObjectReceipt
    {
        // The SDK omits empty headers and casts Content-Length before exposing it in the result.
        $headers = $result['@metadata']['headers'] ?? [];
        $marker = $result['Metadata']['ffmpeg-upload'] ?? null;
        $rawLength = $headers['content-length'] ?? '';
        if (!preg_match('/\A[0-9]+\z/', $rawLength)) {
            throw new UploadException('invalid_response', 'verify');
        }
        $length = self::byteCount(ltrim($rawLength, '0') ?: '0', 'verify');
        if (!is_string($result['ETag'])
            || $length !== self::byteCount($result['ContentLength'], 'verify')
            || ($marker !== null && !is_string($marker))) {
            throw new UploadException('invalid_response', 'verify');
        }
        return new ObjectReceipt($length, $result['ETag'], $this->version($result, 'verify'), $marker);
    }

    private function version(\ArrayAccess $result, string $stage): ?string
    {
        $headers = $result['@metadata']['headers'] ?? [];
        $version = $result['VersionId'];
        if ((array_key_exists('x-amz-version-id', $headers) && $headers['x-amz-version-id'] !== $version)
            || ($version !== null && !is_string($version))) {
            throw new UploadException($stage === 'commit' ? 'invalid_commit_identity' : 'invalid_response', $stage);
        }
        return $version;
    }

    private static function byteCount($value, string $stage): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        // AWS models some 64-bit XML counts as decimal strings.
        if (is_string($value) && strlen($value) <= strlen((string) PHP_INT_MAX) && (string) (int) $value === $value
            && (int) $value >= 0) {
            return (int) $value;
        }
        throw new UploadException('invalid_response', $stage);
    }

    /** @param resource $body */
    private function send(string $operation, ObjectTarget $target, $body, int $bytes, array $args): \ArrayAccess
    {
        $stream = Utils::streamFor($body);
        try {
            return $this->call($operation, $target, $args + ['Body' => $stream, 'ContentLength' => $bytes]);
        } finally {
            $stream->detach();
        }
    }

    private function call(string $operation, ObjectTarget $target, array $args = [], bool $stream = false,
        int $expectedStatus = 200): \ArrayAccess
    {
        $http = ['connect_timeout' => min(10, $this->requestTimeout), 'timeout' => $this->requestTimeout,
            'read_timeout' => min(5, $this->requestTimeout), 'stream' => $stream, 'decode_content' => false,
            'allow_redirects' => false, 'debug' => false];
        $checkedHeaders = false;
        if ($expectedStatus === 206) {
            // WrappedHttpHandler retains only the first value. Inspect PSR headers before parsing.
            $http['on_headers'] = static function ($response) use (&$checkedHeaders): void {
                foreach (['Content-Length', 'Content-Range', 'ETag', 'Content-Encoding', 'Content-Type',
                    'x-amz-version-id', 'x-amz-meta-ffmpeg-upload'] as $name) {
                    if (count($response->getHeader($name)) > 1) {
                        return;
                    }
                }
                $checkedHeaders = true;
            };
        }
        try {
            if ($this->client->getHandlerList()->hasMiddleware('retry')) {
                throw new UploadException('unsupported_s3_configuration', 'configuration');
            }
            $result = $this->client->execute($this->client->getCommand($operation, $args + [
                'Bucket' => $target->bucket(), 'Key' => $target->key(), '@http' => $http]));
            $status = $result['@metadata']['statusCode'] ?? null;
            if ($status !== $expectedStatus || ($expectedStatus === 206 && !$checkedHeaders)) {
                if ($stream && $result['Body'] instanceof StreamInterface) {
                    $result['Body']->close();
                }
                if ($stream && $status >= 200 && $status < 300) {
                    throw new UploadException('invalid_response', $expectedStatus === 206 ? 'range' : 'verify');
                }
                throw $this->failure($operation, is_int($status) ? $status : null);
            }
            return $result;
        } catch (AwsException $error) {
            // The SDK can reject an already-open 200 response when the transport breaks mid-body.
            if ($stream) {
                $error->getResponse()?->getBody()->close();
                if ($error->getStatusCode() === $expectedStatus) {
                    throw new UploadException('transport_error', $expectedStatus === 206 ? 'range' : 'verify', true);
                }
            }
            throw $this->failure($operation, $error->getStatusCode(), $error->getAwsErrorCode(), $error->isConnectionError());
        } catch (UploadException $error) {
            throw $error;
        } catch (\Exception $error) {
            throw new UploadException('transport_error', $operation, true);
        }
    }

    private function failure(string $operation, ?int $status, ?string $code = null, bool $connection = false): UploadException
    {
        if ($code === 'NoSuchUpload') {
            return new UploadException('missing_upload', $operation);
        }
        if ($status === 412 || $status === 409 || ($operation === 'GetObject' && $status === 404)) {
            return new UploadException('conflict', $operation);
        }
        if ($operation === 'HeadObject' && $status === 404 && $code !== 'NoSuchBucket') {
            return new UploadException('missing_object', $operation);
        }
        if ($connection || $status === 408 || $status === 429 || ($status >= 500 && $status <= 599)
            || in_array($code, ['SlowDown', 'RequestTimeout', 'InternalError', 'ServiceUnavailable', 'Throttling'], true)) {
            return new UploadException('transport_error', $operation, true);
        }
        if (in_array($status, [401, 403], true)) {
            return new UploadException('permission', $operation);
        }
        return new UploadException($status === null || $status === 200 ? 'invalid_response' : 'service_rejected', $operation);
    }

    private static function encodeDigest(string $digest): string
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $digest)) {
            throw new UploadException('invalid_checksum', 'configuration');
        }
        return base64_encode(hex2bin($digest));
    }
}
