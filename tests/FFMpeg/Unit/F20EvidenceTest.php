<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit;

use F20\{Acceptance, SegmentAudit, WallReport};
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3).'/experiments/f20/benchmark.php';
require_once dirname(__DIR__, 3).'/experiments/f20/review.php';

final class F20EvidenceTest extends TestCase
{
    private const VIDEO = [12800, [40960, 4608]];
    private const AUDIO = [48000, [152576, 18304]];

    public function testFixedGopAndExtraIdrsAreDifferentVerdicts(): void
    {
        $fixed = self::check();
        self::assertSame([], $fixed['reasons']);
        self::assertTrue($fixed['strictGopMatched']);
        self::assertSame([80, 9], $fixed['decodedFrames']);
        $extra = self::check([0, 2, 80]);
        self::assertSame([2], $extra['extraKeyframes']);
        self::assertSame(78, $extra['maxGopFrames']);
        self::assertTrue($extra['segmentBoundariesMatched']);
        self::assertFalse($extra['strictGopMatched']);
        $r = self::observation('ladder');
        $r['checks']['top'] = $extra;
        self::assertTrue(Acceptance::classify($r, 'device')['accepted']);
        self::assertContains('top.strict_gop', Acceptance::classify($r, 'device', true)['reasons']);
    }

    public function testDefectiveCutsAndPacketsAreRejected(): void
    {
        $packets = self::packets();
        $badPts = $badDts = $badDuration = $packets;
        $badPts[2][0] = 1;
        $badDts[2][1] = 3;
        $badDuration[2][2] = 2;
        foreach ([
            ['missing_keyframe', [0, 79], [80, 9], $packets, [true, true], [80, 9]],
            ['gop_too_long', [0, 81], [80, 9], $packets, [true, true], [80, 9]],
            ['segment_duration', [0, 80], [81, 8], $packets, [true, true], [81, 8]],
            ['segment_duration', [0, 80], [79, 10], $packets, [true, true], [79, 10]],
            ['segment_duration', [0, 80], [40, 49], $packets, [true, true], [40, 49]],
            ['segment_count', [0, 80], [], $packets, [], []],
            ['missing_boundary_idr', [0, 80], [80, 9], $packets, [true, null], [80, 9]],
            ['independent_decode', [0, 80], [80, 9], $packets, [true, true], [80, 8]],
            ['presentation_order', [0, 80], [80, 9], $badPts, [true, true], [80, 9]],
            ['packet_timing', [0, 80], [80, 9], $badDts, [true, true], [80, 9]],
            ['packet_timing', [0, 80], [80, 9], $badDuration, [true, true], [80, 9]],
            ['frame_count', [0, 80], [80, 9], array_slice($packets, 0, 88), [true, true], [80, 9]],
            ['frame_count', [0, 80], [80, 9], [...$packets, [89, 89, 1]], [true, true], [80, 9]],
        ] as [$reason, $keys, $cuts, $samples, $idr, $decode]) {
            self::assertContains($reason, SegmentAudit::evaluate(89, $keys, $cuts, $samples, $idr, $decode, true)['reasons']);
        }
        $this->expectException(\UnexpectedValueException::class);
        SegmentAudit::evaluate(89, [0, 80], [PHP_INT_MAX, 9], $packets, [true, true], [80, 9], true);
    }

    public function testWorkloadsAndAcceptanceProfiles(): void
    {
        foreach ([
            'software' => ['software', false, 'shared'],
            'hardware_required' => ['hardware_required', false, 'shared'],
            'hardware_preferred' => ['hardware_preferred', false, 'shared'],
            'hardware_rate_adjusted' => ['hardware_required', false, 'shared'],
            'software_ladder' => ['software', true, 'shared'],
            'ladder' => ['hardware_required', true, 'shared'],
            'reverse_ladder' => ['hardware_required', true, 'reversed'],
            'separate_ladder' => ['hardware_required', true, 'separate'],
            'isolated_ladder' => ['hardware_required', true, 'isolated'],
        ] as $mode => $expected) {
            self::assertSame($expected, \workload($mode));
            self::assertTrue(Acceptance::classify(self::observation($mode), 'device')['accepted']);
        }
        $row = self::observation('hardware_required');
        $row['renditionAlignmentMatched'] = false;
        $failed = Acceptance::classify($row, 'device');
        self::assertSame('passed', $failed['stages']['encoding']);
        self::assertSame('failed', $failed['stages']['media']);
        $row['issues'] = ['trial_rejected'];
        $row['errorCode'] = 'trial_rejected';
        $row['execution'] = ['status' => 'failed', 'hardwareFailure' => ['sessionStatus' => -12908]];
        self::assertSame('unavailable', Acceptance::classify($row, 'device')['status']);
        $row = self::observation('hardware_preferred');
        $row['execution'] = ['status' => 'success', 'actualBackend' => 'software', 'trial' => 'failed',
            'fallback' => true, 'retryCount' => 1, 'encoders' => ['libx264']];
        self::assertFalse(Acceptance::classify($row, 'device')['accepted']);
        self::assertFalse(Acceptance::classify($row, 'paired')['accepted']);
        self::assertTrue(Acceptance::classify($row, 'compat')['accepted']);
    }

