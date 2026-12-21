import { execFileSync } from 'node:child_process';
import { readdirSync } from 'node:fs';

for (const dir of ['src', 'scripts', 'test']) {
  for (const name of readdirSync(dir)) {
    if (/\.m?js$/.test(name)) execFileSync(process.execPath, ['--check', `${dir}/${name}`], { stdio: 'inherit' });
  }
}
