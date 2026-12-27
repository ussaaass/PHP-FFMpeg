<?php

declare(strict_types=1);

namespace FFMpeg\Metadata;

use FFMpeg\Exception\RuntimeException;

/** @internal Private probe material: never attach this to a public result. */
final class RemuxPlan
{
    private const FORMATS = [
        'mp4' => 'mov,mp4,m4a,3gp,3g2,mj2', 'm4a' => 'mov,mp4,m4a,3gp,3g2,mj2',
        'mov' => 'mov,mp4,m4a,3gp,3g2,mj2', 'mkv' => 'matroska,webm', 'webm' => 'matroska,webm',
        'mp3' => 'mp3', 'flac' => 'flac', 'wav' => 'wav', 'ogg' => 'ogg', 'opus' => 'ogg',
    ];
    private const CODECS = [
        'video' => ['h264', 'hevc', 'vp9', 'av1'],
        'audio' => ['aac', 'mp3', 'opus', 'vorbis', 'flac', 'pcm_s16le', 'pcm_s24le', 'pcm_s32le'],
        'subtitle' => ['mov_text', 'subrip', 'webvtt'],
    ];

    public array $streams = [];
    public array $tags = [];
    public array $chapters;
    public array $summary;
    private string $extension;

    public function __construct(string $file, public array $input, MetadataPolicy $policy)
    {
        $this->extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if ((self::FORMATS[$this->extension] ?? null) !== $input['format']['format_name'] || $input['programs']) {
            throw new RuntimeException('Unsupported container or programs.');
        }
        $brand = trim($input['format']['tags']['major_brand'] ?? '');
        if (in_array($this->extension, ['mov', 'm4a', 'mp4'], true)
            && (($this->extension === 'mov') !== ($brand === 'qt') || !preg_match('/^(qt|isom|iso[2-9]|mp4[12]|M4A|avc1)$/D', $brand))) {
            throw new RuntimeException('Unsupported container brand.');
        }
        $this->summary = ['container' => $this->extension, 'mapping' => [], 'dropped' => ['covers' => 0, 'attachments' => 0],
            'inputTags' => 0, 'retainedTags' => 0, 'inputChapters' => count($input['chapters'])];
        $this->scope('format', 'format', $input['format'], $policy);
        $playable = false;
        foreach ($input['streams'] as $i => $stream) {
            $type = $stream['codec_type'];
            $cover = $type === 'video' && !empty($stream['disposition']['attached_pic']);
            if ($cover || $type === 'attachment') {
                if ($policy->assetAction($cover) === MetadataPolicy::REJECT) {
                    throw new RuntimeException('Unexpected asset.');
                }
                ++$this->summary['dropped'][$cover ? 'covers' : 'attachments'];
                $this->summary['inputTags'] += count($stream['tags'] ?? []);
                continue;
            }
            if (!in_array($stream['codec_name'] ?? '', self::CODECS[$type] ?? [], true)
                || isset($stream['tags']['timecode']) || !empty($stream['disposition']['timed_thumbnails'])) {
                throw new RuntimeException('Unsupported media track.');
            }
            foreach ($stream['side_data_list'] ?? [] as $side) {
                if (!in_array($side['side_data_type'] ?? '', ['Display Matrix', 'Content light level metadata', 'Mastering display metadata', 'CPB properties'], true)) {
                    throw new RuntimeException('Unsupported side data.');
                }
            }
            $playable = $playable || $type !== 'subtitle';
            $out = count($this->streams);
            $this->streams[] = $stream;
            $this->summary['mapping'][] = ['input' => $i, 'output' => $out, 'type' => $type];
            $this->scope('s:'.$out, $type, $stream, $policy);
        }
        if (!$playable) {
            throw new RuntimeException('No playable track.');
        }
        $this->chapters = $policy->chapterMode() === MetadataPolicy::CLEAN ? $input['chapters'] : [];
        foreach ($input['chapters'] as $i => $chapter) {
            if ($this->chapters) {
                $this->scope('c:'.$i, 'chapter', $chapter, $policy);
            } else {
                $this->summary['inputTags'] += count($chapter['tags'] ?? []);
            }
        }
        $this->summary['outputChapters'] = count($this->chapters);
        $this->summary['excludedTags'] = $this->summary['inputTags'] - $this->summary['retainedTags'];
    }

    private function scope(string $target, string $type, array $item, MetadataPolicy $policy): void
    {
        $fields = $item['tags'] ?? [];
        $this->summary['inputTags'] += count($fields);
        $this->tags[$target] = $policy->select($type, $fields);
        $this->summary['retainedTags'] += count($this->tags[$target]);
    }

    public function command(string $binary, string $source, string $dest): array
    {
        $args = [$binary, '-nostdin', '-v', 'error', '-xerror', '-n', '-protocol_whitelist', 'file', '-i', $source];
        foreach ($this->streams as $stream) {
            array_push($args, '-map', '0:'.$stream['index']);
        }
        array_push($args, '-c', 'copy', '-map_metadata', '-1', '-map_metadata:s', '-1', '-map_metadata:c', '-1',
            '-map_chapters', $this->chapters ? '0' : '-1', '-fflags', '+bitexact');
        if (in_array($this->extension, ['mp4', 'mov', 'm4a'], true)) {
            array_push($args, '-write_tmcd', '0');
        }
        foreach ($this->streams as $i => $stream) {
            $flags = array_keys(array_filter($stream['disposition']));
            foreach ($flags as $flag) {
                if (!preg_match('/^[a-z_]+$/D', $flag)) {
                    throw new RuntimeException('Unknown disposition.');
                }
            }
            array_push($args, '-disposition:'.$i, implode('+', $flags) ?: '0');
        }
        $size = 0;
        foreach ($this->tags as $scope => $tags) {
            foreach ($tags as $name => $value) {
                $size += strlen($name) + strlen($value) + 32;
                if ($size > 65536) {
                    throw new RuntimeException('Tag budget exceeded.');
                }
                array_push($args, $scope === 'format' ? '-metadata' : '-metadata:'.$scope, $name.'='.$value);
            }
        }
        $args[] = $dest;

        return $args;
    }
}
