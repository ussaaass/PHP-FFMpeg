<?php

declare(strict_types=1);

use Aws\S3\S3Client;
use FFMpeg\Storage\{ObjectRange, ObjectReader, ObjectReceipt, ObjectTarget, S3ObjectStorage, TransferControl, UploadException};
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\{FnStream, Response, Utils};

require dirname(__DIR__, 2).'/vendor/autoload.php';
require $argv[1];

function ensure(bool $ok, string $case): void
{
    if (!$ok) throw new RuntimeException($case);
}

$data = str_repeat(implode('', array_map('chr', range(0, 255))), 40960).'abcdefghijklmnopq';
$total = strlen($data);
$requests = 0;
$handler = function ($request, $options) use (&$requests, &$responses, &$range, &$version): FulfilledPromise {
    ++$requests;
    ensure($request->getHeaderLine('Range') === $range->header() && $request->getHeaderLine('If-Match') === '"tag"', 'conditions');
    parse_str($request->getUri()->getQuery(), $query);
    ensure(($query['versionId'] ?? null) === ($version === 'null' ? null : $version), 'version');
    ensure($options['stream'] && !$options['decode_content'] && !$options['allow_redirects'], 'http');
    $response = array_shift($responses);
    ensure($response instanceof Response, 'unexpected extra request');
    ($options['on_headers'])($response);
    return new FulfilledPromise($response);
};
$client = new S3Client(['version' => 'latest', 'region' => 'us-east-1', 'endpoint' => 'https://example.invalid',
    'use_path_style_endpoint' => true, 'retries' => 0, 'credentials' => false, 'http_handler' => $handler]);
$reader = new ObjectReader(new S3ObjectStorage($client, 'fixture', true, 6, true), 16777216, 1);
$target = new ObjectTarget('test-bucket', 'file');
$cases = 0;
$closed = 0;
$run = function (int $offset, int $length, array $faults, bool $success, ?string $id = '1', ?TransferControl $control = null) use (
    &$cases, &$range, &$responses, &$version, &$closed, $target, $reader, $data, $total): void {
    ++$cases;
    $range = new ObjectRange($offset, $length);
    $version = $id;
    $expected = substr($data, $offset, $length);
    $responses = [];
    foreach ($faults as $fault) {
        $headers = ['Content-Range' => 'bytes '.$offset.'-'.$range->end().'/'.$total, 'Content-Length' => (string) $length,
            'ETag' => '"tag"', 'x-amz-meta-ffmpeg-upload' => 'task'];
        if ($id !== null) $headers['x-amz-version-id'] = $id;
        $body = $expected;
        if ($fault === 'short') $body = substr($body, 0, -1);
        if ($fault === 'long') $body .= '!';
        if (is_array($fault)) $headers = array_filter($fault + $headers, static fn ($v) => $v !== null);
        if (in_array($fault, ['stall', 'disconnect', 'delay'], true)) {
            $stream = Utils::streamFor($body);
            $reads = 0;
            $body = FnStream::decorate($stream, [
                'read' => static function ($length) use ($stream, $fault, &$reads) {
                    if ($fault === 'delay') usleep(30000);
                    if ($fault === 'stall') return '';
                    if (++$reads > 1 && $fault === 'disconnect') throw new RuntimeException('fixture interruption');
                    return $stream->read(min(1, $length));
                },
                'close' => static function () use ($stream, &$closed): void { ++$closed; $stream->close(); },
            ]);
        }
        $responses[] = new Response(is_int($fault) ? $fault : 206, $headers, $body);
    }
    $out = '';
    try {
        $metrics = $reader->read($target, new ObjectReceipt($total, '"tag"', $id, 'task'), $range,
            static function ($chunk) use (&$out) { $out .= $chunk; }, $control);
        ensure($success && $metrics['complete'] && $out === $expected, 'unexpected delivery '.$cases);
    } catch (UploadException $error) {
        ensure(!$success && $out === '', 'unexpected rejection '.$cases.' '.$error->reason());
    }
    ensure(!$responses, 'request count '.$cases);
};
foreach ([[0,1], [$total-1,1], [345,1], [0,$total], [5242879,2], [5242879,5242882], [5242813,131], [$total-17,17]] as [$offset,$length]) {
    $run($offset, $length, ['ok'], true);
}
foreach ([null,'null','0','00','1','01','1.0','1e2'] as $id) $run(1, 3, ['ok'], true, $id);
foreach ([200,204,302,416,412,403,'long',['Content-Range'=>null],['Content-Range'=>'bytes 0-3/'.$total],
    ['Content-Range'=>'bytes 1-4/'.$total],['Content-Range'=>'bytes 1-3/12'],['Content-Length'=>'4'],
    ['Content-Length'=>['3','3']],['Content-Range'=>['bytes 1-3/'.$total,'bytes 1-3/'.$total]],
    ['x-amz-version-id'=>'01'],['x-amz-version-id'=>'2'],['ETag'=>'"other"'],['Content-Encoding'=>'gzip'],
    ['Content-Type'=>'multipart/byteranges'],['x-amz-meta-ffmpeg-upload'=>'other'],
    ['Content-Length'=>null], ['Content-Length'=>'03'], ['Content-Length'=>'3.0'], ['ETag'=>null],
    ['ETag'=>['"tag"','"tag"']], ['x-amz-version-id'=>null], ['x-amz-version-id'=>['1','1']],
    ['x-amz-meta-ffmpeg-upload'=>null], ['x-amz-meta-ffmpeg-upload'=>['task','task']],
    ['Content-Encoding'=>['identity','identity']], ['Content-Range'=>'bytes 1-3/*'], 401, 404] as $fault) {
    $run(1, 3, [$fault], false);
}
$run(1, 3, [['x-amz-version-id'=>'null']], false, null);
$run(1, 3, [['x-amz-version-id'=>null]], false, 'null');
$run(1, 3, [['Content-Encoding'=>'identity']], true);
$run(1, 3, ['short','short'], false);
$run(1, 3, [500,500], false);
$run(1, 3, ['short',['x-amz-version-id'=>'01']], false);
foreach (['short',429,503] as $fault) $run(1, 3, [$fault,'ok'], true);
foreach (['stall', 'disconnect'] as $fault) $run(1, 3, [$fault, 'ok'], true);
$run(1, 3, ['delay'], false, '1', new TransferControl(seconds: 0.02));
ensure($closed === 3, 'faulted streams closed');
echo json_encode(compact('cases', 'requests', 'closed')).PHP_EOL;
