<?php

declare(strict_types=1);

namespace FFMpeg\Metadata;

use FFMpeg\Exception\RuntimeException;

/** @internal Fail closed on changes outside the small set of muxer bookkeeping fields. */
final class RemuxVerifier
{
    private const PLAYBACK = ['codec_type', 'codec_name', 'codec_tag', 'codec_tag_string', 'profile', 'level',
        'width', 'height', 'coded_width', 'coded_height', 'pix_fmt', 'sample_aspect_ratio', 'display_aspect_ratio',
        'field_order', 'color_range', 'color_space', 'color_transfer', 'color_primaries', 'chroma_location',
        'bits_per_raw_sample', 'bits_per_sample', 'sample_fmt', 'sample_rate', 'channels', 'channel_layout',
        'disposition', 'side_data_list', 'extradata_hash', 'extradata_size', 'time_base', 'start_pts', 'duration_ts',
        'avg_frame_rate', 'r_frame_rate', 'nb_frames', 'initial_padding', 'trailing_padding', 'has_b_frames'];

    public static function verify(RemuxPlan $plan, array $output): array
    {
        if ($output['programs'] || $output['format']['format_name'] !== $plan->input['format']['format_name']
            || count($plan->streams) !== count($output['streams']) || count($plan->chapters) !== count($output['chapters'])) {
            throw new RuntimeException('Container geometry mismatch.');
        }
        $generated = [];
        $container = $plan->summary['container'];
        self::tags($plan->tags['format'], $output['format'], 'format', $container, $generated);
        $keys = array_flip(self::PLAYBACK);
        foreach ($plan->streams as $i => $before) {
            $after = $output['streams'][$i];
            if (array_intersect_key($before, $keys) !== array_intersect_key($after, $keys)) {
                throw new RuntimeException('Playback mismatch.');
            }
            self::tags($plan->tags['s:'.$i], $after, $before['codec_type'], $container, $generated);
        }
        foreach ($plan->chapters as $i => $before) {
            $after = $output['chapters'][$i];
            foreach (['time_base', 'start', 'end'] as $field) {
                if (!isset($before[$field]) || $before[$field] !== ($after[$field] ?? null)) {
                    throw new RuntimeException('Chapter timing mismatch.');
                }
            }
            self::tags($plan->tags['c:'.$i], $after, 'chapter', $container, $generated);
        }

        return $generated;
    }

    private static function tags(array $expected, array $item, string $scope, string $container, array &$generated): void
    {
        $iso = in_array($container, ['mov', 'mp4', 'm4a'], true);
        $matroska = in_array($container, ['mkv', 'webm'], true);
        $seen = [];
        foreach ($item['tags'] ?? [] as $key => $value) {
            $name = strtolower((string) $key);
            if (isset($seen[$name])) {
                throw new RuntimeException('Duplicate output tag.');
            }
            $seen[$name] = true;
            if (isset($expected[$name])) {
                if ($value !== $expected[$name]) {
                    throw new RuntimeException('Retained tag changed.');
                }
                unset($expected[$name]);
                continue;
            }
            $valid = match ($scope.':'.$name) {
                'audio:encoder' => $container === 'mp3' && ($item['codec_name'] ?? '') === 'mp3' && $value === 'Lavf',
                'format:encoder' => $matroska && $value === 'Lavf',
                'format:major_brand' => $iso && $value === ['mp4' => 'isom', 'mov' => 'qt  ', 'm4a' => 'M4A '][$container],
                'format:minor_version' => $iso && $value === '512',
                'format:compatible_brands' => match ($container) {
                    'mov' => $value === 'qt  ',
                    'm4a' => $value === 'M4A isomiso2',
                    'mp4' => in_array($value, ['isomiso2avc1mp41', 'isomav01iso2mp41', 'isomiso2mp41'], true),
                    default => false,
                },
                'video:handler_name' => $iso && $value === 'VideoHandler',
                'audio:handler_name' => $iso && $value === 'SoundHandler',
                'subtitle:handler_name' => $iso && $value === 'SubtitleHandler',
                'audio:language', 'video:language', 'subtitle:language' => $iso && $value === 'und',
                'video:vendor_id' => $iso && ($value === '[0][0][0][0]' || ($container === 'mov' && $value === 'FFMP')),
                'audio:vendor_id' => $iso && $value === '[0][0][0][0]',
                'video:duration', 'audio:duration', 'subtitle:duration' => $matroska && preg_match('/^\d{2,6}:[0-5]\d:[0-5]\d\.\d{9}$/D', $value),
                'chapter:title' => $matroska && $value === '',
                default => false,
            };
            if (!$valid) {
                throw new RuntimeException('Unexpected output tag.');
            }
            $generated[$name] = ($generated[$name] ?? 0) + 1;
        }
        if ($expected) {
            throw new RuntimeException('Retained tag missing.');
        }

    }
}
