<?php

declare(strict_types=1);

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\KeyMaterial;
use FFMpeg\Format\Hls\Vod\{RecoveryJournal, SealedObjectSink, TranscodePlan, VodTranscoder};

require __DIR__.'/../../vendor/autoload.php';

function store(string $op, ...$args)
{
    echo json_encode([$op, ...$args], JSON_THROW_ON_ERROR)."\n";
    $reply = fgets(STDIN);
    if (!$reply) throw new RuntimeException('Storage bridge closed.');
    return json_decode($reply, true, 16, JSON_THROW_ON_ERROR);
}

[$secret, $records, $count] = store('open');
$journal = new RecoveryJournal(hash_file('sha256', 'source.mp4'), $records, $count,
    static function ($record) {
        if (!store('commit', $record)) throw new RuntimeException('Interrupted before commit.');
    }, static fn ($id) => store('receipt', $id),
    static fn ($id, $offset, $length) => base64_decode(store('range', $id, $offset, $length), true), resumeEncoding: true);
$sink = new class(8388608) extends SealedObjectSink {
    protected function submit(string $objectId, $stream): array
    {
        return store('put', $objectId, base64_encode(stream_get_contents($stream)));
    }
    protected function discard(): void { store('abort'); }
};
$plan = TranscodePlan::create('store')->source('source.mp4')->segmentDuration(3.2)
    ->video('low', 'h264', 90, 150000)->video('high', 'hevc', 180, 400000)
    ->audio('zh', 1, 'zh', true, channels: 1)->audio('en', 2, 'en', sampleRate: 44100, channels: 1)
    ->groupBySegments(2)->joinInit();
try {
    $result = (new VodTranscoder())->runExperimentalProtected($plan, $sink, new KeyMaterial(base64_decode($secret, true)),
        revision: 2, journal: $journal);
    store('finish', $result['index'], $result['receipts']);
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'Interrupted before commit.') throw $error;
    exit(41);
}
