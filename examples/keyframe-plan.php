<?php
declare(strict_types=1);

use FFMpeg\Scene\KeyframePlanner;

require dirname(__DIR__).'/vendor/autoload.php';

$planner = new KeyframePlanner();
$plan = $planner->plan(401, 25, 1, [201, 80, 120, 201, 1]);

// One recommendation shared by renditions with identical frame numbering.
$byHeight = [];
foreach ([240, 360, 720] as $height) {
    $byHeight[$height] = $plan['keyframes'];
}
echo json_encode(['plan'=>$plan, 'suggestedKeyframesByHeight'=>$byHeight],
    JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), "\n";
