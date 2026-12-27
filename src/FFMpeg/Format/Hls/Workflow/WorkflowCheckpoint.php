<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Workflow;

/** Local, single-writer workflow. Keep the authentication key outside the store. */
final class WorkflowCheckpoint
{
    private string $directory;
    private ?WorkflowControl $control = null;
    private const MAX_BYTES = 16777216;
    private string $job;
    private array $state = [];
    private $lock;
    private ?WorkflowPublication $publication = null;

    public function __construct(string $root, string $jobId, private string $key)
    {
        if ($jobId === '' || strlen($jobId) > 256 || strlen($key) < 32 || is_link($root)
            || !is_dir($root) || (fileperms($root) & 0077) !== 0 || !realpath($root)) {
            throw new \InvalidArgumentException('Private local root, job identity and authentication key required.');
        }
        $this->job = hash('sha256', $jobId);
        $this->directory = realpath($root).'/'.$this->job;
    }

    public function __debugInfo(): array { return ['job' => $this->job]; }

    public function __serialize(): array
    {
        throw new \LogicException('Reopen checkpoints with application credentials.');
    }

    public function status(): ?array
    {
        clearstatcache();
        $file = $this->directory.'/state.json';
        self::check(!is_link($this->directory) && !is_link($file));
        if (!file_exists($file)) return null;
        self::check(is_file($file) && filetype($file) === 'file' && filesize($file) <= self::MAX_BYTES);
        $data = file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
        self::check(is_string($data) && strlen($data) <= self::MAX_BYTES);
        $parts = explode("\n", $data, 2);
        self::check(count($parts) === 2 && hash_equals(hash_hmac('sha256', $parts[1], $this->key), $parts[0]));
        $s = json_decode($parts[1], true, 24, JSON_THROW_ON_ERROR);
        self::check(is_array($s) && ($s['schema'] ?? null) === 'f24/1' && ($s['job'] ?? null) === $this->job
            && is_int($s['revision'] ?? null) && $s['revision'] > 0 && is_array($s['history'] ?? null)
            && is_int($s['attempt'] ?? null) && $s['attempt'] === count($s['history']) + 1 && $s['attempt'] <= 128
            && in_array($s['status'] ?? null, ['running', 'failed', 'publishing', 'completed', 'paused', 'timed_out', 'cancelled'], true)
            && is_string($s['run'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $s['run'])
            && is_array($s['tracks'] ?? null) && count($s['tracks']) <= 16);
        return $s;
    }

    /** @internal */
    public static function check(bool $ok): void
    {
        if (!$ok) throw new \RuntimeException('Workflow checkpoint conflict or invalid evidence.');
    }

    /** Preview authenticated private copies. Unknown entries are never traversed. */
    public function previewCleanup(): array { return $this->dispose(null); }

    public function cleanup(): array { return $this->dispose('release'); }

    public function abandon(): array { return $this->dispose('abandon'); }

    private function dispose(?string $action): array
    {
        clearstatcache();
        $lock = $this->directory.'/lock';
        self::check(!$this->lock && !is_link($this->directory) && !is_link($lock)
            && is_file($lock) && stat($lock)['nlink'] === 1);
        $handle = fopen($lock, 'r+be');
        self::check((bool) $handle);
        try {
            self::check(flock($handle, LOCK_EX | LOCK_NB));
            $state = $this->status();
            self::check($state !== null && $state['status'] !== 'publishing');
            $mode = $state['status'] === 'completed' ? 'release' : 'abandon';
            self::check(($action === null || $action === $mode) && ($state['disposal'] ?? $mode) === $mode);
            $plan = [];
            $retained = [];
            $known = ['.', '..', 'lock', 'state.json'];
            foreach ($state['tracks'] as $track => $entry) {
                $generation = $entry['generation'] ?? '';
                self::check(preg_match('/^v[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $track)
                    && preg_match('/^[a-f0-9]{32}$/D', $generation) && !in_array($generation, $known, true)
                    && ($entry['validated'] ?? false) === true);
                $known[] = $generation;
                $base = $this->directory.'/'.$generation;
                $dir = $base.'/'.$track;
                foreach ([$base, $dir] as $path) {
                    self::check(!is_link($path) && (!file_exists($path) || is_dir($path)));
                }
                $files = $entry['inventory']['files'] ?? [];
                self::check(count($files) >= 3 && count($files) <= 4098);
                if (is_dir($base)) {
                    foreach (array_diff(scandir($base), ['.', '..', $track]) as $unknown) {
                        $retained[] = $generation.'/'.$unknown;
                    }
                }
                $names = ['.', '..'];
                foreach ($files as $index => $file) {
                    $name = ['index.m3u8', 'init_'.substr($track, 1).'.mp4'][$index] ?? sprintf('segment_%05d.m4s', $index - 2);
                    self::check($file['path'] === $track.'/'.$name);
                    $names[] = $name;
                    $relative = $generation.'/'.$file['path'];
                    $path = $this->directory.'/'.$relative;
                    self::check(!is_link($path));
                    if (!file_exists($path)) continue;
                    self::check(is_file($path) && stat($path)['nlink'] === 1 && filesize($path) === $file['bytes']
                        && \FFMpeg\Format\Hls\RunReport::fingerprint($path) === $file['sha256']);
                    $plan[$relative] = $file['bytes'];
                }
                if (is_dir($dir)) {
                    foreach (array_diff(scandir($dir), $names) as $unknown) {
                        $retained[] = $generation.'/'.$track.'/'.$unknown;
                    }
                }
            }
            $retained = array_merge($retained, array_diff(scandir($this->directory), $known));
            $deleted = $failed = [];
            if ($action !== null) {
                if (!isset($state['disposal'])) {
                    $this->state = $state;
                    $this->save($state['status'], $state['stage'], ['disposal' => $mode, 'reason' => $state['reason'] ?? null]);
                }
                foreach ($plan as $relative => $bytes) {
                    if (@unlink($this->directory.'/'.$relative)) $deleted[] = $relative;
                    else $failed[] = $relative;
                }
            }
            return ['mode' => $mode, 'files' => $plan, 'bytes' => array_sum($plan),
                'deleted' => $deleted, 'failed' => $failed, 'retained' => $retained];
        } finally {
            fclose($handle);
        }
    }

    /** @internal */
    public function begin(array $identity, bool $resume, ?WorkflowControl $control = null, ?WorkflowPublication $publication = null,
        ?\Closure $validateCompleted = null): void
    {
        self::check(!$this->lock && !is_link($this->directory));
        if (!is_dir($this->directory)) self::check(!$resume && mkdir($this->directory, 0700));
        $path = $this->directory.'/lock';
        self::check(!is_link($path) && (!file_exists($path) || is_file($path)));
        $lock = fopen($path, 'c+be');
        self::check($lock && flock($lock, LOCK_EX | LOCK_NB));
        try {
            $old = $this->status();
            self::check($resume === ($old !== null));
            self::check(!isset($old['disposal']));
            if ($old && in_array($old['status'], ['publishing', 'completed'], true)) {
                self::check($publication !== null && $old['identity'] === $identity && isset($old['publication']));
                if ($old['status'] === 'completed') {
                    $publication->commit($old, $validateCompleted);
                    throw new \RuntimeException('Workflow already completed and verified.');
                }
                $this->state = $old;
                $this->control = $control;
                $this->publication = $publication;
                $this->lock = $lock;
                return;
            }
            $publication?->requireVacant();
            $this->publication = $publication;
            $history = [];
            if ($old) {
                self::check(in_array($old['status'], ['failed', 'running', 'paused', 'timed_out', 'cancelled'], true) && $old['identity'] === $identity && $old['attempt'] < 128);
                $ids = array_map(static fn ($r) => 'v'.$r[0], $identity['tracks']);
                self::check(array_keys($old['tracks']) === array_slice($ids, 0, count($old['tracks'])));
                $history = $old['history'];
                $history[] = array_intersect_key($old, array_flip(['run', 'attempt', 'status', 'stage', 'reason', 'updated']));
            }
            $this->state = ['schema' => 'f24/1', 'job' => $this->job, 'identity' => $identity,
                'created' => $old['created'] ?? time(), 'revision' => $old['revision'] ?? 0, 'history' => $history,
                'run' => bin2hex(random_bytes(16)), 'attempt' => count($history) + 1, 'tracks' => $old['tracks'] ?? [], 'reused' => []];
            $this->control = $control;
            $this->lock = $lock;
            $this->save('running', 'verify');
        } catch (\Throwable $e) {
            fclose($lock);
            $this->publication = null;
            $this->control = null;
            $this->lock = null;
            throw $e;
        }
    }

    /** @internal */
    public function finish(bool $success): void
    {
        try {
            if ($success) {
                self::check($this->state['status'] === 'publishing');
                if ($this->publication) {
                    self::check($this->status() === $this->state);
                    $this->publication->commit($this->state);
                }
                $this->save('completed', 'complete');
            } elseif ($this->state['status'] === 'running') {
                $this->save($this->control?->outcome() ?? 'failed', $this->state['stage']);
            }
        } finally {
            fclose($this->lock);
            $this->publication = null;
            $this->control = null;
            $this->lock = null;
        }
    }

    /** @internal The signed intent is written only after the runner's joint media validation. */
    public function publish(string $stage, ?WorkflowMediaCoverage $coverage = null): void
    {
        self::check($this->lock && $this->publication && $this->state['status'] === 'running');
        $intent = $this->publication->prepare($stage, $this->state, $this->control);
        if ($coverage !== null) $intent['coverage'] = $coverage->evidence($this->state, $intent);
        $this->control->guard(true);
        $this->save('publishing', 'publish', ['publication' => $intent]);
        $this->reconcile();
    }

    /** @internal Continue the original commit, not another encoding attempt. */
    public function reconcile(?\Closure $validate = null): void
    {
        self::check($this->lock && $this->publication && $this->state['status'] === 'publishing');
        self::check($this->status() === $this->state);
        $this->publication->commit($this->state, $validate);
        if ($this->state['stage'] !== 'published') $this->save('publishing', 'published');
    }

    /** @internal */
    public function stage(string $stage): void
    {
        self::check($this->lock && $this->state['status'] === 'running');
        $this->control?->guard(!str_starts_with($stage, 'validate:'));
        self::check($stage !== 'publish' || !$this->publication);
        $this->save($stage === 'publish' ? 'publishing' : 'running', $stage);
    }

    /** @internal Returns the signed variant line only after checking all local bytes. */
    public function restore(string $id, string $stage): ?array
    {
        self::check($this->lock && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $id));
        $entry = $this->state['tracks']['v'.$id] ?? null;
        if ($entry === null) return null;
        self::check(is_array($entry) && isset($entry['generation'], $entry['inventory'], $entry['media'], $entry['variant'], $entry['validated'], $entry['attempt'])
            && is_int($entry['attempt']) && $entry['attempt'] > 0 && $entry['attempt'] < $this->state['attempt']);
        self::check(is_string($entry['generation']) && preg_match('/^[a-f0-9]{32}$/D', $entry['generation']));
        $base = $this->directory.'/'.$entry['generation'];
        $inventory = RenditionFiles::inspect($base, $id, $this->control);
        self::check($entry['inventory'] === $inventory && $entry['validated'] === true);
        RenditionFiles::transfer($base, $stage, $id, $inventory, $this->control);
        return $entry;
    }

    /** @internal */
    public function accept(string $id, string $stage, string $variant, array $media, bool $reused, ?array $verifiedInventory = null): void
    {
        self::check($this->lock && $this->state['status'] === 'running' && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $id));
        $inventory = RenditionFiles::inspect($stage, $id, $this->control);
        self::check($verifiedInventory === null || $inventory === $verifiedInventory);
        $index = 'v'.$id;
        if ($reused) {
            $entry = $this->state['tracks'][$index];
            self::check($entry['media'] === $media && $entry['variant'] === $variant && $entry['inventory'] === $inventory);
            $this->state['reused'][] = $id;
        } else {
            $generation = bin2hex(random_bytes(16));
            $base = $this->directory.'/'.$generation;
            self::check(mkdir($base, 0700));
            RenditionFiles::transfer($stage, $base, $id, $inventory, $this->control);
            $this->state['tracks'][$index] = compact('generation', 'inventory', 'variant', 'media') + ['validated' => true, 'attempt' => $this->state['attempt']];
        }
        $this->control?->guard();
        $this->save('running', 'validated:'.$id);
    }

    private function save(string $status, string $stage, array $fields = []): void
    {
        $reason = $this->control?->reason() ?? ($status === 'failed' ? 'stage_failed' : null);
        $next = ['status' => $status, 'stage' => $stage, 'updated' => time(),
            'reason' => $fields['reason'] ?? $reason] + $fields + $this->state;
        ++$next['revision'];
        $json = json_encode($next, JSON_THROW_ON_ERROR, 24);
        $bytes = hash_hmac('sha256', $json, $this->key)."\n".$json;
        self::check(strlen($bytes) <= self::MAX_BYTES);
        $tmp = $this->directory.'/write-'.bin2hex(random_bytes(12));
        $stream = fopen($tmp, 'xb');
        self::check((bool) $stream);
        try {
            self::check(fwrite($stream, $bytes) === strlen($bytes) && fflush($stream));
            if (function_exists('fsync')) self::check(fsync($stream));
            self::check(fclose($stream) && rename($tmp, $this->directory.'/state.json'));
            $this->state = $next;
            if ($status !== 'running' || $stage !== 'verify') $this->control?->event($next);
        } finally {
            if (is_resource($stream)) fclose($stream);
            if (is_file($tmp)) unlink($tmp);
        }
    }
}
