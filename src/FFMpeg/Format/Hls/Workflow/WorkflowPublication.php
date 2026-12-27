<?php

declare(strict_types=1);

namespace FFMpeg\Format\Hls\Workflow;

use FFMpeg\Format\Hls\RunReport;

/** @internal Cooperative local writers share a permanent sibling lock, never a PID or a checkpoint root. */
final class WorkflowPublication
{
    private string $target;
    private $lock;

    public function __construct(string $target)
    {
        clearstatcache(true);
        $parent = realpath(dirname($target));
        $name = basename($target);
        WorkflowCheckpoint::check($parent !== false && is_dir($parent) && $name !== '' && !str_starts_with(strtolower($name), '.f24-lock-'));
        $this->target = $parent.'/'.$name;
        $file = $parent.'/.f24-lock-'.$name;
        WorkflowCheckpoint::check(!is_link($file) && (!file_exists($file) || is_file($file)));
        $lock = @fopen($file, 'c+be');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock) fclose($lock);
            throw new \RuntimeException('Workflow publication target unavailable.');
        }
        $this->lock = $lock;
    }

    public function release(): void
    {
        if (is_resource($this->lock)) fclose($this->lock);
    }

    public function target(): string { return $this->target; }

    public function requireVacant(): void
    {
        clearstatcache(true);
        WorkflowCheckpoint::check(is_resource($this->lock) && !file_exists($this->target) && !is_link($this->target));
    }

    private function stage(string $nonce): string
    {
        WorkflowCheckpoint::check((bool) preg_match('/^[a-f0-9]{16}$/D', $nonce));
        return dirname($this->target).'/.'.basename($this->target).'.clear-'.$nonce;
    }

    /** The trusted inventory was saved after per-track validation. Bind it to this exact directory and master. */
    private function proof(string $base, array $state, ?WorkflowControl $control): array
    {
        clearstatcache(true);
        WorkflowCheckpoint::check(!is_link($base) && is_dir($base));
        $stat = stat($base);
        $master = $base.'/master.m3u8';
        WorkflowCheckpoint::check(!is_link($master) && is_file($master) && filetype($master) === 'file'
            && stat($master)['nlink'] === 1 && filesize($master) > 0 && filesize($master) <= 131072);
        $names = ['.', '..', 'master.m3u8'];
        foreach ($state['identity']['tracks'] as [$id]) {
            WorkflowCheckpoint::check((bool) preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $id));
            $entry = $state['tracks']['v'.$id] ?? null;
            WorkflowCheckpoint::check(($entry['validated'] ?? false) === true
                && RenditionFiles::inspect($base, $id, $control) === $entry['inventory']);
            $names[] = 'v'.$id;
        }
        sort($names, SORT_STRING);
        WorkflowCheckpoint::check(scandir($base) === $names);
        return ['device' => $stat['dev'], 'inode' => $stat['ino'], 'masterInode' => fileinode($master),
            'masterBytes' => filesize($master), 'masterSha256' => RunReport::fingerprint($master)];
    }

    public function prepare(string $stage, array $state, WorkflowControl $control): array
    {
        $this->requireVacant();
        $nonce = substr($stage, -16);
        WorkflowCheckpoint::check($stage === $this->stage($nonce));
        return ['nonce' => $nonce, 'plan' => $state['identity']['plan'], 'job' => $state['job'], 'run' => $state['run'],
            'proof' => $this->proof($stage, $state, $control)];
    }

    /** Publishing is past the last cancellation boundary. Never replace even an empty foreign directory. */
    public function commit(array $state, ?\Closure $validate = null): void
    {
        clearstatcache(true);
        $intent = $state['publication'] ?? null;
        WorkflowCheckpoint::check(is_resource($this->lock) && is_array($intent) && $intent['plan'] === $state['identity']['plan']
            && $intent['job'] === $state['job'] && $intent['run'] === $state['run'] && is_string($intent['nonce']));
        $stage = $this->stage($intent['nonce']);
        $targetExists = file_exists($this->target) || is_link($this->target);
        if (!$targetExists) {
            WorkflowCheckpoint::check($state['status'] === 'publishing' && $state['stage'] === 'publish'
                && $intent['proof'] === $this->proof($stage, $state, null));
            if ($validate) {
                $validate($stage, $state);
                WorkflowCheckpoint::check($intent['proof'] === $this->proof($stage, $state, null));
            }
            $this->requireVacant();
            WorkflowCheckpoint::check(@rename($stage, $this->target));
        }
        clearstatcache(true);
        WorkflowCheckpoint::check(!file_exists($stage) && !is_link($stage) && $intent['proof'] === $this->proof($this->target, $state, null));
        if ($validate && $targetExists) $validate($this->target, $state);
    }
}
