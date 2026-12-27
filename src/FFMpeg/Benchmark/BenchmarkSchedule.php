<?php

declare(strict_types=1);

namespace FFMpeg\Benchmark;

/** @internal The same finite schedule consumes live batches or raw JSONL evidence. */
final class BenchmarkSchedule
{
    private array $p;
    private Admission $budget;
    private BatchEvidence $evidence;
    private int $last;
    private ?string $stop;
    private array $groups = [];
    private array $candidates = [];
    private array $counts = [];
    private BenchmarkReport $report;
    private $digest;

    public static function manifest(array $p): array
    {
        $manifest = [];
        foreach ($p['encoders'] as $encoder) {
            $phases = ['calibration' => count($p['rates']), 'warmup' => $p['warmup'], 'observation' => $p['repeat']];
            foreach ($phases as $phase => $count) {
                foreach ($phase === 'calibration' ? [1] : $p['concurrency'] as $width) {
                    for ($iteration = 1; $iteration <= $count; ++$iteration) {
                        $caseId = $encoder.'-'.$width;
                        $batchId = $caseId.'-'.$phase.'-'.$iteration;
                        $ids = [];
                        for ($slot = 1; $slot <= $width; ++$slot) $ids[] = $batchId.'-'.$slot;
                        $manifest[] = compact('caseId', 'batchId', 'encoder', 'width', 'phase', 'iteration', 'ids');
                    }
                }
            }
        }
        return $manifest;
    }

    public function __construct(private array $header)
    {
        $h = $header;
        $p = $this->p = BenchmarkPlan::validate($h['plan']);
        BatchEvidence::demand($p === $h['plan'] && $h['type'] === 'header' && $h['schema'] === 'f21/1'
            && preg_match('/^[a-f0-9]{24}$/D', $h['runId']) && date_create_immutable($h['started']) !== false
            && $h['manifest'] === self::manifest($p) && $h['phpPeakScope'] === 'process_lifetime'
            && is_int($h['probed']) && is_int($h['prepared']) && $h['probed'] >= 0 && $h['prepared'] >= $h['probed']
            && in_array($h['failure'], [null, 'probe', 'sample', 'cancelled', 'deadline'], true));
        BatchEvidence::demand($h['prepared'] <= 3700000000000 && ($h['failure'] !== 'deadline' || $h['prepared'] >= $p['deadline'] * 1000000000));
        $this->last = $h['prepared'];
        $this->stop = $h['failure'];
        $env = $h['environment'];
        $ref = $h['sample'];
        BatchEvidence::demand(($ref === null) === ($this->stop !== null) && ($env !== null || $h['probed'] === 0)
            && ($this->stop !== 'probe' || $env === null) && ($this->stop !== 'sample' || $env !== null));
        if ($env !== null) {
            BatchEvidence::demand($h['rssSource'] === match ($env['os']) { 'Darwin' => 'ps-kib', 'Linux' => 'proc-kib', default => null }
                && preg_match('/^ffmpeg version (\S+)/', $env['ffmpeg'], $version) && str_starts_with($env['ffprobe'], 'ffprobe version ')
                && preg_match('/^[a-f0-9]{64}$/D', $env['buildHash']) && array_keys($env['trials']) === $p['encoders']
                && is_array($env['capacity']) && is_array($env['features']) && is_string($env['php']));
            foreach (['logical', 'physical', 'affinity'] as $key) {
                $n = $env['capacity'][$key];
                BatchEvidence::demand($n === null || is_int($n) && $n > 0 && $n <= 1048576);
            }
            BatchEvidence::demand($env['capacity']['quota'] === null || QualityEvidence::number($env['capacity']['quota'], 1e-9, 1048576));
            BatchEvidence::demand($env['memoryLimit'] === null || is_int($env['memoryLimit']) && $env['memoryLimit'] > 0);
            foreach ($env['trials'] as $name => $depths) {
                foreach ([8, 10] as $depth) {
                    $t = $depths[$depth];
                    $passed = $t['status'] === 'passed';
                    $unsupported = $t['listed'] && $depth === 10 && $name === 'h264_videotoolbox';
                    BatchEvidence::demand($t['vodVerified'] === false && $t['deviceSelection'] === 'default'
                        && is_bool($t['encoded']) && $t['readback'] === $passed
                        && ($t['parameters'] === 'verified') === $passed
                        && ($t['status'] === 'unsupported') === $unsupported
                        && (!$passed || (is_int($t['bytes']) && $t['bytes'] > 0 && !isset($t['reason'])))
                        && ($t['status'] !== 'failed' || in_array($t['stage'], ['encode', 'readback'], true)));
                    BatchEvidence::demand($t['depth'] === $depth && is_bool($t['listed']) && ($t['status'] === 'missing') === !$t['listed']
                        && in_array($t['status'], ['passed', 'missing', 'failed', 'unsupported'], true)
                        && ($t['status'] !== 'passed' || ($t['encoded'] === true && $t['readback'] === true && $t['parameters'] === 'verified')));
                }
            }
        }
        if ($ref !== null) {
            BatchEvidence::demand(array_intersect_key($ref, BenchmarkHost::recipe($p)) === BenchmarkHost::recipe($p)
                && preg_match('/^[a-f0-9]{64}$/D', $ref['sha256']) && $ref['media']['bytes'] <= $p['diskMiB'] * 1048576);
            BenchmarkHost::checkMedia($ref['media'], $p, 'h264');
            $this->budget = new Admission($p, $env, $ref['media']['bytes']);
            $this->evidence = new BatchEvidence($p, $version[1], $ref);
        }
        $this->report = new BenchmarkReport();
        $this->digest = hash_init('sha256');
        $this->record($h);
    }

