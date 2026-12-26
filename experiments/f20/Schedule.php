<?php

declare(strict_types=1);

function workload(string $mode): array
{
    $ladder = str_ends_with($mode, 'ladder');
    $policy = match ($mode) {
        'ladder', 'reverse_ladder', 'separate_ladder', 'isolated_ladder', 'hardware_rate_adjusted' => 'hardware_required',
        'software_ladder' => 'software',
        default => $mode,
    };
    $layout = match ($mode) {
        'reverse_ladder' => 'reversed', 'separate_ladder' => 'separate',
        'isolated_ladder' => 'isolated', default => 'shared',
    };
    return [$policy, $ladder, $layout];
}

function scenarioIds(array $groups, array $modes): array
{
    $ids = [];
    foreach ($groups as $key => $_) foreach ($modes as $mode) $ids[] = $key.'/'.$mode;
    return $ids;
}

function scenarios(bool $matrix, int $repeat, bool $texture): array
{
    $jobs = [];
    $sizes = $texture ? [2160 => 16000000] : ($matrix ? [720 => 2500000, 1080 => 5000000, 2160 => 16000000] : [720 => 2500000]);
    $scenes = $texture ? ['texture'] : ($matrix ? ['static', 'motion', 'texture'] : ['motion']);
    foreach ($sizes as $height => $rate) foreach ($scenes as $scene) {
        foreach ($texture ? ['h264'] : ['h264', 'hevc'] as $codec) {
            for ($i = 1; $i <= $repeat; ++$i) {
                $jobs["$height/$scene/$codec/$i"] = compact('height', 'rate', 'scene', 'codec') + ['repeat' => $i];
            }
        }
    }
    return $jobs;
}

function scenarioModes(bool $texture, bool $diagnose): array
{
    $modes = $texture ? ['software', 'hardware_required'] : ['software', 'hardware_required', 'hardware_preferred', 'ladder', 'software_ladder'];
    if ($diagnose) array_push($modes, 'reverse_ladder', 'separate_ladder', 'isolated_ladder');
    return $modes;
}
