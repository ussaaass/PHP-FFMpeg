<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Vod;

use FFMpeg\Format\Hls\RunReport;

/** One policy execution with distinct F23 snapshots. */
final class EncodingReport implements \JsonSerializable
{
    private array $request = [];
    private array $attempts = [];
    private bool $admissionPending = false;
    private ?array $failure = null;

    /** @internal */
    public function begin(string $policy, string $backend): void
    {
        if ($this->request) throw new \LogicException('Use a fresh encoding report.');
        $this->request = ['policy' => $policy, 'requestedBackend' => $backend];
    }

    /** @internal */
    public function requestAdmission(string $backend): void
    {
        $this->admissionPending = true;
        $this->request['lastRequestedBackend'] = $backend;
    }

    /** @internal */
    public function attempt(string $backend, array $budget): RunReport
    {
        $this->admissionPending = false;
        $report = new RunReport();
        $this->attempts[] = compact('backend', 'budget', 'report');
        return $report;
    }

    /** @internal */
    public function rejected(VideoToolboxTrialFailed $error): void
    {
        $this->failure = ['reason' => 'hardware_trial_failed', 'sessionStatus' => $error->sessionStatus,
            'tracks' => $error->tracks];
    }

    public function jsonSerialize(): array
    {
        $last = $this->attempts[count($this->attempts) - 1] ?? null;
        $data = $last ? $last['report']->jsonSerialize() : [];
        $retry = count($this->attempts) > 1;
        $hardware = $this->attempts[0] ?? null;
        $first = $hardware ? $hardware['report']->jsonSerialize() : [];
        $trial = match (true) {
            !$hardware || $hardware['backend'] === 'software' => 'unattempted',
            $this->failure !== null => 'failed',
            isset($first['elapsedMs']['restore']) || isset($first['elapsedMs']['encode'])
                || ($first['failure']['stage'] ?? '') === 'restore' => 'passed',
            default => 'unknown',
        };
        $active = !$this->admissionPending && isset($data['settings']);
        return $this->request + [
            'status' => $data['status'] ?? 'failed',
            'actualBackend' => $active ? $data['settings']['backend'] : null,
            'encoders' => array_column($data['settings']['tracks'] ?? [], 'encoder'),
            'trial' => $trial, 'hardwareFailure' => $this->failure,
            'fallback' => $retry, 'retryCount' => (int) $retry,
            'encodeMs' => $data['elapsedMs']['encode'] ?? null,
            'admissionPending' => $this->admissionPending,
            'budget' => $this->admissionPending ? null : ($last['budget'] ?? null),
            'attempts' => $this->attempts,
        ];
    }
}