    public function testBoundedRateSearch(): void
    {
        $sample = static fn (int $target, int $payloadBps): array => compact('target', 'payloadBps');
        self::assertNull(Acceptance::nextTarget(1000000, 1000, [$sample(1000000, 950)]));
        self::assertNull(Acceptance::nextTarget(1000000, 1000, [$sample(1000000, 1050)]));
        self::assertSame(64000, Acceptance::nextTarget(1000000, 1000, [$sample(1000000, 50000)]));
        self::assertSame(2000000, Acceptance::nextTarget(1000000, 1000, [$sample(1000000, 100)]));
        self::assertSame(1500000, Acceptance::nextTarget(1000000, 1000, [$sample(1000000, 100), $sample(2000000, 1200)]));
        self::assertNull(Acceptance::nextTarget(1000000, 1000, [$sample(1000000, 100), $sample(2000000, 100)]));
        self::assertNull(Acceptance::nextTarget(1000000, 1000, array_fill(0, 5, $sample(1000000, 100))));
    }

    public function testOrdinaryReportAndIntegrityFailures(): void
    {
        $groups = \scenarios(false, 1, true);
        $modes = ['software', 'hardware_required'];
        $ids = \scenarioIds($groups, $modes);
        $header = self::header() + ['expectedRows' => 2, 'caseIds' => $ids, 'profile' => 'paired'];
        $header['texture'] = true;
        $rows = [];
        foreach ($modes as $i => $mode) {
            $row = ['type' => 'observation', 'caseId' => $ids[$i]] + reset($groups) + self::observation($mode);
            if ($i) $row['withinFivePercent'] = true;
            $rows[] = $row + Acceptance::classify($row, 'paired');
        }
        $summary = Acceptance::summary($rows, 'paired', 2, true, true);
        $valid = [$header, ...$rows, $summary];
        self::assertSame($summary, $this->verify($valid));
        $badSchema = $badPlan = $header;
        $badSchema['schema'] = 99;
        $badPlan['caseIds'] = [$ids[0], 'fake'];
        $badTotals = $summary;
        $badTotals['passed'] = 3;
        foreach ([[$badSchema, ...$rows, $summary], [$badPlan, ...$rows, $summary], [$header, ...$rows, $badTotals],
            [$header, $rows[0], $rows[0], $summary], [$header, $rows[0], $summary], [$header, ...$rows], [...$rows, $summary]] as $invalid) {
            $this->assertInvalid($invalid);
        }
        $this->assertInvalid($valid, false);
    }

    public function testWallReplayChecksEvidenceAndStopReason(): void
    {
        $header = self::header() + ['profile' => 'wall', 'expectedRows' => null, 'caseIds' => [], 'wallTarget' => 4,
            'wallAudit' => 'media_with_packet_timing'];
        $state = WallReport::fromHeader($header);
        $rows = [];
        for ($i = 0; $i < 4; ++$i) {
            $rows[] = $row = self::wallRow($i);
            $state->add($row);
        }
        $summary = $state->summary(4.1, false);
        self::assertTrue($this->verify([$header, ...$rows, $summary])['modePassed']);
        self::assertSame(534, $summary['auditedVideoFrames']);
        foreach (['iteration', 'elapsedSeconds', 'status', 'budgetReleased'] as $field) {
            $invalid = $rows;
            $invalid[1][$field] = null;
            $this->assertInvalid([$header, ...$invalid, $summary]);
        }
        foreach (['decodedFrames', 'segmentFrames', 'actualKeyframes', 'idrFrames'] as $field) {
            $invalid = $rows;
            unset($invalid[1]['checks']['top'][$field]);
            $this->assertInvalid([$header, ...$invalid, $summary]);
        }
        $bad = $summary;
        $bad['windows'][0]['frames']++;
        $this->assertInvalid([$header, ...$rows, $bad]);
        $state = WallReport::fromHeader($header);
        $state->add($rows[0]);
        self::assertTrue($this->verify([$header, $rows[0], $state->summary(4.1, false)])['complete']);
        self::assertSame(1, $this->verify([$header, $rows[0], $state->summary(4.1, false)])['exitCode']);
        self::assertFalse($this->verify([$header, $rows[0], $state->summary(1.1, true)])['complete']);
        $state = WallReport::fromHeader($header);
        for ($i = 0; $i < 3; ++$i) {
            $row = $rows[$i];
            unset($row['checks']['top']);
            $row['status'] = 'failed';
            $state->add($failed[] = $row);
        }
        self::assertSame('safety_stop', $this->verify([$header, ...$failed, $state->summary(3.1, false)])['stopReason']);
    }

