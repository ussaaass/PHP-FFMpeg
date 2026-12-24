<?php

// PHP CLI stand-in for builds and device states that cannot coexist on one runner.
$mode = trim(file_get_contents($argv[1]));
$option = $argv[6];
switch ($option) {
    case '-version':
        echo 'ffmpeg version '.($mode === 'old' ? '6.1' : '9.1')." fixture\n";
        break;
    case '-encoders':
        echo "Encoders:\n V..... = Video\n ------\n V....D mjpeg JPEG\n";
        if ($mode !== 'old') {
            echo " V....D h264_videotoolbox fixture\n V..... libwebp fixture\n";
        }
        break;
    case '-decoders':
        echo "Decoders:\n VFS..D h264 AVC\n";
        break;
    case '-filters':
        echo "Filters:\n T.. = Timeline support\n ------\n";
        echo $mode === 'broken' ? 'unknown format' : " TSC scale V->V Scale\n .. tile V->V Tile\n";
        break;
    case '-hwaccels':
        echo "Hardware acceleration methods:\n\n";
        break;
    case '-f':
        if ($mode !== 'available' && in_array('libwebp', $argv, true)) {
            exit(0);
        }
        if ($mode !== 'available' && in_array('h264_videotoolbox', $argv, true)) {
            fwrite(STDERR, 'private device details');
            exit(42);
        }
        if ($mode === 'slow') {
            sleep(5);
        }
        echo 'synthetic bytes';
        break;
    case '-i':
        if (stream_get_contents(STDIN) !== 'synthetic bytes') {
            exit(3);
        }
        echo "#dimensions 0: 320x180\n";
        if ($mode !== 'headers') {
            echo '0, 0, 0, 1, 86400, '.str_repeat('a', 32)."\n";
        }
        break;
    default:
        exit(4);
}
