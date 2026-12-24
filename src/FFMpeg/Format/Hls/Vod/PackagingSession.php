<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\{CompactMapping, KeyMaterial, MetaDescriptor, UnitContext, UnitProtector};

final class PackagingSession
{
    public const ACCEPTED = 'accepted';
    public const WOULD_BLOCK = 'would-block';
    private bool $closed = false;
    private bool $busy = false;
    private array $tracks = [];
    private array $open = [];
    private array $expected = [];
    private int $segments = 0;

    private array $tags = [];
    private bool $restoring = false;
    private array $restored = [];
    private array $replay = [];
    private array $restart = [];

    /** @internal Use VodPackager. */
    public function __construct(private ReleasePlan $plan, private DeliverySink $sink, private FragmentProbe $probe,
        private ?KeyMaterial $key = null, private array $custom = [], private int $revision = 1, private bool $nativeTiming = false,
        private bool $resolveVideoCodec = false, private array $hardware = [], private ?RecoveryJournal $journal = null,
        array $encoding = [], ?callable $cancelled = null, ?array $legacyEncoding = null)
    {
        if (!in_array($revision, [1, 2], true) || ($revision === 2 && !$key)) {
            throw new \InvalidArgumentException('Unknown descriptor revision or missing key.');
        }
        if ($revision === 2) CompactMapping::custom($custom);
        if ($key !== null && $revision === 1) CompactMapping::legacyCustom($custom);
        foreach ($plan->tracks() as $id => $spec) {
            $this->tracks[$id] = $spec + ['segments' => [], 'packetTicks' => 0];
            $this->open[$id] = ['group' => 0, 'size' => 0, 'count' => 0];
        }
        if ($journal) {
            $settings = [$nativeTiming, $resolveVideoCodec, $key ? UnitProtector::PROFILE : 'clear', $revision, $custom];
            $this->restoring = true;
            $legacy = $legacyEncoding === null ? null : [...$settings, $legacyEncoding];
            foreach ($journal->open($plan, [...$settings, $encoding], $legacy) as [$object, $receipt, $units]) {
                $this->restore($object, $receipt, $units, $cancelled);
            }
            $this->restoring = false;
        }
    }

    private function restore(string $object, array $receipt, array $units, ?callable $cancelled): void
    {
        $id = explode('/', $object)[1] ?? '';
        if (!isset($this->open[$id]) || $object !== $this->plan->versionId().'/'.$id.'/'.$this->open[$id]['group'].'.m4s') {
            throw new \UnexpectedValueException('Unexpected checkpoint object.');
        }
        $this->journal->confirm($object, $receipt);
        $offset = 0;
        foreach ($units as $row) {
            if ($cancelled && $cancelled()) throw new \RuntimeException('Recovery cancelled.');
            if (isset($this->expected[$object]) || !is_array($row) || array_keys($row) !== [0, 1, 2, 3]
                || ($row[0] !== null && !is_int($row[0])) || !is_int($row[1]) || $row[1] < 1
                || $row[1] > $this->plan->maxUnitBytes() || !is_int($row[2])
                || ($row[0] === null && ($row[1] > 1048576 || $row[2] !== 0))
                || ($this->key && $row[1] > 67108864)
                || $row[1] > $receipt['lengthBytes'] - $offset || $this->plan->splitBefore($offset, $row[1])) {
                throw new \UnexpectedValueException('Invalid checkpoint unit.');
            }
            [$sequence, $length, $ticks, $tags] = $row;
            $stored = $this->journal->read($object, $offset, $length);
            $clear = $stored;
            if ($this->key) {
                if (!is_array($tags) || array_keys($tags) !== [0, 1] || !is_string($tags[0]) || !is_string($tags[1])) {
                    throw new \UnexpectedValueException('Invalid checkpoint authentication data.');
                }
                $context = new UnitContext($this->plan->versionId(), $id, $sequence === null ? 'init' : 'media',
                    $sequence, $object, $offset, $length);
                $clear = (new UnitProtector())->reveal($stored, $context, $this->key,
                    base64_decode($tags[0], true) ?: '', base64_decode($tags[1], true) ?: '');
                $this->tags[$object][$offset] = $tags;
            } elseif ($tags !== null) throw new \UnexpectedValueException('Unexpected checkpoint authentication data.');
            $this->push($id, $clear, $sequence, $sequence === null ? null : $this->tracks[$id]['packetTicks'],
                $sequence === null ? null : $ticks, stored: $stored);
            if ($this->resolveVideoCodec) $this->replay[$id][] = [$sequence, hash('sha256', $clear)];
            $offset += $length;
        }
        // A byte-limited group may have closed on lookahead. Only a matching split can follow it.
        if ($this->open[$id]['size']) {
            $this->open[$id]['sealedTail'] = $offset;
            $this->seal($id);
        }
        if ($this->expected[$object] !== $receipt) throw new \UnexpectedValueException('Checkpoint bytes mismatch.');
        $this->restored[$object] = $receipt;
    }

