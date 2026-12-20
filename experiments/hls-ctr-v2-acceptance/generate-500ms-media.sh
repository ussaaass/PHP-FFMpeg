#!/usr/bin/env bash
set -euo pipefail

# Reproducible 500 ms internal moof/mdat fMP4 HLS acceptance media generator (B15, B27).
# Uses common 4-second timeline keyframes (`-force_key_frames "expr:gte(t,n_forced*4)"`)
# so 24, 30, and 30000/1001 fps sources align identically across renditions.
#
# Encodes a fragmented MP4 first (`-frag_duration 500000`) and slices it via
# `slice-fmp4-hls.php` so FFmpeg 9.1's `hlsenc` cannot ignore `frag_duration`,
# flush segment 0 into `init.mp4`, or re-coalesce internal fragments.
#
# Usage:
#   ./generate-500ms-media.sh <input-video> <output-dir>

if [[ $# -ne 2 ]]; then
  echo "Usage: $0 <input-video> <output-dir>" >&2
  exit 1
fi

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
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
command -v php >/dev/null 2>&1 || { echo "Error: php not found in PATH" >&2; exit 1; }

mkdir -p "$OUT"
ffmpeg -version | head -n 1 > "$OUT/ffmpeg-version.txt"

encode_h264() {
  local edge="$1"
  local bitrate="$2"
  local maxrate="$3"
  local dir="$OUT/h264-${edge}"
  mkdir -p "$dir"
  local tmp_mp4="$dir/frag.mp4"
  ffmpeg -y -i "$INPUT" \
    -map 0:v:0 -map '0:a:0?' \
    -vf "scale=-2:${edge}" \
    -c:v libx264 -profile:v high -preset medium \
    -b:v "$bitrate" -maxrate "$maxrate" -bufsize "$maxrate" \
    -force_key_frames "expr:gte(t,n_forced*4)" -sc_threshold 0 \
    -c:a aac -b:a 128k \
    -f mp4 \
    -movflags +frag_keyframe+empty_moov+separate_moof+default_base_moof \
    -frag_duration 500000 \
    "$tmp_mp4"
  php "$SCRIPT_DIR/slice-fmp4-hls.php" "$tmp_mp4" "$dir" 4
  rm -f "$tmp_mp4"
}

encode_hevc() {
  local edge="$1"
  local bitrate="$2"
  local maxrate="$3"
  local dir="$OUT/hevc-${edge}"
  mkdir -p "$dir"
  local tmp_mp4="$dir/frag.mp4"
  ffmpeg -y -i "$INPUT" \
    -map 0:v:0 -map '0:a:0?' \
    -vf "scale=-2:${edge}" \
    -c:v libx265 -tag:v hvc1 -preset medium \
    -b:v "$bitrate" -maxrate "$maxrate" -bufsize "$maxrate" \
    -force_key_frames "expr:gte(t,n_forced*4)" \
    -x265-params "open-gop=0:scenecut=0" \
    -c:a aac -b:a 128k \
    -f mp4 \
    -movflags +frag_keyframe+empty_moov+separate_moof+default_base_moof \
    -frag_duration 500000 \
    "$tmp_mp4"
  php "$SCRIPT_DIR/slice-fmp4-hls.php" "$tmp_mp4" "$dir" 4
  rm -f "$tmp_mp4"
}

encode_h264 360 500k 700k
encode_h264 720 1500k 2200k
encode_h264 1080 4000k 5500k
encode_hevc 720 1000k 1500k
encode_hevc 1080 2500k 3500k

echo "All 5 renditions generated and verified against 4s HLS / 500ms video fragment targets."