    private function record(array $row, ?callable $read = null): void
    {
        $line = BenchmarkReport::line($row);
        if ($read && BenchmarkReport::line($read()) !== $line) throw new \UnexpectedValueException('Summary mismatch.');
        hash_update($this->digest, $line);
        $this->report->append($row);
    }

    private function reason(string $encoder, array $ids, ?int $rate): ?string
    {
        if ($this->stop) return $this->stop;
        $trial = $this->header['environment']['trials'][$encoder][8];
        if (!$trial['listed']) return 'unsupported';
        if ($trial['status'] !== 'passed') return 'unavailable';
        if ($rate === null) return 'no_match';
        if (!$this->budget->acquire($encoder, $ids)) return 'budget';
        $this->budget->release();
        return null;
    }

    private function round(array $job, ?int $rate, ?callable $read, ?BatchRunner $runner, ?BenchmarkHost $host): array
    {
        $encoder = $job['encoder'];
        $ids = $job['ids'];
        $reason = $this->reason($encoder, $ids, $rate);
        $request = isset($this->budget) ? $this->budget->request($encoder) : null;
        $settings = $rate && $request ? EncodeBatch::settings($this->p, $encoder, $rate, $request['resources']['stagingBytes']) : null;
        $row = ['type' => $job['phase'], 'runId' => $this->header['runId'], 'sourceHash' => $this->header['sample']['sha256'] ?? null]
            + $job + compact('request', 'settings');
        $saved = $read ? $read() : null;
        $raw = null;
        if ($reason === null) {
            $raw = $read ? $saved['raw'] : $runner->measure($settings, $ids);
            $result = $this->evidence->analyze($raw, $ids, $settings, $this->last, $read ? 3700000000000 : $host->now());
            $this->last = $raw['closed'];
            $this->stop = $raw['stop'];
        } else {
            $result = ['status' => 'skipped', 'reason' => $reason, 'observations' => array_fill_keys($ids, ['status' => 'skipped', 'reason' => $reason]),
                'spanNs' => 0, 'goodFrames' => 0, 'aggregateFps' => null, 'peak' => 0, 'concurrentRssBytes' => null,
                'effectiveWidth' => null, 'cpuPercent' => null];
        }
        $row += compact('raw', 'result');
        if ($read) BatchEvidence::demand(BenchmarkReport::line($row) === BenchmarkReport::line($saved));
        $this->record($row);
        $this->counts[$result['status']] = ($this->counts[$result['status']] ?? 0) + 1;
        return $result;
    }