    /** Next input for a low-level producer; final trim evidence must still be supplied. */
    public function cursor(string $id): array
    {
        if (!isset($this->open[$id])) throw new \InvalidArgumentException('Unknown or finished track.');
        $track = $this->tracks[$id];
        $last = array_key_last($track['segments']);
        return ['needsInit' => !isset($track['init']), 'nextSequence' => $last === null ? null : $track['segments'][$last]['sequence'] + 1,
            'packetTicks' => $track['packetTicks']];
    }

    /** @internal The video pipe must wait for real timestamps before emitting the edit list. */
    public function usesNativeTiming(): bool { return $this->nativeTiming; }

    public function pushInit(string $track, ClosedUnit $unit): string
    {
        return $this->push($track, $unit, null, null, null);
    }

    public function pushSegment(string $track, int $sequence, ClosedUnit $unit, int $startTicks, int $packetTicks): string
    {
        return $this->push($track, $unit, $sequence, $startTicks, $packetTicks);
    }

    /** @internal The single-track pipe has no playlist. Check packet timestamps against the running cursor. */
    public function pushProbedVideo(string $track, int $sequence, ClosedUnit $unit): string
    {
        return $this->push($track, $unit, $sequence, null, null);
    }

    /** @internal Only continuous, untrimmed video can use packet spans as presentation durations. */
    public function finishProbedVideo(string $track, int $expectedTicks): void
    {
        $this->finishTrack($track, array_column($this->tracks[$track]['segments'] ?? [], 'packetTicks'), $expectedTicks);
    }

    /** @internal Keep the init check. AAC needs a complete preceding fragment to absorb encoder priming. */
    public function restartPipe(string $id, int $expected, int $frameTicks = 0, int $gop = 0): ?array
    {
        $track = $this->tracks[$id];
        $n = count($track['segments']);
        if (!$n) return null;
        $ticks = $track['packetTicks'];
        $audio = !$frameTicks;
        if ($ticks === $expected + ($audio ? 1024 : 0)) {
            unset($this->replay[$id]);
            if ($audio) $this->finishProbedAudio($id, $expected, 1024);
            else $this->finishProbedVideo($id, $expected);
            return ['complete' => true];
        }
        if ($audio) {
            $warm = $track['segments'][$n - 1]['packetTicks'];
            if ($warm % 1024 || $ticks % 1024 || $ticks >= $expected + 1024) throw new \UnexpectedValueException('Invalid AAC checkpoint boundary.');
            $base = $ticks - $warm;
        } else {
            if ($ticks !== $n * $gop * $frameTicks || $ticks >= $expected) throw new \UnexpectedValueException('Invalid video checkpoint boundary.');
            // Very short tails may change the B-frame delay. Encode one extra GOP in that case.
            $warm = $expected - $ticks < 3 * $frameTicks ? $gop * $frameTicks : 0;
            $base = $ticks - $warm;
        }
        $this->replay[$id] = [$this->replay[$id][0]];
        return $this->restart[$id] = ['base' => $base, 'warm' => $warm, 'first' => $n - (int) ($warm > 0)];
    }

