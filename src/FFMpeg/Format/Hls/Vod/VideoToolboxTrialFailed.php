<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

/** The hardware trial failed before delivery. A fresh software run needs its own budget. */
final class VideoToolboxTrialFailed extends \RuntimeException
{
    /** @param list<string> $tracks */
    public function __construct(public array $tracks, public ?int $sessionStatus = null)
    {
        $message = 'VideoToolbox trial failed for '.implode(', ', $tracks).'.';
        if ($sessionStatus !== null) {
            $message .= ' Compression session OSStatus '.$sessionStatus.'.';
        }
        parent::__construct($message);
    }
}
