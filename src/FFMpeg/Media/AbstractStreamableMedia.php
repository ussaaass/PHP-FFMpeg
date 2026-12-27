<?php

/*
 * This file is part of PHP-FFmpeg.
 *
 * (c) Alchemy <info@alchemy.fr>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FFMpeg\Media;

use FFMpeg\FFProbe\DataMapping\Format;
use FFMpeg\FFProbe\DataMapping\StreamCollection;
use FFMpeg\Metadata\MetadataPolicy;
use FFMpeg\Metadata\MetadataReport;
use FFMpeg\Metadata\MetadataSanitizer;

abstract class AbstractStreamableMedia extends AbstractMediaType
{
    private $streams;

    public function inspectMetadata(?MetadataPolicy $policy = null): MetadataReport
    {
        return $this->metadataSanitizer()->inspect($this->pathfile, $policy);
    }

    public function sanitizeMetadata(string $target, ?MetadataPolicy $policy = null): MetadataReport
    {
        return $this->metadataSanitizer()->sanitize($this->pathfile, $target, $policy);
    }

    private function metadataSanitizer(): MetadataSanitizer
    {
        return new MetadataSanitizer(
            $this->driver->getProcessBuilderFactory()->getBinary(),
            $this->ffprobe->getFFProbeDriver()->getProcessBuilderFactory()->getBinary(),
            (float) $this->driver->getConfiguration()->get('timeout', 300)
        );
    }

    /**
     * @return StreamCollection
     */
    public function getStreams()
    {
        if (null === $this->streams) {
            $this->streams = $this->ffprobe->streams($this->pathfile);
        }

        return $this->streams;
    }

    /**
     * @return Format
     */
    public function getFormat()
    {
        return $this->ffprobe->format($this->pathfile);
    }
}
