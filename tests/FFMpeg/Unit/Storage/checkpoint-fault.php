<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

// Loaded only by isolated fixture processes, leaving production file operations intact.
function rename(string $source, string $target): bool
{
    $fault = $GLOBALS['fault'] ?? '';
    if (in_array($fault, ['checkpoint-write', 'snapshot-write', 'verified-write', 'exit-before-snapshot',
        'exit-before-verified', 'ready-write', 'migration-write', 'commit-evidence-write'], true)) {
        $state = json_decode(substr(file_get_contents($source), 65), true, 12, JSON_THROW_ON_ERROR);
        $interrupt = match ($fault) {
            'snapshot-write', 'exit-before-snapshot' => isset($state['evidence']['bytes']),
            'verified-write', 'exit-before-verified' => $state['state'] === 'verified',
            'ready-write' => $state['state'] === 'completing',
            'migration-write' => $state['schema'] === 'f25/2',
            'commit-evidence-write' => isset($state['evidence']['etag']) && !isset($state['evidence']['bytes']),
            default => $state['state'] === 'verifying',
        };
        if ($interrupt) {
            file_put_contents(dirname($target).'/previous', file_get_contents($target));
            if ($fault === 'exit-before-snapshot') {
                exit(76);
            }
            if ($fault === 'exit-before-verified') {
                exit(80);
            }
            return false;
        }
    }
    return \rename($source, $target);
}