    public function testRateMatchesDoNotProveQualityPairing(): void
    {
        foreach (['paired', 'missing_model', 'uncertain_time', 'other_model', 'other_reference'] as $case) {
            $soft = self::observed('software');
            $soft += Acceptance::classify($soft, 'paired');
            $hard = self::observed('hardware_required');
            $hard += Acceptance::rates($hard, $soft);
            if ($case === 'missing_model') $hard['quality']['vmaf']['status'] = 'skipped';
            if ($case === 'uncertain_time') $hard['quality']['alignment'] = 'inconclusive';
            if ($case === 'other_model') $hard['quality']['vmaf']['model'] = 'vmaf_other';
            if ($case === 'other_reference') $hard['referenceSha256'] = str_repeat('f', 64);
            $hard += Acceptance::classify($hard, 'paired');
            $hard += Acceptance::pairing($hard, $soft);
            $summary = Acceptance::summary([$soft, $hard], 'paired', 2, true);
            self::assertSame(1, $summary['ratePairs']);
            self::assertSame((int) ($case === 'paired'), $summary['qualityPairs']);
            self::assertSame($case === 'paired', $summary['modePassed']);
        }
    }

    public function testCurrentReportRechecksPacketsRatesPairingAndAdjustments(): void
    {
        $ids = ['2160/texture/h264/1/software', '2160/texture/h264/1/hardware_required'];
        $header = self::header() + ['expectedRows' => 2, 'caseIds' => $ids, 'profile' => 'paired'];
        $header['schema'] = 3;
        $header['texture'] = true;
        $soft = self::observed('software');
        $soft += Acceptance::classify($soft, 'paired');
        $hard = self::observed('hardware_required');
        $hard['checks']['top']['payloadBytes'] *= 2;
        $hard['checks']['top']['payloadBps'] *= 2;
        $adjusted = self::observed('hardware_rate_adjusted', 8000000);
        $samples = [];
        foreach (['hard', 'adjusted'] as $name) {
            $$name += Acceptance::rates($$name, $soft);
            $$name += Acceptance::classify($$name, 'paired');
            $$name += Acceptance::pairing($$name, $soft);
            $$name['quality']['eligiblePair'] = $$name['pairStatus'] === 'paired';
            $$name += Acceptance::search($$name, $samples, '2160/texture/h264/1', true);
        }
        $summary = Acceptance::summary([$soft, $hard, $adjusted], 'paired', 2, true);
        self::assertTrue($this->verify([$header, $soft, $hard, $adjusted, $summary])['modePassed']);
        $this->assertInvalid([$header, $soft, $hard, $summary]);
        $this->assertInvalid([$header, $soft, $adjusted, $hard, $summary]);
        foreach (['payloadBps', 'actualKeyframes', 'decodedFrames', 'packetTiming'] as $field) {
            $bad = $adjusted;
            $bad['checks']['top'][$field] = 123;
            try {
                $this->verify([$header, $soft, $hard, $bad, $summary]);
                self::fail('Changed track evidence was accepted.');
            } catch (\UnexpectedValueException | \TypeError $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
        $bad = $adjusted;
        $bad['quality']['eligiblePair'] = false;
        $this->assertInvalid([$header, $soft, $hard, $bad, $summary]);
    }

    private static function observed(string $mode, int $target = 16000000): array
    {
        $row = self::observation($mode);
        $hash = str_repeat('a', 64);
        $backend = $row['execution']['actualBackend'];
        $suffix = $mode === 'hardware_rate_adjusted' ? '/1' : '';
        $row += ['type' => 'observation', 'height' => 2160, 'scene' => 'texture', 'repeat' => 1, 'rate' => 16000000,
            'target' => $target, 'caseId' => '2160/texture/h264/1/'.$mode.$suffix, 'bytes' => 890, 'bps' => 2000,
            'packagedSha256' => $hash, 'referenceSha256' => $hash, 'layout' => 'shared', 'strictGopMatched' => true,
            'remainingJobs' => 1, 'remainingHardwareSlots' => 3, 'receipts' => 4];
        $row['audio'] = ['segments' => 2, 'ticks' => 170880, 'timescale' => 48000];
        $row['execution'] += ['policy' => $row['policy'], 'requestedBackend' => $backend, 'encodeMs' => 400,
            'attempts' => [['backend' => $backend, 'report' => ['status' => 'success', 'sourceSha256' => $hash,
                'elapsedMs' => ['encode' => 400], 'settings' => ['backend' => $backend,
                    'tracks' => array_map(static fn ($encoder) => compact('encoder'), $row['execution']['encoders'])],
                'artifacts' => ['receipts' => array_fill(0, 4, [])]]]]];
        $row['checks']['top'] += ['packetTiming' => self::packets(), 'timeBase' => '1/12800', 'firstDts' => 0,
            'lastDts' => 45056, 'seconds' => '3.560000'];
        $row['evidence'] = ['referenceHash' => $hash, 'codec' => 'h264', 'gop' => 80, 'fps' => 25,
            'keyframeRule' => 'expr:gte(n,n_forced*80)', 'strictHardware' => $backend === 'videotoolbox', 'threads' => 2,
            'target' => $target, 'timeBase' => '1/12800'];
        $row['quality'] += ['durationUs' => 3560000, 'startUs' => 0, 'segmentMs' => 3200, 'scaling' => 'none',
            'vmaf' => ['model' => 'vmaf_v0.6.1', 'status' => 'measured'], 'alignment' => 'neighbor_check',
            'format' => ['pixelFormat' => 'yuv420p'], 'ffmpeg' => 'fixture', 'eligiblePair' => false];
        $row['quality']['overall']['vmaf'] = ['mean' => 95];
        return $row;
    }

    public function testLegacyAdjustmentRechecksMissingAlignmentWithoutRewritingHistory(): void
    {
        $rows = [['frames' => 89, 'fps' => 25, 'segmentSeconds' => 3.2]];
        foreach (\scenarios(true, 1, false) as $case) {
            $adjust = $case['scene'] === 'static' || ($case['scene'] === 'texture' && $case['codec'] === 'h264');
            $modes = ['software', 'hardware_required', 'hardware_preferred', 'ladder', 'software_ladder'];
            if ($adjust) array_splice($modes, 2, 0, ['hardware_rate_adjusted']);
            foreach ($modes as $mode) {
                $rate = $case['rate'];
                $target = $mode === 'hardware_rate_adjusted' ? (int) round($rate / 2) : $rate;
                $first = $adjust && $mode === 'hardware_required';
                $row = $case + compact('mode', 'target') + self::observation($mode, $case['codec']);
                $top = &$row['checks']['top'];
                $top += ['firstDts' => 0, 'lastDts' => 45056, 'timeBase' => '1/12800'];
                if ($first) {
                    unset($row['aligned']);
                    $top['payloadBytes'] *= 2;
                    $top['payloadBps'] *= 2;
                }
                unset($top);
                if (in_array($mode, ['hardware_required', 'hardware_rate_adjusted'], true)) {
                    $row += ['payloadRateDelta' => $first ? 1 : 0, 'withinFivePercent' => !$first];
                }
                if ($mode === 'ladder') {
                    unset($row['aligned'], $row['timeline'], $row['checks']);
                    $row['rejected'] = 'RuntimeException';
                }
                $row['quality'] += ['durationUs' => 3560000, 'startUs' => 0, 'format' => ['format' => 'yuv420p'],
                    'vmaf' => ['status' => 'unavailable'], 'alignment' => 'timestamp_only', 'ffmpeg' => 'fixture'];
                $rows[] = $row;
            }
        }
        $file = tempnam(sys_get_temp_dir(), 'f20-legacy-');
        try {
            $data = implode("\n", array_map('json_encode', $rows))."\n";
            file_put_contents($file, $data);
            $result = \legacy($file, false);
            self::assertSame($data, file_get_contents($file));
            self::assertSame(9, $result['modes']['hardware_required']['originalAccepted']);
            self::assertSame(18, $result['modes']['hardware_required']['recheckedAccepted']);
            self::assertSame(0, $result['modes']['ladder']['recheckedAccepted']);
            self::assertNull($result['attempts']['720/static/h264'][0]['recordedAligned']);
            self::assertSame('unverified_reference_hash', $result['attempts']['720/static/h264'][1]['pairStatus']);
            [$rows[2], $rows[3]] = [$rows[3], $rows[2]];
            file_put_contents($file, implode("\n", array_map('json_encode', $rows))."\n");
            $this->expectException(\UnexpectedValueException::class);
            \legacy($file, false);
        } finally {
            unlink($file);
        }
    }

    private static function packets(): array
    {
        return array_map(static fn (int $i): array => [$i, $i, 1], range(0, 88));
    }

    private static function check(array $keys = [0, 80]): array
    {
        return SegmentAudit::evaluate(89, $keys, [80, 9], self::packets(), [true, true], [80, 9], true)
            + ['idrFrames' => $keys, 'payloadBytes' => 89, 'payloadBps' => 200];
    }

    private static function observation(string $mode, string $codec = 'h264'): array
    {
        [$policy, $ladder] = \workload($mode);
        $software = $policy === 'software';
        $encoder = $software ? ($codec === 'h264' ? 'libx264' : 'libx265') : $codec.'_videotoolbox';
        $checks = $ladder ? ['top' => self::check(), 'low' => self::check()] : ['top' => self::check()];
        $timeline = ($ladder ? ['top' => self::VIDEO, 'low' => self::VIDEO] : ['top' => self::VIDEO]) + ['en' => self::AUDIO];
        return compact('mode', 'codec', 'policy', 'checks', 'timeline') + ['expectedFrames' => 89,
            'issues' => [], 'deliveryVerified' => true, 'budgetReleased' => true, 'avAligned' => true,
            'renditionAlignmentMatched' => true, 'aligned' => true, 'audio' => ['ticks' => 170880, 'timescale' => 48000, 'segments' => 2],
            'quality' => ['frames' => 89, 'overall' => ['ssim' => ['mean' => 0.99], 'psnrDb' => ['mean' => 50]]],
            'execution' => ['status' => 'success', 'actualBackend' => $software ? 'software' : 'videotoolbox',
                'trial' => $software ? 'unattempted' : 'passed', 'fallback' => false, 'retryCount' => 0,
                'encoders' => [...array_fill(0, count($checks), $encoder), 'aac']]];
    }

    private static function wallRow(int $i): array
    {
        $ladder = (bool) ($i % 2);
        $observation = self::observation($ladder ? 'ladder' : 'hardware_required', $i >= 2 ? 'hevc' : 'h264');
        foreach ($observation['checks'] as &$track) $track['packetTiming'] = self::packets();
        unset($track);
        $receipts = $ladder ? 6 : 4;
        $observation['execution'] += ['policy' => 'hardware_required', 'requestedBackend' => 'videotoolbox', 'encodeMs' => 400,
            'attempts' => [['backend' => 'videotoolbox', 'report' => ['status' => 'success', 'elapsedMs' => ['encode' => 400],
                'settings' => ['backend' => 'videotoolbox', 'tracks' => array_map(static fn ($encoder) => compact('encoder'), $observation['execution']['encoders'])],
                'artifacts' => ['receipts' => array_fill(0, $receipts, [])]]]]];
        return ['type' => 'load', 'ladder' => $ladder, 'iteration' => $i + 1, 'elapsedSeconds' => $i + 1,
            'startSeconds' => $i, 'iterationSeconds' => 1, 'layout' => 'shared', 'status' => 'passed',
            'remainingJobs' => 1, 'remainingHardwareSlots' => 3, 'receipts' => $receipts] + $observation;
    }

    private static function header(): array
    {
        return ['type' => 'run', 'schema' => 2, 'fps' => 25, 'frames' => 89, 'segmentSeconds' => 3.2, 'depth' => 8,
            'threads' => 2, 'repeat' => 1, 'matrix' => false, 'texture' => false, 'diagnose' => false, 'stress' => false,
            'os' => 'fixture', 'cpu' => 'fixture', 'php' => 'fixture', 'ffmpeg' => 'fixture', 'ffprobe' => 'fixture',
            'strictGop' => false, 'manifest' => ['hardware' => 'videotoolbox', 'strictSoftwareFallbackDisabled' => true]];
    }

    private function verify(array $rows, bool $terminated = true): array
    {
        $file = tempnam(sys_get_temp_dir(), 'f20-test-');
        try {
            file_put_contents($file, implode("\n", array_map('json_encode', $rows)).($terminated ? "\n" : ''));
            return Acceptance::verify($file);
        } finally {
            unlink($file);
        }
    }

    private function assertInvalid(array $rows, bool $terminated = true): void
    {
        try {
            $this->verify($rows, $terminated);
            self::fail('Invalid report was accepted.');
        } catch (\UnexpectedValueException $error) {
            self::assertNotSame('', $error->getMessage());
        }
    }
}
