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
