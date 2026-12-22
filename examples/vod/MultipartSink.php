<?php

declare(strict_types=1);

namespace PHPFFMpegExamples\Vod;

use FFMpeg\Format\Hls\Vod\DeliverySink;

require_once __DIR__.'/MultipartTransport.php';

/** Bounded ordered delivery. A unit may span parts; a part never spans objects. */
final class MultipartSink implements DeliverySink
{
    private array $open = [];
    private array $pending = [];
    private array $receipts = [];
    private bool $aborted = false;

    public function __construct(private MultipartTransport $transport, private int $partBytes = 5242880,
        private int $concurrency = 2, private int $maxOpen = 8, private int $maxParts = 10000)
    {
        if (min($partBytes, $concurrency, $maxOpen, $maxParts) < 1) {
            throw new \InvalidArgumentException('Invalid multipart budget.');
        }
    }

    public function ready(string $objectId, int $length): bool
    {
        if ($this->aborted || isset($this->receipts[$objectId]) || $length < 1) {
            throw new \LogicException('Invalid multipart reservation.');
        }
        return count($this->pending) < $this->concurrency;
    }

    public function begin(string $objectId): void
    {
        $this->checkOpen($objectId);
        $this->transport->begin($objectId);
        $this->open[$objectId] = ['part' => 0, 'buffer' => '', 'confirmed' => []];
    }

    /**
     * The caller has exclusively reattached the transport to a reconciled upload.
     * Replay the identical stored bytes from offset zero, including the confirmed prefix.
     * @param array<int,string> $confirmed SHA-256 of each full part, keyed from one.
     */
    public function resume(string $objectId, array $confirmed): void
    {
        $this->checkOpen($objectId);
        if (!$confirmed || count($confirmed) > $this->maxParts) throw new \LengthException('Invalid confirmed part count.');
        $next = 1;
        foreach ($confirmed as $number => $digest) {
            if ($number !== $next++ || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
                throw new \InvalidArgumentException('Invalid multipart prefix.');
            }
        }
        $this->open[$objectId] = ['part' => 0, 'buffer' => '', 'confirmed' => $confirmed];
    }

    private function checkOpen(string $objectId): void
    {
        if ($this->aborted || isset($this->open[$objectId]) || isset($this->receipts[$objectId]) || count($this->open) >= $this->maxOpen) {
            throw new \LogicException('Invalid object or too many open multipart uploads.');
        }
    }

    /** Call after WOULD_BLOCK, before retrying the same closed unit. */
    public function waitOne(): void
    {
        if (!$this->pending) {
            throw new \LogicException('No pending part.');
        }
        try {
            $this->pending[0]();
            array_shift($this->pending);
        } catch (\Throwable $error) {
            $this->abort();
            throw $error;
        }
    }

    private function flush(string $objectId): void
    {
        if (count($this->pending) >= $this->concurrency) {
            $this->waitOne();
        }
        $state = &$this->open[$objectId];
        $part = $state['part'] + 1;
        if (isset($state['confirmed'][$part])) {
            if (strlen($state['buffer']) !== $this->partBytes || hash('sha256', $state['buffer']) !== $state['confirmed'][$part]) {
                $this->abort();
                throw new \UnexpectedValueException('Multipart replay mismatch.');
            }
            unset($state['confirmed'][$part]);
        } else {
            $this->pending[] = $this->transport->submit($objectId, $part, $state['buffer']);
        }
        $state['part'] = $part;
        $state['buffer'] = '';
    }

    public function write(string $objectId, int $offset, string $bytes): void
    {
        if (!isset($this->open[$objectId]) || $bytes === '') {
            throw new \LogicException('Missing multipart object or bytes.');
        }
        $state = &$this->open[$objectId];
        $length = strlen($bytes);
        if ($offset !== $state['part'] * $this->partBytes + strlen($state['buffer'])
            || intdiv($offset + $length - 1, $this->partBytes) >= $this->maxParts) {
            throw new \LengthException('Invalid offset or multipart limit exceeded.');
        }
        for ($i = 0; $i < $length; $i += $size) {
            $size = min($length - $i, $this->partBytes - strlen($state['buffer']));
            $state['buffer'] .= substr($bytes, $i, $size);
            if (strlen($state['buffer']) === $this->partBytes) {
                $this->flush($objectId);
            }
        }
    }

    public function seal(string $objectId): void
    {
        if (!isset($this->open[$objectId])) {
            throw new \LogicException('Unknown multipart object.');
        }
        if ($this->open[$objectId]['buffer'] !== '') {
            $this->flush($objectId);
        }
        if ($this->open[$objectId]['confirmed']) {
            $this->abort();
            throw new \UnexpectedValueException('Incomplete multipart replay.');
        }
        while ($this->pending) {
            $this->waitOne();
        }
        $this->receipts[$objectId] = $this->transport->complete($objectId);
        unset($this->open[$objectId]);
    }

    public function receipts(): array
    {
        if ($this->aborted || $this->open) {
            throw new \LogicException('Multipart delivery incomplete.');
        }
        return $this->receipts;
    }

    public function abort(): void
    {
        if (!$this->aborted) {
            $this->aborted = true;
            $this->open = $this->pending = $this->receipts = [];
            $this->transport->abort();
        }
    }
}
