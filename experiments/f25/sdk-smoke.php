<?php

declare(strict_types=1);

use Aws\S3\S3Client;
use FFMpeg\Storage\{ObjectTarget, S3ObjectStorage, StoredPart, UploadException};
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require $argv[1] ?? throw new InvalidArgumentException('Supply the optional SDK Composer autoloader.');

function check(bool $result, string $name): void
{
    if (!$result) {
        throw new RuntimeException($name);
    }
}

$data = 'fixture';
$sha = hash('sha256', $data);
$encoded = base64_encode(hex2bin($sha));
$partXml = '<Part><PartNumber>2</PartNumber><Size>7</Size><ETag>"part-two"</ETag><ChecksumSHA256>'.$encoded.'</ChecksumSHA256></Part>';
$receiptHeaders = ['ETag' => '"opaque-object"', 'Content-Length' => '7', 'x-amz-version-id' => 'fixture-version', 'x-amz-meta-ffmpeg-upload' => 'fixture-marker'];
$queue = [
    ['POST', 'uploads', [], '<InitiateMultipartUploadResult><UploadId>fixture-upload</UploadId></InitiateMultipartUploadResult>'],
    ['PUT', 'partNumber=2', ['x-amz-checksum-sha256' => $encoded, 'Content-Length' => '7'], '', ['ETag' => '"part-two"', 'x-amz-checksum-sha256' => $encoded], 200, $data],
    ['GET', 'max-parts=1000', [], '<ListPartsResult><IsTruncated>true</IsTruncated><NextPartNumberMarker>2</NextPartNumberMarker>'.$partXml.'</ListPartsResult>'],
    ['GET', 'part-number-marker=2', [], '<ListPartsResult><IsTruncated>false</IsTruncated></ListPartsResult>'],
    ['POST', 'uploadId=fixture-upload', ['If-None-Match' => '*'], '<Error><Code>InternalError</Code><Message>fixture-redacted</Message></Error>'],
    ['POST', 'uploadId=fixture-upload', ['If-None-Match' => '*'], '<CompleteMultipartUploadResult><Bucket>test-bucket</Bucket><Key>media/test.bin</Key><ETag>"opaque-object"</ETag></CompleteMultipartUploadResult>'],
    ['PUT', '', ['If-None-Match' => '*', 'x-amz-checksum-sha256' => $encoded, 'x-amz-meta-ffmpeg-upload' => 'fixture-marker'], '', ['ETag' => '"opaque-object"'], 200, $data],
    ['HEAD', '', [], '', $receiptHeaders],
    ['GET', 'versionId=fixture-version', ['If-Match' => '"opaque-object"'], $data, $receiptHeaders],
    ['HEAD', '', [], '', [], 404],
    ['HEAD', '', [], '', [], 403],
];
$count = count($queue);
$handler = static function (RequestInterface $request, array $options) use (&$queue, $encoded): FulfilledPromise {
    check($queue !== [], 'unexpected SDK retry or request');
    $expected = array_shift($queue);
    [$method, $query, $headers, $body] = $expected;
    check($method === $request->getMethod(), 'request method');
    check($request->getUri()->getHost() === 'example.invalid' && $request->getUri()->getPath() === '/test-bucket/media/test.bin', 'request target');
    check($query !== '' ? str_contains($request->getUri()->getQuery(), $query) : $request->getUri()->getQuery() === '', 'request query');
    check(($options['timeout'] ?? null) === 6 && ($options['allow_redirects'] ?? null) === false, 'request bounds');
    foreach ($headers as $name => $value) {
        check($request->getHeaderLine($name) === $value, 'request header '.$name);
    }
    if (isset($expected[6])) {
        check($request->getBody()->getContents() === $expected[6], 'uploaded bytes');
    }
    if ($method === 'POST' && $query === 'uploadId=fixture-upload') {
        $xml = $request->getBody()->getContents();
        check(str_contains($xml, '<PartNumber>2</PartNumber>') && str_contains($xml, $encoded), 'completion list');
    }
    if (str_starts_with($query, 'versionId=')) {
        check(($options['stream'] ?? null) === true, 'streamed read');
    }
    return new FulfilledPromise(new Response($expected[5] ?? 200, ($expected[4] ?? []) + ['Content-Type' => 'application/xml'], $body));
};
$config = ['version' => 'latest', 'region' => 'us-east-1', 'endpoint' => 'https://example.invalid',
    'use_path_style_endpoint' => true, 'retries' => 0, 'credentials' => false, 'http_handler' => $handler];
$storage = new S3ObjectStorage(new S3Client($config), 'fixture', true, 6);
$target = new ObjectTarget('test-bucket', 'media/test.bin');
$id = $storage->initiate($target, 'fixture-marker');
check($id === 'fixture-upload', 'upload ID');
$stream = tmpfile();
fwrite($stream, $data);
rewind($stream);
check($storage->uploadPart($target, $id, 2, $stream, strlen($data), $sha) === '"part-two"', 'upload acknowledgement');
$page = $storage->listParts($target, $id, null);
check($page->next() === 2 && $page->parts()[0]->sha256() === $sha, 'parsed paginated checksum');
check($storage->listParts($target, $id, 2)->next() === null, 'final page');
$parts = [new StoredPart(2, 7, '"part-two"', $sha)];
try {
    $storage->complete($target, $id, $parts);
    throw new RuntimeException('embedded HTTP 200 error was accepted');
} catch (UploadException $error) {
    check(in_array($error->reason(), ['transport_error', 'invalid_response'], true)
        && !str_contains($error->getMessage(), 'fixture-redacted'), 'embedded error classification: '.$error->reason());
}
$storage->complete($target, $id, $parts);
rewind($stream);
$storage->put($target, $stream, strlen($data), $sha, 'fixture-marker');
fclose($stream);
$head = $storage->head($target);
check($head !== null && $head->bytes() === 7, 'head receipt');
$read = '';
$storage->read($target, $head, static function (string $chunk) use (&$read): void { $read .= $chunk; });
check($read === $data, 'readback bytes');
check($storage->head($target) === null, 'not found');
try {
    $storage->head($target);
    throw new RuntimeException('permission error was treated as not found');
} catch (UploadException $error) {
    check($error->reason() === 'permission' && !$error->retryable(), 'permission categorization');
}
try {
    new S3ObjectStorage(new S3Client(array_replace($config, ['retries' => 2])), 'fixture', true, 6);
    throw new RuntimeException('nested retry configuration was accepted');
} catch (UploadException $error) {
    check($error->reason() === 'unsupported_s3_configuration', 'SDK retry guard');
}
check($queue === [], 'request script not exhausted');
echo json_encode(['httpRequests' => $count, 'sdk' => S3Client::class, 'fixtureSha256' => $sha]), PHP_EOL;