    public function evaluate(?callable $read, ?BenchmarkHost $host = null): BenchmarkReport
    {
        $p = $this->p;
        $runner = $host && isset($this->budget) ? new BatchRunner($host, $p, $this->budget) : null;
        $good = true;
        foreach ($this->header['manifest'] as $job) {
            $encoder = $job['encoder'];
            $case = $job['caseId'];
            $index = $job['iteration'] - 1;
            if ($job['phase'] === 'calibration') {
                $rate = $p['rates'][$index];
                $round = $this->round($job, $rate, $read, $runner, $host);
                $obs = $round['observations'][$job['ids'][0]];
                if ($round['status'] === 'passed') {
                    $distance = $p['mode'] === 'rate' ? abs($obs['payloadBps'] - $p['bitrate']) : abs($obs[$p['metric']] - $p['target']);
                    if ($distance < ($this->candidates[$encoder]['distance'] ?? INF)) {
                        $this->candidates[$encoder] = compact('distance', 'rate', 'index');
                    }
                } elseif ($obs['status'] !== 'rejected') {
                    $good = false;
                }
                continue;
            }
            $rate = $p['mode'] === 'fixed' ? $p['bitrate'] : ($this->candidates[$encoder]['rate'] ?? null);
            $round = $this->round($job, $rate, $read, $runner, $host);
            $this->groups[$case][$job['phase']][] = $round;
            if ($round['status'] !== 'passed') $good = false;
        }
        $accepted = 0;
        $results = [];
        foreach ($p['encoders'] as $encoder) {
            $baseline = null;
            $summaries = [];
            foreach ($p['concurrency'] as $width) {
                $case = $encoder.'-'.$width;
                $group = $this->groups[$case];
                $valid = true;
                foreach (array_merge($group['warmup'] ?? [], $group['observation']) as $r) {
                    if ($r['status'] !== 'passed') $valid = false;
                }
                $stats = BenchmarkStatistics::group($group['observation'], $width, null);
                if ($valid && $width === 1) $baseline = $stats['weightedFps'];
                $summaries[$width] = [$valid, $stats];
            }
            foreach ($summaries as $width => [$valid, $stats]) {
                $case = $encoder.'-'.$width;
                if ($valid && $baseline) {
                    $stats['speedup'] = $stats['weightedFps'] / $baseline;
                    $stats['efficiency'] = $stats['speedup'] / $width;
                }
                if ($valid) ++$accepted;
                $results[$case] = ['accepted' => $valid, 'selected' => $this->candidates[$encoder] ?? null, 'stats' => $stats];
                $this->record(['type' => 'group_summary', 'caseId' => $case] + $results[$case], $read);
            }
        }
        $tail = $read ? $read() : ['elapsedNs' => $host->now(), 'phpPeakBytes' => memory_get_peak_usage(true)];
        BatchEvidence::demand(is_int($tail['elapsedNs']) && $tail['elapsedNs'] >= $this->last && $tail['elapsedNs'] <= 3700000000000
            && is_int($tail['phpPeakBytes']) && $tail['phpPeakBytes'] > 0);
        $summary = ['type' => 'summary', 'runId' => $this->header['runId'], 'jobs' => BenchmarkPlan::jobs($p),
            'batches' => $this->counts, 'groups' => count($results), 'accepted' => $accepted, 'stop' => $this->stop,
            'elapsedNs' => $tail['elapsedNs'], 'phpPeakBytes' => $tail['phpPeakBytes'], 'exitCode' => $good && !$this->stop ? 0 : 1,
            'sha256' => hash_final($this->digest)];
        if ($read) BatchEvidence::demand(BenchmarkReport::line($tail) === BenchmarkReport::line($summary));
        $this->report->append($summary);
        return $this->report;
    }
}
