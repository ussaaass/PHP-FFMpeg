"""Independent decode and frame audit for compare.py runs."""
import json, pathlib, subprocess, sys

root = pathlib.Path(sys.argv[1])
duration = int(sys.argv[2]) if len(sys.argv) > 2 else 30
assert duration > 0
frames_expected = duration * 25
segment_lengths = [min(2, duration - start) for start in range(0, duration, 2)]
for target in sorted(root.rglob('published')):
    if not target.is_dir():
        continue
    lines = (target / 'master.m3u8').read_text().splitlines()
    assert lines[0] == '#EXTM3U'
    refs = [line for line in lines if line and not line.startswith('#')]
    assert refs == ['vlow/index.m3u8', 'vmid/index.m3u8', 'vhigh/index.m3u8']
    for ref, size in zip(refs, [(640, 360), (960, 540), (1280, 720)]):
        header = lines[lines.index(ref) - 1]
        assert 'RESOLUTION=%dx%d' % size in header and 'CODECS=' in header and 'BANDWIDTH=' in header
        playlist = target / ref
        entries = playlist.read_text().splitlines()
        assert entries[-1] == '#EXT-X-ENDLIST'
        segments = [line for line in entries if line and not line.startswith('#')]
        assert segments == ['segment_%05d.m4s' % i for i in range(len(segment_lengths))]
        assert all((playlist.parent / name).stat().st_size for name in segments)
        durations = [float(line.split(':')[1].rstrip(',')) for line in entries if line.startswith('#EXTINF:')]
        assert len(durations) == len(segment_lengths) and all(abs(a - b) < .001 for a, b in zip(durations, segment_lengths))
        probe = json.loads(subprocess.check_output(['ffprobe', '-v', 'error', '-show_streams', '-show_frames',
                                                    '-of', 'json', playlist]))
        video, audio = probe['streams']
        assert (video['width'], video['height']) == size and video['codec_name'] == 'h264'
        assert audio['codec_name'] == 'aac'
        frames = [[f for f in probe['frames'] if f['media_type'] == kind] for kind in ['video', 'audio']]
        assert len(frames[0]) == frames_expected and frames[1]
        assert [i for i, f in enumerate(frames[0]) if f['key_frame']] == list(range(0, frames_expected, 50))
        times = [[float(f['best_effort_timestamp_time']) for f in seq] for seq in frames]
        assert all(abs(b - a - .04) < .001 for a, b in zip(times[0], times[0][1:]))
        assert all(abs(times[0][i] - times[1][i]) < .1 for i in [0, -1])
        subprocess.run(['ffmpeg', '-v', 'error', '-xerror', '-i', playlist, '-map', '0:v', '-map', '0:a',
                        '-f', 'null', '-'], check=True)
        print(json.dumps(dict(run=str(target.parent.relative_to(root)), ref=ref, header=header, segments=len(segments),
                              channels=audio['channels'], rate=audio['sample_rate'],
                              bounds=[[seq[0], seq[-1], len(seq)] for seq in times])), flush=True)
