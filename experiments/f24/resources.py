"""Aggregate sampled, not exact, process and disk high-water marks from loss.py."""
import json, pathlib, sys

root = pathlib.Path(sys.argv[1])


def cpu_seconds(value):
    total = 0.0
    for part in value.split(':'):
        total = total * 60 + float(part)
    return total


for threshold in ['10', '50', '90']:
    work = root / threshold
    for action in ['start', 'resume', 'cleanup']:
        data = json.loads((work / (action + '.json')).read_text())
        samples = data['samples']
        children = {}
        for _, _, _, processes in samples:
            for pid, rss, cpu, command in processes:
                command = command.strip('()')
                if command not in ['ffprobe', 'ffmpeg']:
                    continue
                old_rss, old_cpu = children.get((pid, command), (0, 0))
                children[pid, command] = (max(rss, old_rss), max(cpu_seconds(cpu), old_cpu))
        tools = {}
        for name in ['ffmpeg', 'ffprobe']:
            observations = [v for (_, tool), v in children.items() if tool == name]
            tools[name] = (dict(rssBytes=max(v[0] for v in observations), sampledCpuSeconds=sum(v[1] for v in observations),
                                observedProcesses=len(observations)) if observations else None)
        print(json.dumps(dict(threshold=threshold, action=action, observations=len(samples), elapsed=data['elapsed'],
                              progress=data.get('percent'), encodeSpan=data.get('encodeSpan'),
                              phpAllocatorPeakBytes=data['result'].get('phpPeakBytes'),
                              logicalPeakBytes=max((s[1] for s in samples), default=None),
                              allocatedPeakBytes=max((s[2] for s in samples), default=None),
                              combinedRssBytes=max((sum(p[1] for p in s[3]) for s in samples), default=None),
                              tools=tools)))
