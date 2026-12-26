<?php

declare(strict_types=1);

namespace FFMpeg\Benchmark;

final class EncoderBenchmark
{
    public function run(BenchmarkPlan $plan, ?callable $cancel = null): BenchmarkReport
    {
        $p = $plan->options();
        $host = new BenchmarkHost($p, $cancel ? \Closure::fromCallable($cancel) : null);
        try {
            $runId = bin2hex(random_bytes(12));
            $started = gmdate('c');
            $environment = $sample = $failure = null;
            $probed = 0;
            $stage = 'probe';
            try {
                $environment = $host->environment();
                $probed = $host->now();
                $stage = 'sample';
                $sample = $host->prepare($plan->source());
            } catch (\Throwable $e) {
                $failure = $host->stopReason() ?? $stage;
            }
            $prepared = $host->now();
            $header = ['type' => 'header', 'schema' => 'f21/1', 'plan' => $p, 'manifest' => BenchmarkSchedule::manifest($p),
                'rssSource' => ResourceSampler::source(), 'phpPeakScope' => 'process_lifetime']
                + compact('runId', 'started', 'environment', 'sample', 'failure', 'probed', 'prepared');
            return (new BenchmarkSchedule($header))->evaluate(null, $host);
        } finally {
            $host->close();
        }
    }
}
