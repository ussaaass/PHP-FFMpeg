<?php

declare(strict_types=1);

namespace FFMpeg\Storage;

final class ObjectReader
{
    public function __construct(private RangeObjectStorage $storage, private int $maxRangeBytes = 16777216,
        private int $maxRetries = 2)
    {
        if ($maxRangeBytes < 1 || $maxRangeBytes > UploadOptions::MAX_BUFFER || $maxRetries < 0 || $maxRetries > 5) {
            throw new \InvalidArgumentException('Invalid range budget.');
        }
    }

    /**
     * Deliver a fully received range in order. A consumer returning false stops delivery.
     * Returning false acknowledges that chunk; a throwing consumer must account for its own side effects.
     * No retries take place once the consumer has been called.
     */
    public function read(ObjectTarget $target, ObjectReceipt $expected, ObjectRange $range, \Closure $consume,
        ?TransferControl $control = null, bool $requireCurrent = false): array
    {
        if ($range->end() >= $expected->bytes() || $range->length() > $this->maxRangeBytes) {
            throw new UploadException('range_bounds', 'range');
        }
        $file = tmpfile();
        if ($file === false) {
            throw new UploadException('spool_failure', 'range');
        }
        $metrics = ['requests' => 0, 'receivedBytes' => 0, 'validatedBytes' => 0, 'deliveredBytes' => 0,
            'retryBytes' => 0, 'spoolPeakBytes' => 0, 'complete' => false];
        try {
            for ($attempt = 0; ; ++$attempt) {
                $seen = 0;
                if (!ftruncate($file, 0) || !rewind($file)) {
                    throw new UploadException('spool_failure', 'range');
                }
                try {
                    $control?->guard('range');
                    if ($requireCurrent) {
                        $this->checkCurrent($target, $expected, $metrics);
                        $control?->guard('range');
                    }
                    ++$metrics['requests'];
                    $this->storage->readRange($target, $expected, $range, function (string $chunk) use ($control, $range, $file, &$seen, &$metrics): void {
                        $size = strlen($chunk);
                        $metrics['receivedBytes'] += $size;
                        $control?->guard('range');
                        if ($size > $range->length() - $seen) {
                            throw new UploadException('range_overrun', 'range');
                        }
                        if (fwrite($file, $chunk) !== $size) {
                            throw new UploadException('spool_failure', 'range');
                        }
                        $seen += $size;
                        $metrics['spoolPeakBytes'] = max($seen, $metrics['spoolPeakBytes']);
                    });
                    if ($seen !== $range->length()) {
                        throw new UploadException('short_read', 'range', true);
                    }
                    $control?->guard('range');
                    if ($requireCurrent) {
                        $this->checkCurrent($target, $expected, $metrics);
                    }
                    $control?->guard('range');
                    break;
                } catch (UploadException $error) {
                    if (!$error->retryable() || $attempt >= $this->maxRetries) {
                        throw $error;
                    }
                    $metrics['retryBytes'] += $seen;
                }
            }
            $metrics['validatedBytes'] = $seen;
            $control?->guard('range_delivery');
            $control?->report($metrics + ['scope' => 'range', 'stage' => 'range_delivery', 'plannedBytes' => $seen, 'percent' => 0]);
            if (!rewind($file)) {
                throw new UploadException('spool_failure', 'range');
            }
            while ($metrics['deliveredBytes'] < $seen) {
                $control?->guard('range_delivery');
                $chunk = fread($file, min(65536, $seen - $metrics['deliveredBytes']));
                if ($chunk === false || $chunk === '') {
                    throw new UploadException('spool_failure', 'range_delivery');
                }
                $continue = $consume($chunk);
                $metrics['deliveredBytes'] += strlen($chunk);
                $control?->guard('range_delivery');
                if ($continue === false) {
                    return $metrics;
                }
            }
            $metrics['complete'] = true;
            $control?->report($metrics + ['scope' => 'range', 'stage' => 'complete', 'plannedBytes' => $seen, 'percent' => 100]);
            $control?->checkTime('range_delivery');
            return $metrics;
        } catch (UploadException $error) {
            throw $error->withMetrics($metrics);
        } finally {
            fclose($file);
        }
    }

    private function checkCurrent(ObjectTarget $target, ObjectReceipt $expected, array &$metrics): void
    {
        ++$metrics['requests'];
        if (!$expected->matches($this->storage->head($target))) {
            throw new UploadException('conflict', 'range');
        }
    }
}
