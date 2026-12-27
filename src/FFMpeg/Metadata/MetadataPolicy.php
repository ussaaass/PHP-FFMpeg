<?php

declare(strict_types=1);

namespace FFMpeg\Metadata;

use FFMpeg\Exception\InvalidArgumentException;

/** Selection applies only to names actually exposed by FFprobe. */
final class MetadataPolicy
{
    public const CLEAN = 'clean';
    public const DROP = 'drop';
    public const REJECT = 'reject';

    // Deliberately closed subset. Compare case-insensitively but never rewrite the source spelling.
    private const LANGUAGES = 'und mul zxx en eng ja jpn zh zho chi yue cmn pt por fr fra fre de deu ger es spa it ita '
        .'ko kor ru rus ar ara hi hin nl nld dut pl pol sv swe da dan no nor fi fin cs ces cze tr tur he heb th tha '
        .'vi vie id ind uk ukr el ell gre hu hun ro ron rum ca cat bn ben ta tam te tel ms msa may fa fas per '
        .'en-us en-gb en-ca en-au pt-br pt-pt es-es es-mx fr-fr fr-ca de-de ja-jp ko-kr '
        .'zh-cn zh-tw zh-hk zh-sg zh-hans zh-hant zh-hans-cn zh-hant-tw zh-hant-hk';

    private array $keys = [];
    private string $chapters = self::CLEAN;
    private string $covers = self::DROP;
    private string $attachments = self::DROP;

    private function __construct() {}

    public static function privacy(): self
    {
        return new self();
    }

    public function keepFormatTags(array $names): self
    {
        return $this->withKeys('format', $names);
    }

    public function keepStreamTags(array $names, ?string $type = null): self
    {
        if (!in_array($type, [null, 'audio', 'video', 'subtitle'], true)) {
            throw new InvalidArgumentException('Invalid metadata scope.');
        }

        return $this->withKeys($type ?? 'stream', $names);
    }

    public function keepChapterTags(array $names): self
    {
        return $this->withKeys('chapter', $names);
    }

    private function withKeys(string $scope, array $names): self
    {
        $copy = clone $this;
        foreach ($names as $key) {
            if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_. -]{0,127}$/D', $key)
                || trim($key) !== $key || in_array(strtolower($key), ['rotate', 'timecode', 'encoder', 'duration', 'handler_name', 'vendor_id', 'major_brand', 'minor_version', 'compatible_brands', 'creation_time'], true)) {
                throw new InvalidArgumentException('Invalid or reserved metadata key.');
            }
            $copy->keys[$scope][strtolower($key)] = true;
            if (count($copy->keys[$scope]) > 64) {
                throw new InvalidArgumentException('Too many retained keys.');
            }
        }

        return $copy;
    }

    public function withChapters(string $mode): self
    {
        if (!in_array($mode, [self::CLEAN, self::DROP], true)) {
            throw new InvalidArgumentException('Invalid chapter mode.');
        }
        $copy = clone $this;
        $copy->chapters = $mode;

        return $copy;
    }

    public function withCovers(string $mode): self
    {
        $copy = clone $this;
        $copy->covers = self::assetMode($mode);

        return $copy;
    }

    public function withAttachments(string $mode): self
    {
        $copy = clone $this;
        $copy->attachments = self::assetMode($mode);

        return $copy;
    }

    private static function assetMode(string $mode): string
    {
        if (!in_array($mode, [self::DROP, self::REJECT], true)) {
            throw new InvalidArgumentException('Invalid asset mode.');
        }

        return $mode;
    }

    public function chapterMode(): string
    {
        return $this->chapters;
    }

    public function assetAction(bool $cover): string
    {
        return $cover ? $this->covers : $this->attachments;
    }

    /** @internal */
    public function select(string $scope, array $tags): array
    {
        $allowed = $this->keys[$scope] ?? [];
        if (in_array($scope, ['audio', 'video', 'subtitle'], true)) {
            $allowed += ['language' => true] + ($this->keys['stream'] ?? []);
        }
        $selected = [];
        foreach ($tags as $key => $value) {
            $name = strtolower((string) $key);
            if (!isset($allowed[$name])) {
                continue;
            }
            if (isset($selected[$name]) || !is_string($value) || $value === '' || strlen($value) > 4096
                || preg_match('/[\x00-\x09\x0b-\x1f\x7f]/', $value) || !preg_match('//u', $value)
                || ($name === 'language' && !in_array(strtolower($value), explode(' ', self::LANGUAGES), true))) {
                throw new InvalidArgumentException('Ambiguous or invalid retained field.');
            }
            $selected[$name] = $value;
        }

        return $selected;
    }
}
