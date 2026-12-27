"""Summarize a complete compare.py dataset; never impute missing timings."""
import pathlib, sys, json, statistics as st

runs = [json.loads(line) for line in (pathlib.Path(sys.argv[1]) / 'runs.jsonl').read_text().splitlines()]
assert len({run['inputFingerprint'] for run in runs}) == 1
for scenario in 'ABCDE':
    times = []
    for n in range(1, 4):
        rows = [r for r in runs if r['runId'] == str(n) + scenario and r['action'] != 'cleanup']
        assert rows[-1]['result'] == 0 and rows[-1]['publication']
        times.append(rows[-1]['elapsed'])
    mean = st.mean(times)
    print(scenario, 'n,mean,median,min,max,sd,cv', len(times), mean, st.median(times), min(times),
          max(times), st.stdev(times), st.stdev(times) / mean)
    if scenario == 'B':
        fresh = mean
    elif scenario == 'A':
        shared = mean
    else:
        prep = st.mean(r['elapsed'] for r in runs if r['scenario'] == scenario and r['action'] == 'start'
                       and not r['runId'].startswith('0'))
        print('avoided, saving, total, restart', fresh - mean, 1 - mean / fresh, prep + mean, prep + fresh)
print('overhead', fresh / shared - 1)
