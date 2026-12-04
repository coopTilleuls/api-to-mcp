import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { test } from 'node:test';

import { postReset, runResetCommand } from './reset.mjs';

async function withServer(status, fn) {
  const seen = [];
  const server = createServer((req, res) => {
    seen.push(`${req.method} ${req.url}`);
    res.writeHead(status).end();
  });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  try {
    await fn(`http://127.0.0.1:${server.address().port}/__reset`, seen);
  } finally {
    server.closeAllConnections();
    await new Promise(resolve => server.close(resolve));
  }
}

test('postReset POSTs the URL and accepts 2xx', async () => {
  await withServer(204, async (url, seen) => {
    await postReset(url);
    assert.deepEqual(seen, ['POST /__reset']);
  });
});

test('postReset fails loudly on a non-2xx answer', async () => {
  await withServer(500, async url => {
    await assert.rejects(() => postReset(url), /answered 500/);
  });
});

test('postReset fails loudly when the server is unreachable', async () => {
  await assert.rejects(() => postReset('http://127.0.0.1:1/__reset'), /failed/);
});

test('runResetCommand runs the command through a shell', () => {
  runResetCommand('test "$EVAL_RESET_PROBE" = yes && true', { EVAL_RESET_PROBE: 'yes' });
});

test('runResetCommand fails loudly on a non-zero exit, with what the command printed', () => {
  assert.throws(() => runResetCommand('echo "orders not healthy" >&2; exit 4'), /exited with 4: orders not healthy/);
});

test('runResetCommand fails when the command outlives its timeout', () => {
  assert.throws(() => runResetCommand('sleep 5', {}, 200), /did not finish/);
});
