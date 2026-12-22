import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { resolve } from 'node:path';

const cwd = resolve(import.meta.dirname, '../..');
const report = { scope: 'Q6 functional replay', tools: { node: process.version }, sha256: {}, checks: [] };
const node = process.execPath;
const npm = script => ['npm', '--prefix', 'player', 'run', script];
const tsc = process.env.TSC || resolve(cwd, '../node_modules/.bin/tsc');

// Keep child diagnostics local: never embed raw output or environment values in evidence.
function check(name, [command, ...args], version) {
  process.stderr.write(`Checking ${name}\n`);
  const result = spawnSync(command, args, { cwd, encoding: 'utf8', maxBuffer: 8 * 1024 * 1024 });
  const value = version?.exec(result.stdout ?? '')?.[1];
  const passed = result.status === 0 && (!version || !!value);
  report.checks.push({ name, passed });
  if (!passed) throw Error(name);
  if (value) report.tools[name] = value;
}

try {
  for (const path of ['player/package-lock.json', 'doc/vectors/CTR-HMAC-V2-001.json',
    'player/test/ump-protection.php', 'player/test/ump-protection.mjs']) {
    report.sha256[path] = createHash('sha256').update(readFileSync(resolve(cwd, path))).digest('hex');
  }
  check('npm', ['npm', '--version'], /^(\d+\.\d+\.\d+)/);
  check('php', ['php', '-r', 'echo PHP_VERSION;'], /^(\d+\.\d+\.\d+)/);
  for (const tool of ['ffmpeg', 'ffprobe']) check(tool, [tool, '-version'], /version ([\w.+-]+)/);
  check('hls.js', [node, '-p', "require('./player/node_modules/hls.js/package.json').version"], /^(1\.7\.3)\s*$/);
  check('typescript', [tsc, '--version'], /Version (\d+\.\d+\.\d+)/);
  check('docs', [node, 'doc/check.mjs']);
  check('phpunit', ['php', 'vendor/bin/phpunit', '--filter', 'VodTest|CtrHmacV2Test|UnifiedMediaProtectionTest'], /PHPUnit ([\d.]+)/);
  check('build', npm('build'));
  check('types', [tsc, '-p', 'player/test/tsconfig.ump.json']);
  for (const name of ['check', 'test:v2-worker', 'test:v2-loader', 'test:vod-sdk', 'test:ump-contract',
    'test:ump-protection', 'test:ump-protected', 'test:ump-network', 'test:ump-package']) {
    check(name, npm(name), name === 'test:ump-protected' ? /^Chrome ([\d.]+)/m : undefined);
  }
} catch {
  process.exitCode = 1;
} finally {
  report.completed = !process.exitCode;
  console.log(JSON.stringify(report, null, 2));
}
