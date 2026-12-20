#!/usr/bin/env bash
set -euo pipefail

# Reproducible 500 ms internal moof/mdat fMP4 HLS acceptance media generator (B15).
# Separate from WorkflowRunner (which is excluded from the initial single-file scope)
# and separate from package-fixtures.php (which only packages existing playlists).
#
# Usage:
#   ./generate-500ms-media.sh <input-video> <output-dir>
#
# Emits:
#   - H.264 (`avc1`) ladder: 360p, 720p, 1080p
#   - HEVC (`hvc1`) ladder: 720p, 1080p (explicit `-tag:v hvc1` per C7/REQ-CODEC-9)
#   - Aligned 4s HLS segment duration with 500 ms internal moof/mdat target
#     (`-frag_duration 500000`, `-movflags +frag_keyframe+separate_moof+default_base_moof`)

if [[ $# -ne 2 ]]; then
  echo "Usage: $0 <input-video> <output-dir>" >&2
  exit 1
fi

INPUT="$1"
OUT="$2"

if [[ ! -f "$INPUT" ]]; then
  echo "Error: input video not found: $INPUT" >&2
  exit 1
fi
if [[ -e "$OUT" ]]; then
  echo "Error: refusing to overwrite existing output directory: $OUT" >&2
  exit 1
fi

command -v ffmpeg >/dev/null 2>&1 || { echo "Error: ffmpeg not found in PATH" >&2; exit 1; }
command -v ffprobe >/dev/null 2>&1 || { echo "Error: ffprobe not found in PATH" >&2; exit 1; }

mkdir -p "$OUT"
ffmpeg -version | head -n 1 > "$OUT/ffmpeg-version.txt"

# Encode one fMP4 HLS rendition with 500 ms internal moof/mdat fragmentation.
encode_h264() {
  local edge="$1"
  local bitrate="$2"
  local maxrate="$3"
  local dir="$OUT/h264-${edge}"
  mkdir -p "$dir"
  ffmpeg -y -i "$INPUT" \
    -map 0:v:0 -map 0:a:0? \
    -vf "scale=-2:${edge}" \
    -c:v libx264 -profile:v high -preset medium \
    -b:v "$bitrate" -maxrate "$maxrate" -bufsize "$maxrate" \
    -g 96 -keyint_min 96 -sc_threshold 0 \
    -c:a aac -b:a 128k \
    -f hls -hls_time 4 -hls_playlist_type vod \
    -hls_segment_type fmp4 \
    -hls_fmp4_init_filename init.mp4 \
    -hls_segment_filename "$dir/seg-%05d.m4s" \
    -movflags +frag_keyframe+separate_moof+default_base_moof \
    -frag_duration 500000 \
    "$dir/index.m3u8"
}

encode_hevc() {
  local edge="$1"
  local bitrate="$2"
  local maxrate="$3"
  local dir="$OUT/hevc-${edge}"
  mkdir -p "$dir"
  ffmpeg -y -i "$INPUT" \
    -map 0:v:0 -map 0:a:0? \
    -vf "scale=-2:${edge}" \
    -c:v libx265 -tag:v hvc1 -preset medium \
    -b:v "$bitrate" -maxrate "$maxrate" -bufsize "$maxrate" \
    -g 96 -keyint_min 96 -sc_threshold 0 \
    -c:a aac -b:a 128k \
    -f hls -hls_time 4 -hls_playlist_type vod \
    -hls_segment_type fmp4 \
    -hls_fmp4_init_filename init.mp4 \
    -hls_segment_filename "$dir/seg-%05d.m4s" \
    -movflags +frag_keyframe+separate_moof+default_base_moof \
    -frag_duration 500000 \
    "$dir/index.m3u8"
}

encode_h264 360 500k 700k
encode_h264 720 1500k 2200k
encode_h264 1080 4000k 5500k
encode_hevc 720 1000k 1500k
encode_hevc 1080 2500k 3500k

# Inspect actual moof/mdat distribution across emitted segments (never assume from flags).
php -r '
$out = $argv[1];
$report = [];
foreach (glob($out . "/*/seg-*.m4s") ?: [] as $file) {
    $bytes = file_get_contents($file);
    $off = 0; $len = strlen($bytes);
    $moofs = 0; $maxUnit = 0; $cur = 0;
    while ($off + 8 <= $len) {
        $size = unpack("N", substr($bytes, $off, 4))[1];
        $type = substr($bytes, $off + 4, 4);
        if ($size < 8 || $off + $size > $len) break;
        if ($type === "moof") { $moofs++; $cur = $size; }
        elseif ($type === "mdat") { $cur += $size; if ($cur > $maxUnit) $maxUnit = $cur; $cur = 0; }
        $off += $size;
    }
    $report[basename(dirname($file)) . "/" . basename($file)] = ["bytes" => $len, "moofCount" => $moofs, "maxMoofMdatBytes" => $maxUnit];
}
file_put_contents($out . "/fragment-report.json", json_encode($report, JSON_PRETTY_PRINT) . "\n");
echo "Wrote fragment-report.json (" . count($report) . " segments)\n";
' "$OUT"
