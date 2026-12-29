<?php

declare(strict_types=1);

use FFMpeg\FFMpeg;
use FFMpeg\Metadata\MetadataPolicy;
use FFMpeg\Metadata\MetadataSanitizer;

require dirname(__DIR__).'/vendor/autoload.php';

if ($argc !== 4) {
    exit(2);
}
[, $mode, $source, $target] = $argv;
$service = new MetadataSanitizer();
$privacy = MetadataPolicy::privacy();
try {
    $report = match ($mode) {
        'inspect' => $service->inspect($source),
        'plan' => $service->inspect($source, $privacy->keepFormatTags(['title'])),
        'audio', 'video' => FFMpeg::create()->open($source)->sanitizeMetadata($target),
        'privacy' => $service->sanitize($source, $target),
        'title' => $service->sanitize($source, $target, $privacy->keepFormatTags(['title'])),
        'audio-title' => $service->sanitize($source, $target, $privacy->keepStreamTags(['title'], 'audio')),
        'chapter-title' => $service->sanitize($source, $target, $privacy->keepChapterTags(['title'])),
        'no-chapters' => $service->sanitize($source, $target, $privacy->withChapters(MetadataPolicy::DROP)),
        'no-covers' => $service->sanitize($source, $target, $privacy->withCovers(MetadataPolicy::REJECT)),
        'no-attachments' => $service->sanitize($source, $target, $privacy->withAttachments(MetadataPolicy::REJECT)),
        'short-budget' => (new MetadataSanitizer('ffmpeg', 'ffprobe', 10))->sanitize($source, $target),
        default => throw new InvalidArgumentException(),
    };
    echo json_encode($report, JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Operation rejected.\n");
    exit(1);
}
