<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Storage;

use FFMpeg\Storage\{ObjectReceipt, ObjectStorage, ObjectTarget, PartPage, StoredPart, UploadException};

/** Persistent local service double: bytes and request log survive client process exits. */
final class FileObjectStorage implements ObjectStorage
{
    private int $heads = 0;
    private int $reads = 0;

    public function __construct(private string $root, private string $fault = '', private string $scope = 'fixture')
    {
    }

    public function identity(): string { return $this->scope; }

    public function initiate(ObjectTarget $target, string $marker): string
    {
        $this->log('create');
        $id = bin2hex(random_bytes(12));
        mkdir($this->root.'/'.$id, 0700);
        file_put_contents($this->root.'/'.$id.'/marker', $marker);
        if ($this->fault === 'create-lost') {
            throw new UploadException('transport_error', 'initiate', true);
        }
        return $id;
    }

    public function uploadPart(ObjectTarget $target, string $uploadId, int $number, $body, int $bytes, string $sha256): string
    {
        $this->log('part', $number, $bytes);
        if ($this->fault === 'fail-'.$number) {
            throw new UploadException('transport_error', 'part', true);
        }
        $path = $this->session($uploadId).'/'.$number;
        $this->store($path, $body, $bytes, $sha256);
        if ($this->fault === 'exit-'.$number) {
            exit(73);
        }
        if ($this->fault === 'mutate' && $number === 2) {
            $source = fopen(dirname($this->root).'/input', 'r+b');
            fwrite($source, 'changed!');
            fclose($source);
        }
        if ($this->fault === 'lock' && $number === 1) {
            // Explicit pipe handshake; the subprocess holds the production task lock here.
            fwrite(STDERR, "locked\n");
            fflush(STDERR);
            fgets(STDIN);
        }
        return self::tag($path);
    }

    public function listParts(ObjectTarget $target, string $uploadId, ?int $after): PartPage
    {
        $this->log('list', $after);
        $parts = [];
        foreach (glob($this->session($uploadId).'/[0-9]*') as $file) {
            $number = (int) basename($file);
            if ($number > ($after ?? 0)) {
                $parts[$number] = new StoredPart($number, filesize($file), self::tag($file), hash_file('sha256', $file));
            }
        }
        ksort($parts, SORT_NUMERIC);
        $page = array_values(array_slice($parts, 0, 2, true));
        $next = count($parts) > 2 ? $page[1]->number() : null;
        return new PartPage(array_reverse($page), $next);
    }

    public function complete(ObjectTarget $target, string $uploadId, array $parts): void
    {
        $this->log('complete');
        if ($this->fault === 'before-complete') {
            exit(74);
        }
        if ($this->fault === 'race-commit') {
            $foreign = tmpfile();
            fwrite($foreign, 'winner');
            $this->create($target, $foreign, 'foreign');
            fclose($foreign);
        }
        $session = $this->session($uploadId);
        $stage = tmpfile();
        try {
            foreach ($parts as $i => $part) {
                $path = $session.'/'.($i + 1);
                if ($part->number() !== $i + 1 || self::tag($path) !== $part->etag()) {
                    throw new \LogicException('Fixture received an invalid completion list.');
                }
                $input = fopen($path, 'rb');
                stream_copy_to_stream($input, $stage);
                fclose($input);
            }
            $this->create($target, $stage, file_get_contents($session.'/marker'));
        } finally {
            fclose($stage);
        }
        foreach (glob($session.'/*') as $file) {
            unlink($file);
        }
        rmdir($session);
        if ($this->fault === 'complete-lost') {
            throw new UploadException('transport_error', 'complete', true);
        }
        if ($this->fault === 'exit-complete') {
            exit(75);
        }
        if ($this->fault === 'corrupt') {
            $output = fopen($this->object($target).'/data', 'r+b');
            fwrite($output, 'corrupt!');
            fclose($output);
        }
    }

    public function put(ObjectTarget $target, $body, int $bytes, string $sha256, string $marker): void
    {
        $this->log('put', null, $bytes);
        $this->create($target, $body, $marker);
        if ($this->fault === 'put-lost') {
            throw new UploadException('transport_error', 'put', true);
        }
    }

