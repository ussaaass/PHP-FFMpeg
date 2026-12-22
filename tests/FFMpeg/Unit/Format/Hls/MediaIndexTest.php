<?php

declare(strict_types=1);

namespace Tests\FFMpeg\Unit\Format\Hls;

use FFMpeg\Format\Hls\Encryption\UnifiedMediaProtection\UnitProtector;
use FFMpeg\Format\Hls\Vod\{MediaIndex, PlaylistRenderer, ReleasePlan};
use PHPUnit\Framework\TestCase;

final class MediaIndexTest extends TestCase
{
    private function data(): array
    {
        $tracks = $objects = [];
        foreach (['zh' => 48000, 'en' => 44100] as $id => $rate) {
            $key = "r1/$id/0.m4s";
            $objects[$key] = 300;
            $first = ($id === 'zh' ? 3 : 2) * $rate;
            $padding = (1024 - 4 * $rate % 1024) % 1024;
            $tracks[$id] = ['name' => $id === 'zh' ? '中文' : 'English', 'default' => $id === 'zh',
                'language' => $id, 'channels' => 2, 'codec' => 'mp4a.40.2', 'timescale' => $rate, 'bandwidth' => 128000,
                'primingSamples' => 1024, 'paddingSamples' => $padding, 'trimSource' => 'encoder',
                'durationTicks' => 4 * $rate, 'packetTicks' => 4 * $rate + 1024 + $padding,
                'init' => ['objectId' => $key, 'offsetBytes' => 0, 'lengthBytes' => 100]];
            foreach ([$first, 4 * $rate - $first] as $i => $duration) {
                $tracks[$id]['segments'][] = ['objectId' => $key, 'offsetBytes' => 100 * ($i + 1), 'lengthBytes' => 100,
                    'sequence' => 70000 + $i, 'startTicks' => $i ? $first + 1024 : 0, 'packetTicks' => $duration + ($i ? $padding : 1024),
                    'presentationStartTicks' => $i ? $first : 0, 'durationTicks' => $duration, 'playlistTicks' => $duration + ($i ? 0 : 1024)];
            }
        }
        return ['schemaVersion' => 1, 'versionId' => 'r1', 'profile' => 'clear', 'layout' => 'single',
            'limit' => null, 'joinInit' => true, 'objects' => $objects, 'tracks' => $tracks];
    }

    public function testRoundTripAndLazyResolution(): void
    {
        $data = $this->data();
        foreach (['clear', UnitProtector::PROFILE] as $profile) {
            $data['profile'] = $profile;
            $data['tracks']['zh'] = array_reverse($data['tracks']['zh'], true);
            $index = MediaIndex::fromJson(json_encode(array_reverse($data, true)), 'r1', $profile);
            self::assertSame($data['tracks'], $index->tracks());
            self::assertSame($profile, $index->profile());
            self::assertSame('r1', $index->versionId());
            self::assertStringContainsString('中文', $index->toJson());
            foreach ([$index->toJson(), json_encode($index)] as $json) {
                self::assertSame($index->jsonSerialize(), MediaIndex::fromJson($json, 'r1', $profile, strlen($json), 4)->jsonSerialize());
            }
        }
        $renderer = new PlaylistRenderer();
        $selection = ['en', 'zh'];
        $timing = $renderer->aacTiming($index, $selection);
        self::assertTrue($timing['audioOnly']);
        self::assertSame([44100, 48000], array_column($timing['tracks'], 'sampleRate'));
        self::assertSame([70001, 70001], array_column($timing['tracks'], 'lastSequence'));
        $calls = [];
        $resolve = static function ($kind, $id) use (&$calls) {
            $calls[] = "$kind/$id";
            return '/'.$id;
        };
        $full = $renderer->render($index, $selection, static fn ($kind, $id) => '/'.$id);
        self::assertSame($full['master'], $renderer->renderMaster($index, $selection, $resolve));
        self::assertSame(['playlist/en', 'playlist/zh'], $calls);
        $calls = [];
        self::assertSame($full['media']['en'], $renderer->renderMedia($index, $selection, 'en', $resolve));
        self::assertStringContainsString('#EXT-X-TARGETDURATION:3', $full['media']['en']);
        self::assertSame(['object/r1/en/0.m4s'], $calls);
        $this->expectException(\InvalidArgumentException::class);
        $renderer->renderMedia($index, ['zh'], 'en', static fn () => self::fail('Unexpected URI lookup'));
    }

    public function testRejectsIncompatiblePlayerTiming(): void
    {
        foreach (['timescale', 'paddingSamples'] as $field) {
            $data = $this->data();
            ++$data['tracks']['en'][$field];
            if ($field === 'paddingSamples') {
                ++$data['tracks']['en']['packetTicks'];
                ++$data['tracks']['en']['segments'][1]['packetTicks'];
            }
            $index = MediaIndex::fromJson(json_encode($data), 'r1', 'clear');
            try {
                (new PlaylistRenderer())->aacTiming($index, ['zh', 'en']);
                self::fail('Accepted incompatible '.$field);
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString('AAC', $e->getMessage());
            }
        }
    }

    public function testRejectsInvalidPersistence(): void
    {
        $json = json_encode($this->data());
        foreach ([['r2', 'clear'], ['r1', UnitProtector::PROFILE], ['r1', 'clear', strlen($json) - 1],
            ['r1', 'clear', strlen($json), 3]] as $args) {
            try {
                MediaIndex::fromJson($json, ...$args);
                self::fail('Accepted mismatched identity or exceeded budget');
            } catch (\UnexpectedValueException | \LengthException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
        foreach ([['schemaVersion', 2], ['unknown', true], ['joinInit', 1], ['layout', 'separate'],
            ['objects', ['r1/zh/0.m4s' => 301]], ['objects', ['extra' => 1]], ['objects', ['extra' => ReleasePlan::MAX_SAFE + 1]],
            ['tracks', ['zh' => ['trimSource' => 'guess']]], ['tracks', ['zh' => ['primingSamples' => 0]]],
            ['tracks', ['zh' => ['init' => ['objectId' => 'r1/en/0.m4s']]]]] as [$field, $value]) {
            $this->reject(array_replace_recursive($this->data(), [$field => $value]));
        }
        foreach ([['sequence', 70000], ['sequence', 70002], ['startTicks', 0], ['packetTicks', 1], ['offsetBytes', 201],
            ['lengthBytes', '100'], ['playlistTicks', 48001], ['presentationStartTicks', 0], ['durationTicks', 1]] as [$field, $value]) {
            $data = $this->data();
            $data['tracks']['zh']['segments'][1][$field] = $value;
            $this->reject($data);
        }
        $data = $this->data();
        unset($data['tracks']['en']['segments'][0]['playlistTicks']);
        $this->reject($data);
    }

    private function reject(array $data): void
    {
        try {
            MediaIndex::fromJson(json_encode($data), 'r1', 'clear');
            self::fail('Accepted malformed index');
        } catch (\UnexpectedValueException $e) {
            self::assertNotEmpty($e->getMessage());
        }
    }
}
