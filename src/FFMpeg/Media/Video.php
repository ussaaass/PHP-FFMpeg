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

use FFMpeg\Clipping\AccurateClipper;
use FFMpeg\Clipping\ClipResult;
use FFMpeg\Clipping\Interval;
use FFMpeg\Coordinate\Dimension;
use FFMpeg\Coordinate\TimeCode;
use FFMpeg\Waveform\PeakOptions;
use FFMpeg\Waveform\WaveformPeaks;

class Video extends AbstractVideo
{
    public function clipAccurately(Interval $interval, string $target, mixed $mode = AccurateClipper::AUTO, ?callable $progress = null): ClipResult
    {
        if ($this instanceof Clip || count($this->getFiltersCollection()) || func_num_args() > 4) {
            throw new \InvalidArgumentException('Accurate clipping requires an unfiltered input and fixed format');
        }
        $driver = $this->getFFMpegDriver();
        $clipper = new AccurateClipper($driver->getProcessBuilderFactory()->getBinary(),
            $this->getFFProbe()->getFFProbeDriver()->getProcessBuilderFactory()->getBinary(),
            (float)$driver->getConfiguration()->get('timeout'));

        return $clipper->clip($this->getPathfile(), $target, $interval, $mode, $progress);
    }

    /** Analyze decoded peaks independently of media export filters. */
    public function waveformPeaks(?PeakOptions $options = null): WaveformPeaks
    {
        return WaveformPeaks::open($this->pathfile, $options, $this->driver, $this->ffprobe);
    }

    /**
     * Gets the frame at timecode.
     *
     * @return Frame
     */
    public function frame(TimeCode $at)
    {
        return new Frame($this, $this->driver, $this->ffprobe, $at);
    }

    /**
     * Extracts a gif from a sequence of the video.
     *
     * @param int $duration
     *
     * @return Gif
     */
    public function gif(TimeCode $at, Dimension $dimension, $duration = null)
    {
        return new Gif($this, $this->driver, $this->ffprobe, $at, $dimension, $duration);
    }

    /**
     * Concatenates a list of videos into one unique video.
     *
     * @param array $sources
     *
     * @return Concat
     */
    public function concat($sources)
    {
        return new Concat($sources, $this->driver, $this->ffprobe);
    }

    /**
     * Clips the video at the given time(s).
     *
     * @param TimeCode $start    Start time
     * @param TimeCode $duration Duration
     *
     * @return \FFMpeg\Media\Clip
     */
    public function clip(TimeCode $start, ?TimeCode $duration = null)
    {
        return new Clip($this, $this->driver, $this->ffprobe, $start, $duration);
    }
}
