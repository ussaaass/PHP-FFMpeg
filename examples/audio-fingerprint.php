<?php
declare(strict_types=1);

use FFMpeg\AudioFingerprint\{Fingerprint, Generator, Matcher};

require __DIR__.'/../vendor/autoload.php';

try {
    $window = ($argv[1] ?? '') === 'window';
    if (($window && $argc === 6) || (($argv[1] ?? '') === 'generate' && in_array($argc, [4,6], true))) {
        $number = static function (string $value): int {
            if (!preg_match('/^[0-9]{1,5}$/D', $value)) throw new InvalidArgumentException('nonnegative integer expected');
            return (int) $value;
        };
        $generator = new Generator(getenv('FPCALC') ?: 'fpcalc');
        $fp = $window ? $generator->window(realpath($argv[2]) ?: '', $number($argv[3]), $number($argv[4]), $number($argv[5]))
            : $generator->generate(realpath($argv[2]) ?: '', $number($argv[3]),
            $number($argv[4] ?? '0'), isset($argv[5]) ? $number($argv[5]) : null);
        echo json_encode($fp, JSON_THROW_ON_ERROR), PHP_EOL;
    } elseif (($argv[1] ?? '') === 'search' && $argc >= 4 && $argc <= 53) {
        $load = static function (string $file): Fingerprint {
            $path = realpath($file);
            if (!$path || !is_file($path)) throw new InvalidArgumentException('local JSON required');
            return Fingerprint::fromJson(file_get_contents($path, false, null, 0, 32769));
        };
        $query = $load($argv[2]);
        $pool = [];
        foreach (array_slice($argv, 3) as $file) $pool[$file] = $load($file);
        $matcher = new Matcher(getenv('AUDIO_MATCH') ?: 'ffmpeg-audio-match');
        echo json_encode(['first'=>$matcher->compare($query, reset($pool)),
            'top'=>$matcher->search($query, $pool, 3)], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
    } else {
        throw new InvalidArgumentException('window MEDIA AUDIO_ORDINAL START LENGTH | generate MEDIA AUDIO_ORDINAL [START LENGTH] | search QUERY.json CANDIDATE.json [...]');
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
}
