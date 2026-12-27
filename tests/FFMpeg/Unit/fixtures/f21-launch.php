<?php

namespace Symfony\Component\Process;

// Loaded only in a dedicated CLI child. Keep probing and reference generation real.
function proc_open($command, $descriptors, &$pipes, ...$options)
{
    static $attempt = 0;
    // Symfony Process 5.4 passes an escaped shell command; newer versions can pass an argument array.
    $benchmark = is_array($command)
        ? in_array('-benchmark', $command, true)
        : preg_match('/(?:^|\s)(?:\'-benchmark\'|"-benchmark"|-benchmark)(?=\s|$)/', $command) === 1;
    if ($benchmark && in_array((string) ++$attempt, explode(',', getenv('F21_FAIL')), true)) {
        throw new \RuntimeException('private-launch-diagnostic');
    }
    return \proc_open($command, $descriptors, $pipes, ...$options);
}