    /** @internal */
    public function isPreroll(string $id, int $sequence): bool
    {
        return !empty($this->restart[$id]['warm']) && $this->restart[$id]['first'] === $sequence;
    }

    /** @internal Validate pipe jobs before starting any processes. */
    public function checkPipeTrack(string $id, bool $audio): void
    {
        if (!isset($this->open[$id]) || (isset($this->tracks[$id]['init']) && empty($this->replay[$id]))
            || ($this->tracks[$id]['codec'] === 'mp4a.40.2') !== $audio) {
            throw new \InvalidArgumentException('Unknown, started or mismatched pipe track.');
        }
    }

    /** @internal FFmpeg MP4 pipes signal the short final AAC duration in the run itself. */
    public function pushProbedAudio(string $track, int $sequence, ClosedUnit $unit): string
    {
        return $this->push($track, $unit, $sequence, null, null, true);
    }

    /** @internal Reject missing samples and undeclared extra output, including whole extra packets. */
    public function finishProbedAudio(string $track, int $expectedTicks, int $primingSamples, int $copyPadding = 0): void
    {
        $spans = array_column($this->tracks[$track]['segments'] ?? [], 'packetTicks');
        // A copied final packet may retain its full AAC span. Only accept verified source padding.
        if ($spans && $copyPadding > 0 && $copyPadding < 1024 && array_sum($spans) === $expectedTicks + $primingSamples + $copyPadding) {
            $spans[array_key_last($spans)] -= $copyPadding;
        }
        $this->finishTrack($track, $spans, $expectedTicks, $primingSamples, 'encoder');
    }

    /** @internal Complete units from the concurrent pipe reader. */
    public function pushPipe(string $id, ClosedUnit|string $unit, ?int $sequence, bool $audio): string
    {
        if (!empty($this->replay[$id])) {
            return $this->guard(function () use ($id, $unit, $sequence) {
                $i = $this->open[$id]['replayed'] ?? 0;
                if ($this->replay[$id][$i] !== [$sequence, hash('sha256', is_string($unit) ? $unit : $unit->read())]) {
                    throw new \UnexpectedValueException('Replayed encoder prefix differs from checkpoint.');
                }
                $this->open[$id]['replayed'] = ++$i;
                if ($i === count($this->replay[$id])) unset($this->replay[$id]);
                return self::ACCEPTED;
            });
        }
        if ($sequence !== null && $this->isPreroll($id, $sequence)) {
            return $this->guard(function () use ($id, $unit) {
                $data = is_string($unit) ? $unit : $unit->read();
                $span = $this->open[$id]['timeline']->inspect($data, 0);
                if ($span['packetTicks'] !== $this->restart[$id]['warm']) throw new \UnexpectedValueException('Invalid encoder preroll.');
                return self::ACCEPTED;
            });
        }
        return $this->push($id, $unit, $sequence, null, null, $audio);
    }

