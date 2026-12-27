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
        $generated = self::tags($plan->tags['format'], $output['format'], 'format');
        $keys = array_flip(self::PLAYBACK);
        foreach ($plan->streams as $i => $before) {
            $after = $output['streams'][$i];
            if (array_intersect_key($before, $keys) !== array_intersect_key($after, $keys)) {
                throw new RuntimeException('Playback mismatch.');
            }
            $generated += self::tags($plan->tags['s:'.$i], $after, $before['codec_type']);
        }
        foreach ($plan->chapters as $i => $before) {
            $after = $output['chapters'][$i];
            foreach (['time_base', 'start', 'end'] as $field) {
                if (!isset($before[$field]) || $before[$field] !== ($after[$field] ?? null)) {
                    throw new RuntimeException('Chapter timing mismatch.');
                }
            }
            $generated += self::tags($plan->tags['c:'.$i], $after, 'chapter');
        }

        return $generated;
    }

    private static function tags(array $expected, array $item, string $scope): array
    {
        $generated = [];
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
                'audio:encoder' => ($item['codec_name'] ?? '') === 'mp3' && $value === 'Lavf',
                'format:encoder' => preg_match('/^Lavf(?:\d+\.\d+\.\d+)?$/D', $value),
                'format:major_brand' => in_array($value, ['isom', 'qt  ', 'M4A ', 'iso4', 'iso5', 'iso6', 'mp42'], true),
                'format:minor_version' => in_array($value, ['0', '512', '1'], true),
                'format:compatible_brands' => preg_match('/^(?:isom|iso[2-9]|avc1|mp41|mp42|M4A |qt  |hvc1|av01|dby1)+$/D', $value),
                'video:handler_name' => $value === 'VideoHandler',
                'audio:handler_name' => $value === 'SoundHandler',
                'subtitle:handler_name' => in_array($value, ['SubtitleHandler', 'SubtitleHandlerName'], true),
                'audio:language', 'video:language', 'subtitle:language' => $value === 'und',
                'video:vendor_id' => in_array($value, ['FFMP', '[0][0][0][0]'], true),
                'audio:vendor_id' => $value === '[0][0][0][0]',
                'video:duration', 'audio:duration', 'subtitle:duration' => preg_match('/^\d{2,}:\d\d:\d\d\.\d{9}$/D', $value),
                'chapter:title' => $value === '',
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

        return $generated;
    }
}
