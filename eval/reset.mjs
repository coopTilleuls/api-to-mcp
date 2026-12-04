import { spawnSync } from 'node:child_process';

export async function postReset(url, fetchImpl = fetch) {
  let res;
  try {
    res = await fetchImpl(url, { method: 'POST', signal: AbortSignal.timeout(30_000) });
  } catch (err) {
    throw new Error(`POST ${url} failed: ${err.message}`);
  }
  if (!res.ok) {
    throw new Error(`POST ${url} answered ${res.status}`);
  }
}

export function runResetCommand(command, env = {}, timeoutMs = 180_000) {
  const proc = spawnSync('sh', ['-c', command], { env: { ...process.env, ...env }, timeout: timeoutMs, encoding: 'utf-8' });
  if (proc.error) {
    throw new Error(`reset command did not finish: ${proc.error.message}`);
  }
  if (0 !== proc.status) {
    throw new Error(`reset command exited with ${proc.status ?? proc.signal}: ${`${proc.stderr}${proc.stdout}`.trim().slice(-500)}`);
  }
}
