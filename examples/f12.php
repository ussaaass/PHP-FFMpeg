<?php
declare(strict_types=1);

use FFMpeg\Loudness\{LoudnessNormalizer, LoudnessPolicy, LoudnessException};

require dirname(__DIR__).'/vendor/autoload.php';
if ($argc < 3) {
    fwrite(STDERR, "php examples/f12.php MODE SOURCE [NEW_TARGET] [GLOBAL_INDEX]\n");
    exit(2);
}
[, $mode,$source] = $argv;
$index = filter_var($argv[4] ?? '0', FILTER_VALIDATE_INT);
if ($index === false || $index < 0) exit(2);
$service = new LoudnessNormalizer(timeout:$mode==='timeout' ? .001 : 300);
$default = LoudnessPolicy::create();
$policy = match ($mode) {
    'measure','select' => [$index=>$default],
    'all','video','auto','silence','quiet','multi','report','peak-failure','conflict','timeout' => $default,
    'wav' => LoudnessPolicy::create(encoder:'pcm_s24le'),
    'flac' => LoudnessPolicy::create(encoder:'flac'),
    'aac' => LoudnessPolicy::create(encoder:'aac',kbps:128),
    'integrated' => LoudnessPolicy::create(integrated:-23),
    'peak' => LoudnessPolicy::create(truePeak:-2),
    'range' => LoudnessPolicy::create(range:7),
    'linear' => LoudnessPolicy::create(mode:LoudnessPolicy::LINEAR_ONLY),
    'dynamic' => LoudnessPolicy::create(mode:LoudnessPolicy::DYNAMIC),
    'gain' => LoudnessPolicy::create(maxGain:4),
    'rate' => LoudnessPolicy::create(sampleRate:44100),
    'dual' => LoudnessPolicy::create(dualMono:true),
    'miss' => LoudnessPolicy::create(tolerance:0),
    default => throw new InvalidArgumentException('Unknown example mode.'),
};
try {
    if (in_array($mode,['measure','all'],true)) {
        $result = $service->measure($source,$policy);
    } else {
        if (!isset($argv[3])) exit(2);
        $result = $service->normalize($source,$argv[3],$policy);
    }
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
} catch (LoudnessException $e) {
    echo json_encode(['verified'=>false,'stage'=>$e->stage(),'reason'=>$e->reason(),'tracks'=>array_values($e->tracks())], JSON_THROW_ON_ERROR), "\n";
    exit(1);
}
