<?php

declare(strict_types=1);

use Aws\Exception\AwsException;

require $argv[1];
require __DIR__.'/rustfs-client.php';

if (($argv[2] ?? null) === 'replace') {
    $target = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
    if ($target['Bucket'] !== 'f25-'.rustfsRunId() || !str_starts_with($target['Key'], 'probe-')) exit(2);
    $body = str_repeat('Z', 5242880);
    $part = rustfsClient()->uploadPart($target + ['Body' => $body, 'PartNumber' => 1,
        'ChecksumSHA256' => base64_encode(hash('sha256', $body, true))]);
    rustfsRecord(['pid' => getmypid()] + rustfsResult($part));
    exit;
}

// Rebuild XML from an allowlist; no locations, owners, upload IDs, free-form messages or raw URLs.
function multipartXml($body): ?string
{
    if (!$body->isSeekable() || ($body->getSize() ?? PHP_INT_MAX) > 2097152) return null;
    $offset = $body->tell();
    $body->rewind();
    $xml = simplexml_load_string($body->read(2097153), SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $body->seek($offset);
    if ($xml === false) return null;
    $root = $xml->getName();
    if (!in_array($root, ['InitiateMultipartUploadResult', 'ListPartsResult', 'CompleteMultipartUpload', 'CompleteMultipartUploadResult', 'Error'], true)) return null;
    $safe = new SimpleXMLElement('<'.$root.'/>');
    $fields = ['ChecksumAlgorithm', 'ChecksumType', 'ChecksumSHA256', 'PartNumberMarker', 'NextPartNumberMarker',
        'MaxParts', 'IsTruncated', 'Code', 'ETag', 'PartNumber', 'Size', 'LastModified'];
    foreach ($xml->children() as $child) {
        if ($child->getName() === 'Part') {
            $part = $safe->addChild('Part');
            foreach ($child->children() as $field) {
                if (in_array($field->getName(), $fields, true)) $part->addChild($field->getName(), htmlspecialchars((string) $field, ENT_XML1));
            }
        } elseif (in_array($child->getName(), $fields, true)) {
            $safe->addChild($child->getName(), htmlspecialchars((string) $child, ENT_XML1));
        }
    }
    return trim($safe->asXML());
}

$id = rustfsRunId();
$case = '';
$step = '';
$observe = static function ($request, array $options, $http) use (&$case, &$step) {
    $fields = [];
    foreach (['If-None-Match', 'x-amz-checksum-algorithm', 'x-amz-checksum-type', 'x-amz-checksum-sha256'] as $header) {
        if ($request->hasHeader($header)) $fields[$header] = $request->getHeaderLine($header);
    }
    $data = ['case' => $case, 'step' => $step, 'method' => $request->getMethod(), 'requestHeaders' => $fields,
        'requestXml' => str_starts_with($step, 'complete') ? multipartXml($request->getBody()) : null];
    return $http($request, $options)->then(static function ($response) use ($data) {
        $headers = [];
        foreach (['ETag', 'x-amz-version-id', 'x-amz-checksum-sha256', 'x-amz-checksum-type'] as $header) {
            if ($response->hasHeader($header)) $headers[$header] = $response->getHeaderLine($header);
        }
        rustfsRecord($data + ['http' => $response->getStatusCode(), 'responseHeaders' => $headers,
            'responseXml' => str_starts_with($data['step'], 'get') ? null : multipartXml($response->getBody())]);
        return $response;
    }, static function ($reason) use ($data) {
        $response = $reason['response'] ?? null;
        if ($response !== null) rustfsRecord($data + ['http' => $response->getStatusCode(), 'responseXml' => multipartXml($response->getBody())]);
        return new GuzzleHttp\Promise\RejectedPromise($reason);
    });
};
$client = rustfsClient($observe);
$send = static function (string $label, string $op, array $args) use (&$case, &$step, &$client): array {
    $step = $label;
    try {
        $result = $client->execute($client->getCommand($op, $args));
        $report = rustfsResult($result);
        foreach (['ChecksumAlgorithm', 'IsTruncated', 'NextPartNumberMarker'] as $name) {
            if (isset($result[$name])) $report['sdk'][$name] = $result[$name];
        }
        rustfsRecord(['case' => $case, 'step' => $step, 'sdkResult' => $report]);
        return ['ok' => true, 'upload' => $result['UploadId'] ?? null] + $report['sdk'];
    } catch (AwsException $error) {
        rustfsRecord(['case' => $case, 'step' => $step, 'sdkError' => $error->getAwsErrorCode(), 'http' => $error->getStatusCode()]);
        return ['ok' => false, 'status' => $error->getStatusCode(), 'code' => $error->getAwsErrorCode()];
    }
};
$require = static function (array $result): array {
    if (!$result['ok']) throw new LogicException('Probe prerequisite failed');
    return $result;
};
$plain = ['Bucket' => 'f25-'.$id];
$versioned = ['Bucket' => 'f25-'.$id.'-versions'];
// The server capability script leaves this disposable bucket suspended.
$case = 'versioning';
$require($send('enable', 'PutBucketVersioning', $versioned + ['VersioningConfiguration' => ['Status' => 'Enabled']]));
$body = [1 => str_repeat('A', 5242880), 2 => str_repeat('B', 5242880), 3 => str_repeat('C', 17)];
$digest = static fn (string $data): string => base64_encode(hash('sha256', $data, true));
$part = static function (array $owned, int $number, string $bytes, string $label, ?string $sum = null) use ($send, $digest): array {
    $checksum = $sum ?? $digest($bytes);
    $result = $send($label, 'UploadPart', $owned + ['PartNumber' => $number, 'Body' => $bytes, 'ChecksumSHA256' => $checksum]);
    return $result + ['PartNumber' => $number];
};
$complete = static function (array $owned, array $parts, string $label = 'complete') use ($send): array {
    $manifest = array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['PartNumber', 'ETag', 'ChecksumSHA256'])), $parts);
    return $send($label, 'CompleteMultipartUpload', $owned + ['IfNoneMatch' => '*', 'MultipartUpload' => ['Parts' => array_values($manifest)]]);
};

