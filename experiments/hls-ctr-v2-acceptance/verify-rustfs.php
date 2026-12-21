<?php

declare(strict_types=1);

use Aws\S3\MultipartUploader;
use Aws\S3\S3Client;

if (getenv('V2_LARGE') !== '1' || !preg_match('~^http://127\.0\.0\.1:[0-9]+$~D', $argv[3] ?? '')) {
    throw new InvalidArgumentException('Run verify-rustfs.sh');
}
require $argv[1];
$file = $argv[2];
$size = filesize($file);
$gib = 1024 ** 3;
if ($size <= 4 * $gib) throw new InvalidArgumentException('Expected a file larger than 4 GiB');
$client = new S3Client(['version' => 'latest', 'region' => 'us-east-1', 'endpoint' => $argv[3],
    'use_path_style_endpoint' => true, 'credentials' => ['key' => getenv('RUSTFS_ACCESS_KEY'), 'secret' => getenv('RUSTFS_SECRET_KEY')]]);
$bucket = ['Bucket' => 'v2-test-' . bin2hex(random_bytes(6))];
$client->createBucket($bucket);
$source = $bucket + ['Key' => 'stream.m4s'];
$large = $bucket + ['Key' => 'boundaries.bin'];
$start = microtime(true);
(new MultipartUploader($client, $file, ['bucket' => $bucket['Bucket'], 'key' => $source['Key'],
    'part_size' => 64 * 1024 ** 2, 'concurrency' => 3]))->upload();
$head = $client->headObject($source);
if ($head['ContentLength'] !== $size) throw new RuntimeException('Multipart size mismatch');
$fp = fopen($file, 'rb');
$read = static function (int $offset, int $length) use ($fp): string {
    if (fseek($fp, $offset) !== 0) throw new RuntimeException('Seek failed');
    $bytes = fread($fp, $length);
    if (strlen($bytes) !== $length) throw new RuntimeException('Short read');
    return $bytes;
};
$verify = static function (array $object, int $offset, string $expected, int $total) use ($client): void {
    $end = $offset + strlen($expected) - 1;
    $result = $client->getObject($object + ['Range' => "bytes=$offset-$end"]);
    if ($result['@metadata']['statusCode'] !== 206 || $result['ContentRange'] !== "bytes $offset-$end/$total" || (string) $result['Body'] !== $expected) {
        throw new RuntimeException("Range mismatch at $offset");
    }
};
for ($i = 0; $i < 64; ++$i) {
    $offset = random_int(0, $size - 65536);
    $verify($source, $offset, $read($offset, 65536), $size);
}
try {
    $client->getObject($source + ['Range' => "bytes=$size-"]);
    throw new RuntimeException('Expected HTTP 416');
} catch (Aws\S3\Exception\S3Exception $error) {
    if ($error->getStatusCode() !== 416) throw $error;
}
$upload = $client->createMultipartUpload($large)['UploadId'];
$parts = [];
// Distinct, non-periodic source windows make offset wraparound observable.
$offsets = [];
for ($part = 1; $part <= 33; ++$part) {
    $offset = $offsets[$part] = random_int(0, $size - $gib);
    $copy = $client->uploadPartCopy($large + ['UploadId' => $upload, 'PartNumber' => $part,
        'CopySource' => $bucket['Bucket'] . '/' . $source['Key'], 'CopySourceRange' => 'bytes=' . $offset . '-' . ($offset + $gib - 1)]);
    $parts[] = ['PartNumber' => $part, 'ETag' => $copy['CopyPartResult']['ETag']];
}
$client->completeMultipartUpload($large + ['UploadId' => $upload, 'MultipartUpload' => ['Parts' => $parts]]);
foreach ([2, 4, 8, 16, 32] as $boundary) {
    $expected = $read($offsets[$boundary] + $gib - 32768, 32768) . $read($offsets[$boundary + 1], 32768);
    $verify($large, $boundary * $gib - 32768, $expected, 33 * $gib);
}
fclose($fp);
echo json_encode(['sourceBytes' => $size, 'randomRanges' => 64, 'boundariesGiB' => [2, 4, 8, 16, 32],
    'elapsedSeconds' => round(microtime(true) - $start, 2)], JSON_THROW_ON_ERROR), PHP_EOL;