    private function push(string $id, ClosedUnit|string $unit, ?int $sequence, ?int $start, ?int $ticks, bool $audioPipe = false, ?string $stored = null): string
    {
        return $this->guard(function () use ($id, $unit, $sequence, $start, $ticks, $audioPipe, $stored) {
            $init = $sequence === null;
            $length = is_string($unit) ? strlen($unit) : $unit->length();
            if (!$length || !isset($this->open[$id]) || $length > $this->plan->maxUnitBytes() || ($init && $length > 1048576)) {
                throw new \InvalidArgumentException('Unknown or finished track, or unit budget exceeded.');
            }
            $track = &$this->tracks[$id];
            $state = &$this->open[$id];
            $n = count($track['segments']);
            if (!$init && $ticks === null) {
                if (($track['codec'] === 'mp4a.40.2') !== $audioPipe) throw new \InvalidArgumentException('Explicit audio trim required.');
                $start = $track['packetTicks'];
            }
            if ($init === isset($track['init']) || (!$init && ($sequence < 0 || $sequence > ReleasePlan::MAX_SAFE
                || ($n && $sequence !== $track['segments'][$n - 1]['sequence'] + 1)
                || $start !== $track['packetTicks'] || ($ticks !== null && ($ticks < 1 || $ticks > ReleasePlan::MAX_SAFE - $start))
                || $this->segments >= $this->plan->maxSegments()))) {
                throw new \UnexpectedValueException('Invalid init, sequence, segment budget or timeline.');
            }
            $split = $this->plan->splitBefore($state['size'], $length);
            if (isset($state['sealedTail']) && !$this->plan->splitBefore($state['sealedTail'], $length)) {
                throw new \UnexpectedValueException('Cannot extend sealed checkpoint tail.');
            }
            $object = $this->plan->versionId().'/'.$id.'/'.($state['group'] + (int) $split).'.m4s';
            if (!$this->restoring && !$this->sink->ready($object, $length)) {
                return self::WOULD_BLOCK;
            }
            unset($state['sealedTail']);
            $data = is_string($unit) ? $unit : $unit->read();
            if (!$init && isset($this->restart[$id])) {
                $data = Fmp4Timeline::rebasePipe($data, $sequence, $this->restart[$id]['base']);
            }
            if (!$this->nativeTiming || $init) {
                $ticks = $this->probe->check($data, $track, $start, $ticks, init: $state['init'] ?? '');
                if ($this->nativeTiming) $state['timeline'] = new Fmp4Timeline($data);
                if ($this->resolveVideoCodec && $init && $track['codec'] !== 'mp4a.40.2') {
                    $track['codec'] = $state['timeline']->videoCodec();
                    $this->plan = $this->plan->withVideoCodec($id, $track['codec']);
                }
            } else {
                $parsed = $state['timeline']->inspect($data, $start, $state['presentationEnd'] ?? null);
                if (isset($this->hardware[$id])) $this->hardware[$id]->check($data, $parsed, $n);
                elseif (isset($this->restart[$id]) && !$audioPipe) {
                    $pos = strlen($data) - array_sum(array_column($parsed['packets'], 3));
                    Fmp4Timeline::checkIdr($data, $pos, $parsed['packets'][0][3], str_starts_with($track['codec'], 'hvc1'));
                }
                if ($ticks !== null && $ticks !== $parsed['packetTicks']) {
                    throw new \UnexpectedValueException('Packet span mismatch.');
                }
                if (!$n) {
                    $state['timeline']->checkPlaybackOrigin($parsed['presentationStartTicks']);
                    $this->probe->check($data, $track, $start, null, propertiesOnly: true, init: $state['init']);
                    unset($state['init']);
                }
                $ticks = $parsed['packetTicks'];
                $state['presentationEnd'] = $parsed['presentationEndTicks'];
                unset($parsed['packets']);
            }
            if ($split) {
                $this->seal($id);
            }
            if (!$state['size']) {
                if (!$this->restoring) $this->sink->begin($object);
                $state['object'] = $object;
                $state['hash'] = hash_init('sha256');
            }
            if ($length > ReleasePlan::MAX_SAFE - $state['size']) {
                throw new \OverflowException('Object exceeds interoperable range.');
            }
            $range = ['objectId' => $object, 'offsetBytes' => $state['size'], 'lengthBytes' => $length];
            $output = $stored ?? $data;
            if ($this->key !== null) {
                if ($this->segments + count($this->tracks) + (int) !$init > 50000 || $length > 67108864) {
                    throw new \LengthException('Experimental Worker budget exceeded.');
                }
            }
            if ($this->key !== null && !$this->restoring) {
                $context = new UnitContext($this->plan->versionId(), $id, $init ? 'init' : 'media', $sequence,
                    $object, $state['size'], $length);
                $unit = (new UnitProtector())->protect($data, $context, $this->key);
                $output = $unit['ciphertext'];
                $this->tags[$object][$state['size']] = [base64_encode($unit['nonce']), base64_encode($unit['tag'])];
            }
            if (!$this->restoring) {
                $this->sink->write($object, $state['size'], $output);
                if ($this->journal) $state['units'][] = [$sequence, $length, $ticks, $this->tags[$object][$state['size']] ?? null];
            }
            hash_update($state['hash'], $output);
            $state['size'] += $length;
            if ($init) {
                $state['init'] = $data;
                $track['init'] = $range;
            } else {
                if ($this->nativeTiming) {
                    $range['presentationStartTicks'] = $parsed['presentationStartTicks'];
                    $range['presentationEndTicks'] = $parsed['presentationEndTicks'];
                }
                $track['segments'][] = $range + ['sequence' => $sequence, 'startTicks' => $start, 'packetTicks' => $ticks];
                $track['packetTicks'] += $ticks;
                ++$state['count'];
                ++$this->segments;
            }
            if ($this->plan->sealAfter($init, $state['count'], $state['size'])) {
                $this->seal($id);
            }
            return self::ACCEPTED;
        });
    }