foreach (['implicit-type' => ['ChecksumAlgorithm' => 'SHA256'], 'explicit-type' => ['ChecksumAlgorithm' => 'SHA256', 'ChecksumType' => 'COMPOSITE'],
    'no-create-algorithm' => [], 'full-type' => ['ChecksumAlgorithm' => 'SHA256', 'ChecksumType' => 'FULL_OBJECT']] as $label => $config) {
    foreach (['plain' => $plain, 'versioned' => $versioned] as $bucketName => $bucket) {
        $case = $label.'-'.$bucketName;
        $target = $bucket + ['Key' => 'probe-'.$case];
        $create = $send('create', 'CreateMultipartUpload', $target + $config);
        if (!$create['ok']) continue;
        $owned = $target + ['UploadId' => $create['upload']];
        $part($owned, 1, $body[1], 'upload-wrong', $digest('wrong'));
        $require($part($owned, 1, $body[1], 'upload-1'));
        $require($part($owned, 2, $body[3], 'upload-2'));
        $require($send('list', 'ListParts', $owned));
        $page = $require($send('list-page-1', 'ListParts', $owned + ['MaxParts' => 1]));
        if (($page['IsTruncated'] ?? false) && isset($page['NextPartNumberMarker'])) {
            $require($send('list-page-2', 'ListParts', $owned + ['MaxParts' => 1, 'PartNumberMarker' => (string) $page['NextPartNumberMarker']]));
        }
        $require($send('abort', 'AbortMultipartUpload', $owned));
    }
}