    public function head(ObjectTarget $target): ?ObjectReceipt
    {
        $this->log('head');
        ++$this->heads;
        if ($this->fault === 'exit-before-final-head' && $this->reads > 0) {
            exit(79);
        }
        if ($this->fault === 'missing' || ($this->fault === 'final-missing' && $this->heads === 3)) {
            return null;
        }
        return $this->receipt($target);
    }

    private function receipt(ObjectTarget $target): ?ObjectReceipt
    {
        $path = $this->object($target);
        $version = match (true) {
            str_starts_with($this->fault, 'version-') => substr($this->fault, 8),
            $this->fault === 'short-100' => '100',
            $this->fault === 'short-absent' => null,
            $this->fault === 'final-version' && $this->heads === 3 => '01',
            default => '1',
        };
        return is_dir($path) ? new ObjectReceipt(filesize($path.'/data') + (int) ($this->fault === 'length-swap'),
            $this->fault === 'etag-swap' ? '"other"' : self::tag($path.'/data'), $version,
            $this->fault === 'marker-swap' ? 'other' : file_get_contents($path.'/marker')) : null;
    }

    public function read(ObjectTarget $target, ObjectReceipt $expected, \Closure $consume): ObjectReceipt
    {
        if ($this->fault === 'exit-before-get') {
            exit(77);
        }
        $this->log('read');
        ++$this->reads;
        $actual = $this->receipt($target);
        if (!$expected->matches($actual)) {
            throw new UploadException('conflict', 'verify');
        }
        $body = fopen($this->object($target).'/data', 'rb');
        try {
            if ($this->fault === 'exit-in-get') {
                $consume(fread($body, 7));
                exit(78);
            }
            if (in_array($this->fault, ['short', 'short-100', 'short-absent'], true) || (in_array($this->fault, ['short-twice', 'short-then-version', 'short-then-corrupt'], true)
                && $this->reads <= ($this->fault === 'short-twice' ? 2 : 1))) {
                $consume(fread($body, $this->reads === 1 ? 7 : 11));
                return $actual;
            }
            while (!feof($body)) {
                $chunk = fread($body, 65536);
                if (in_array($this->fault, ['short-then-corrupt', 'read-corrupt'], true) && ftell($body) === strlen($chunk)) {
                    $chunk[0] = ~$chunk[0];
                }
                $consume($chunk);
            }
            if ($this->fault === 'oversize') {
                $consume('!');
            }
        } finally {
            fclose($body);
        }
        if ($this->fault === 'returned-version' || $this->fault === 'short-then-version') {
            return new ObjectReceipt($actual->bytes(), $actual->etag(), '01', $actual->marker());
        }
        return $actual;
    }

    public function object(ObjectTarget $target): string
    {
        return $this->root.'/object-'.hash('sha256', $target->bucket().'/'.$target->key());
    }

    private function session(string $id): string
    {
        $path = $this->root.'/'.$id;
        if (!is_dir($path)) {
            throw new UploadException('missing_upload', 'list');
        }
        return $path;
    }

    private function create(ObjectTarget $target, $body, string $marker): void
    {
        $path = $this->object($target);
        if (!@mkdir($path, 0700)) {
            throw new UploadException('conflict', 'commit');
        }
        rewind($body);
        $this->store($path.'/data', $body);
        file_put_contents($path.'/marker', $marker);
    }

    private function store(string $path, $body, ?int $bytes = null, ?string $sha256 = null): void
    {
        $output = fopen($path, 'wb');
        $written = stream_copy_to_stream($body, $output);
        fclose($output);
        if ($bytes !== null && ($written !== $bytes || hash_file('sha256', $path) !== $sha256)) {
            throw new \LogicException('Fixture received bytes that do not match the submitted part digest.');
        }
    }

    private static function tag(string $path): string
    {
        return '"opaque-'.substr(hash_file('sha256', $path), 0, 29).'"';
    }

    private function log(string $op, ?int $number = null, ?int $bytes = null): void
    {
        file_put_contents($this->root.'/requests', json_encode([$op, $number, $bytes])."\n", FILE_APPEND | LOCK_EX);
    }
}
