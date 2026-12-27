<?php

declare(strict_types=1);

use FFMpeg\Metadata\MetadataSanitizer;
use FFMpeg\Metadata\MetadataPolicy;

require dirname(__DIR__, 2).'/vendor/autoload.php';

[, $mode, $source, $target] = $argv;
$policy = MetadataPolicy::privacy();
try {
    $policy = match ($mode) {
        'title' => $policy->keepFormatTags(['title']),
        'drop' => $policy->withChapters('drop'),
        'reject' => $policy->withCovers('reject')->withAttachments('reject'),
        'clean' => $policy,
        default => throw new InvalidArgumentException(),
    };
    echo json_encode((new MetadataSanitizer())->sanitize($source, $target, $policy), JSON_THROW_ON_ERROR), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