foreach (range(1, 20) as $number) {
    $case = sprintf('C%02d', $number);
    $target = $plain + ['Key' => 'probe-'.$case];
    $makeUpload = static function (array $payload) use ($send, $target, $part, $require): array {
        $created = $require($send('create', 'CreateMultipartUpload', $target + ['ChecksumAlgorithm' => 'SHA256']));
        $owned = $target + ['UploadId' => $created['upload']];
        $parts = [];
        foreach ($payload as $index => $data) $parts[$index] = $require($part($owned, $index, $data, 'upload-'.$index));
        return [$owned, $parts];
    };
    [$owned, $parts] = $makeUpload($body);
    $after = $owned;
    if ($number <= 4) {
        $require($send('list-before-replace', 'ListParts', $owned));
        $replacement = $number === 1 ? $body[1] : str_repeat('D', strlen($body[1]) - (int) ($number === 2));
        if ($number === 4) {
            if (($part($owned, 1, $replacement, 'replace-wrong-checksum', $digest($body[1]))['code'] ?? null) !== 'BadDigest') {
                throw new LogicException('Bad replacement checksum was not rejected');
            }
        } else {
            $require($part($owned, 1, $replacement, 'replace'));
        }
    } elseif (in_array($number, [5, 16, 17, 18], true)) {
        $require($send('list-before-replace', 'ListParts', $owned));
        $index = $number === 16 ? 3 : 1;
        if ($number === 18) {
            require dirname(__DIR__, 2).'/vendor/autoload.php';
            $worker = new Symfony\Component\Process\Process([PHP_BINARY, __FILE__, $argv[1], 'replace'], input: json_encode($owned, JSON_THROW_ON_ERROR), timeout: 30);
            $worker->mustRun();
            $replacement = json_decode($worker->getOutput(), true, 12, JSON_THROW_ON_ERROR);
            rustfsRecord(['case' => $case, 'step' => 'independent-writer', 'coordinatorPid' => getmypid(), 'replacement' => $replacement]);
            if ($replacement['pid'] === getmypid() || $replacement['http'] !== 200) throw new LogicException('Independent writer not observed');
        } else {
            $new = $require($part($owned, $index, str_repeat('Z', strlen($body[$index])), 'replace'));
            if ($number === 16) $parts[$index]['ETag'] = $new['ETag']; // Current ETag with stale checksum.
        }
    } elseif ($number === 6) {
        $parts[1]['ChecksumSHA256'] = $digest('incorrect');
    } elseif ($number === 7) {
        $parts[1]['ETag'] = '"incorrect"';
    } elseif ($number === 8 || $number === 9) {
        foreach ($parts as $index => &$entry) if ($number === 8 || $index === 2) unset($entry['ChecksumSHA256']);
        unset($entry);
    } elseif ($number === 10) {
        $parts = array_reverse($parts);
    } elseif ($number === 11) {
        unset($parts[2]);
    } elseif ($number === 12) {
        $parts = [$parts[1], $parts[1], $parts[2], $parts[3]];
    } elseif ($number === 13) {
        $owned['UploadId'] .= '-invalid';
    } elseif ($number === 14) {
        $require($send('abort', 'AbortMultipartUpload', $owned));
    } elseif ($number === 15) {
        $require($complete($owned, $parts, 'complete-initial'));
    } elseif ($number === 19) {
        [$alternative, $otherParts] = $makeUpload([1 => 'other-writer']);
        $require($complete($alternative, $otherParts, 'complete-competing-first'));
    } elseif ($number === 20) {
        $require($send('put-existing', 'PutObject', $target + ['Body' => 'existing', 'IfNoneMatch' => '*']));
    }
    $outcome = $complete($owned, $parts);
    $listed = $send('list-after', 'ListParts', $after);
    $head = $send('head-final', 'HeadObject', $target);
    $get = $send('get-final', 'GetObject', $target + ['@http' => ['stream' => true]]);
    $expectedError = match ($number) {
        2, 3, 5, 6, 7, 16, 17, 18 => 'InvalidPart',
        10 => 'InvalidPartOrder', 13, 14 => 'NoSuchUpload', 15, 19, 20 => 'PreconditionFailed',
        default => null,
    };
    $expectedBody = match ($number) {
        1, 4, 8, 9, 12, 15 => implode('', $body), 11 => $body[1].$body[3],
        19 => 'other-writer', 20 => 'existing', default => null,
    };
    $active = in_array($number, [2, 3, 5, 6, 7, 10, 13, 16, 17, 18, 19, 20], true);
    if ($outcome['ok'] !== ($expectedError === null) || ($outcome['code'] ?? null) !== $expectedError
        || $listed['ok'] !== $active || (!$active && ($listed['code'] ?? null) !== 'NoSuchUpload')
        || $get['ok'] !== ($expectedBody !== null) || $head['ok'] !== $get['ok']
        || ($expectedBody !== null && (($get['bodySha256'] ?? null) !== hash('sha256', $expectedBody)
            || ($head['ContentLength'] ?? null) !== strlen($expectedBody)))
        || ($expectedBody === null && (($head['status'] ?? null) !== 404 || ($get['status'] ?? null) !== 404))) {
        throw new LogicException('Unexpected multipart observation: '.$case);
    }
    $recovered = false;
    if ($active && $expectedBody === null) {
        $original = [];
        foreach ($body as $i => $data) $original[] = $require($part($after, $i, $data, 'restore-'.$i));
        $require($complete($after, $original, 'complete-recovery'));
        $verified = $require($send('get-recovery', 'GetObject', $target + ['@http' => ['stream' => true]]));
        if (($verified['bodySha256'] ?? null) !== hash('sha256', implode('', $body))) {
            throw new LogicException('Unexpected recovery body: '.$case);
        }
        $recovered = true;
    } elseif ($active) {
        $require($send('abort-loser', 'AbortMultipartUpload', $after));
    }
    rustfsRecord(['case' => $case, 'classification' => 'observed', 'uploadActiveAfterAttempt' => $active,
        'recoveredByRestoringParts' => $recovered, 'bodySha256' => $get['bodySha256'] ?? null]);
}
