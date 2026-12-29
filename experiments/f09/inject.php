<?php

// Test-only executable copied into the private fixture directory with a PHP shebang.
[$case, $source, $target, $other] = json_decode(file_get_contents(__DIR__.'/case.json'), true);
$source = realpath($source);
$probe = basename($argv[0]) === 'probe';
$args = array_slice($argv, 1);
$file = end($args);
$phase = $probe ? (in_array('-show_packets', $args, true) ? ($file === $source ? 'sourcePackets' : 'outputPackets')
    : ($file === $source ? 'input' : 'output')) : ($file === '-' ? 'decode' : 'remux');
$child = proc_open([$probe ? 'ffprobe' : 'ffmpeg', ...$args], [], $pipes);
if (proc_close($child) !== 0) {
    exit(7);
}
$trigger = ['P01' => 'output', 'P02' => 'sourcePackets', 'P03' => 'outputPackets', 'P14' => 'outputPackets'][$case] ?? 'decode';
if ($phase !== $trigger) {
    exit(0);
}
$path = glob(__DIR__.'/.f09-*/media.mkv')[0];
$snapshot = static function () use ($path): array {
    clearstatcache(true, $path);
    return [lstat($path)['ino'], filesize($path), hash_file('sha256', $path)];
};
$before = $snapshot();
switch ($case) {
    case 'P05':
        copy($path, $path.'.copy');
        rename($path.'.copy', $path);
        // Fall through: identical length but changed bytes on a different inode.
    case 'P06':
    case 'P11':
        $handle = fopen($path, 'r+b');
        $offset = $case === 'P11' ? (int) ($before[1] / 2) : 0;
        fseek($handle, $offset);
        $byte = ord(fread($handle, 1));
        fseek($handle, $offset);
        fwrite($handle, chr($byte ^ 1));
        fclose($handle);
        break;
    case 'P07':
        unlink($path);
        symlink($source, $path);
        break;
    case 'P08':
    case 'P15':
        unlink($path);
        link($case === 'P08' ? $source : $other, $path);
        break;
    case 'P09':
        copy($other, $path.'.copy');
        rename($path.'.copy', $path);
        break;
    case 'P10':
        file_put_contents($path, 'short');
        break;
    case 'P13':
        file_put_contents($target, 'winner');
        break;
    case 'P14':
        break;
    default:
        copy($source, $path.'.copy');
        rename($path.'.copy', $path);
}
file_put_contents(__DIR__.'/hit.json', json_encode([$phase, $before, $snapshot(), is_link($path)]));
exit($case === 'P14' ? 9 : 0);
