import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, realpathSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';

const args = process.argv.slice(2);
if (!['', '--cycles', '--cycles --full', '--network', '--stress', '--jitter', '--endurance', '--endurance --full'].includes(args.join(' '))) {
  throw Error('Expected --cycles [--full], --stress, --jitter, --network or --endurance [--full]');
}
const cwd = mkdtempSync(join(realpathSync(tmpdir()), 'ump-package-'));
try {
  const npm = (args, dir) => execFileSync('npm', [...args, '--offline', '--no-audit', '--no-fund'], { cwd: dir, encoding: 'utf8' });
  const pack = dir => join(cwd, JSON.parse(npm(['pack', '--json', '--pack-destination', cwd, dir,
    ...(dir === '.' ? [] : ['--ignore-scripts'])], process.cwd()))[0].filename);
  const archive = pack('.');
  npm(['install', '--ignore-scripts', '--no-save', archive, pack('./node_modules/hls.js')], cwd);
  const resolve = createRequire(join(cwd, 'consumer.cjs')).resolve;
  const name = '@php-ffmpeg/hls-ctr-player';
  const worker = resolve(`${name}/experimental/worker`);
  const dist = join(cwd, 'node_modules', name, 'dist');
  assert.equal(worker, join(dist, 'ump-record-worker.js'));
  const api = await import(pathToFileURL(join(dist, 'experimental.js')));
  assert.equal(api.umpWorkerUrl().href, pathToFileURL(worker).href);
  execFileSync(process.execPath, ['--input-type=module', '-e', `
    import * as stable from '${name}';
    import { createUmpPlugin, createUmpPlayback } from '${name}/experimental';
    if (!stable.HlsCtrPlayer || stable.createUmpPlugin || stable.createUmpPlayback || !createUmpPlugin || !createUmpPlayback) throw Error('Package exports');
  `], { cwd });
  const flags = !args.length || args.includes('--cycles') ? ['--grants', ...args] : args;
  execFileSync(process.execPath, ['test/ump-clear-browser.mjs', ...flags, '--installed', dist], { stdio: 'inherit' });
} finally { rmSync(cwd, { recursive: true, force: true }); }