    private function seal(string $id): void
    {
        $state = &$this->open[$id];
        $object = $state['object'];
        if (!$this->restoring) $this->sink->seal($object);
        $this->expected[$object] = ['lengthBytes' => $state['size'], 'sha256' => hash_final($state['hash'])];
        if ($this->journal && !$this->restoring) {
            $this->journal->record($object, $this->expected[$object], $state['units']);
            unset($state['units']);
        }
        ++$state['group'];
        $state['size'] = $state['count'] = 0;
    }

    /** Final encoder playlist durations in track ticks, before presentation trimming. */
    public function finishTrack(string $id, array $playlistTicks, int $durationTicks, int $primingSamples = 0, ?string $trimSource = null): void
    {
        $this->guard(function () use ($id, $playlistTicks, $durationTicks, $primingSamples, $trimSource) {
            if (!isset($this->open[$id]) || isset($this->replay[$id]) || !$playlistTicks || $durationTicks < 1 || $primingSamples < 0) {
                throw new \UnexpectedValueException('Missing or invalid track summary.');
            }
            $track = &$this->tracks[$id];
            $audio = $track['codec'] === 'mp4a.40.2';
            $padding = $track['packetTicks'] - $durationTicks - $primingSamples;
            if (count($playlistTicks) !== count($track['segments']) || $padding < 0
                || (!$audio && ($padding || $primingSamples || $trimSource !== null))
                || ($audio && !in_array($trimSource, ['encoder', 'decoded-control'], true))) {
                throw new \UnexpectedValueException('Invalid trim evidence or segment count.');
            }
            if ($this->nativeTiming) {
                $mapped = $this->open[$id]['timeline']->presentation($track['segments'], $durationTicks, $audio ? $primingSamples : null);
            }
            foreach ($track['segments'] as $i => &$segment) {
                if ($this->nativeTiming) {
                    unset($segment['presentationStartTicks'], $segment['presentationEndTicks']);
                    $segment += $mapped['segments'][$i];
                } else {
                    $from = $segment['startTicks'] - $primingSamples;
                    $end = min($durationTicks, $from + $segment['packetTicks']);
                    $segment['presentationStartTicks'] = max(0, $from);
                    $segment['durationTicks'] = $end - max(0, $from);
                }
                $value = $playlistTicks[$i] ?? null;
                $expected = $segment['packetTicks'] - ($i === count($playlistTicks) - 1 ? $padding : 0);
                if ($value !== $expected || $value < 1 || $segment['durationTicks'] < 1) {
                    throw new \UnexpectedValueException('Invalid final playlist timeline.');
                }
                $segment['playlistTicks'] = $value;
            }
            $track['durationTicks'] = $durationTicks;
            if ($audio) {
                $track += ['primingSamples' => $primingSamples, 'paddingSamples' => $padding, 'trimSource' => $trimSource];
            }
            if ($this->open[$id]['size']) {
                $this->seal($id);
            }
            unset($this->open[$id]);
        });
    }

