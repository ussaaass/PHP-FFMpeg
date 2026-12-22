<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\KeyMaterial;

final class VodPackager
{
    /** Native timing is opt-in for trusted, immutable single-track FFmpeg output only. */
    public function __construct(private string $ffprobe = 'ffprobe', private bool $nativeTiming = false) {}

    public function openClear(ReleasePlan $plan, DeliverySink $sink, ?RecoveryJournal $journal = null): PackagingSession
    {
        return new PackagingSession($plan, $sink, new FragmentProbe($this->ffprobe), nativeTiming: $this->nativeTiming, journal: $journal);
    }

    /** @internal Experimental profile only. No fallback to clear output. */
    public function openExperimentalProtected(ReleasePlan $plan, DeliverySink $sink, KeyMaterial $key, array $custom = [],
        int $revision = 1, ?RecoveryJournal $journal = null): PackagingSession
    {
        return new PackagingSession($plan, $sink, new FragmentProbe($this->ffprobe), $key, $custom, $revision, $this->nativeTiming, journal: $journal);
    }
}
