import { createRequire } from 'node:module';
import { readFileSync, writeFileSync, renameSync } from 'node:fs';
import { createHash } from 'node:crypto';

const { S3Client, UploadPartCommand } = createRequire(import.meta.url)('@aws-sdk/client-s3');
const { endpoint, credentials, part, file } = JSON.parse(readFileSync(0, 'utf8'));
const client = new S3Client({ endpoint, credentials, region: 'us-east-1', forcePathStyle: true });
const Body = readFileSync(file);
const { ETag } = await client.send(new UploadPartCommand({ ...part, Body }));
const sha256 = createHash('sha256').update(Body).digest('hex');
writeFileSync('checkpoint.tmp', JSON.stringify({ ...part, ETag, sha256 }), { mode: 0o600, flag: 'wx', flush: true });
renameSync('checkpoint.tmp', 'checkpoint.json');
// Lose the acknowledgement after committing the part, before returning to the caller.
process.kill(process.pid, 'SIGKILL');
