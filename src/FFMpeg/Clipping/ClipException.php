<?php

declare(strict_types=1);

namespace FFMpeg\Clipping;

final class ClipException extends \RuntimeException
{
    public function __construct(private array $report)
    {
        parent::__construct($report['stage'].': '.$report['reason']);
    }

    public function report(): array { return $this->report; }
}
