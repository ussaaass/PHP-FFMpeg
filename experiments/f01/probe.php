<?php

use Experiments\F01\RuntimeProbe;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require __DIR__.'/RuntimeProbe.php';

$args = array_slice($argv, 1);
$trial = ($args[0] ?? '') === '--trial';
if ($trial) {
    array_shift($args);
}
if (count($args) > 1 || isset($args[0]) && (!is_file($args[0]) || !is_executable($args[0]))) {
    fwrite(STDERR, "Usage: php experiments/f01/probe.php [--trial] [path-to-ffmpeg]\n");
    exit(2);
}
try {
    $probe = new RuntimeProbe([isset($args[0]) ? realpath($args[0]) : 'ffmpeg']);
    echo json_encode($probe->inspect($trial), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
