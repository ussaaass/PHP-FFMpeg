<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Workflow;

/** @internal A decoded media timeline does not satisfy the source coverage contract. */
final class WorkflowMediaCoverageException extends \UnexpectedValueException
{
}