    private function verifyReceipts(): void
    {
        $receipts = $this->sink->receipts();
        if (array_intersect_key($receipts, $this->restored)) throw new \UnexpectedValueException('Duplicate restored receipt.');
        $receipts += $this->restored;
        if (count($receipts) !== count($this->expected)) {
            throw new \UnexpectedValueException('Incomplete receipts.');
        }
        foreach ($this->expected as $object => $expected) {
            if (($receipts[$object]['lengthBytes'] ?? null) !== $expected['lengthBytes']
                || ($receipts[$object]['sha256'] ?? null) !== $expected['sha256']) {
                throw new \UnexpectedValueException('Object receipt mismatch.');
            }
        }
    }

    /** @return array{index:MediaIndex,receipts:array,descriptorRef?:string,descriptorRevision?:int} */
    public function finish(int $encoderExit, bool $endList): array
    {
        return $this->guard(function () use ($encoderExit, $endList) {
            if ($encoderExit !== 0 || !$endList || $this->open) {
                throw new \UnexpectedValueException('Incomplete release.');
            }
            $this->verifyReceipts();
            $sizes = array_map(static fn ($receipt) => $receipt['lengthBytes'], $this->expected);
            $index = new MediaIndex($this->plan, $this->tracks, $sizes, $this->key !== null);
            $result = ['index' => $index];
            if ($this->key !== null) {
                $mapping = [];
                foreach ($this->tracks as $id => $track) {
                    foreach (array_merge([$track['init']], $track['segments']) as $range) {
                        $object = $range['objectId'];
                        $offset = $range['offsetBytes'];
                        $mapping[] = [$id, $range['sequence'] ?? null, $object, $offset, $range['lengthBytes'],
                            $sizes[$object], ...$this->tags[$object][$offset]];
                    }
                }
                $descriptor = new MetaDescriptor();
                $meta = $this->revision === 2
                    ? $descriptor->sealCompact($this->plan->versionId(), $mapping, $this->custom, $this->key)
                    : $descriptor->seal($this->plan->versionId(), $mapping, $this->custom, $this->key);
                $this->key = null;
                $this->tags = [];
                $ref = $this->plan->versionId().'/meta.bin';
                if (!$this->sink->ready($ref, strlen($meta))) {
                    throw new \RuntimeException('Descriptor sink unavailable after media drain.');
                }
                $this->sink->begin($ref);
                $this->sink->write($ref, 0, $meta);
                $this->sink->seal($ref);
                $this->expected[$ref] = ['lengthBytes' => strlen($meta), 'sha256' => hash('sha256', $meta)];
                $this->verifyReceipts();
                $result['descriptorRef'] = $ref;
                $result['descriptorRevision'] = $this->revision;
            }
            $result['receipts'] = $this->expected;
            $this->closed = true;
            return $result;
        });
    }

    private function guard(callable $action)
    {
        if ($this->closed || $this->busy) {
            throw new \LogicException('Closed or busy packaging session.');
        }
        $this->busy = true;
        try {
            return $action();
        } catch (\Throwable $error) {
            $this->busy = false;
            $this->abort();
            throw $error;
        } finally {
            $this->busy = false;
        }
    }

    public function abort(): void
    {
        if ($this->busy) {
            throw new \LogicException('Cannot abort from a sink callback.');
        }
        if (!$this->closed) {
            $this->closed = true;
            $this->key = null;
            $this->tags = $this->open = $this->tracks = $this->expected = [];
            $this->sink->abort();
        }
    }
}
