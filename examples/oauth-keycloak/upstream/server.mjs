// A tiny Hydra API that trusts nothing but its own audience: it verifies every bearer token against the keys of the
// authorization server and logs what it received (never the token, only its SHA-256).
import { createServer } from 'node:http';
import { createHash, createPublicKey, verify } from 'node:crypto';

const { ISSUER, JWKS_URL, AUDIENCE, PUBLIC_URL, PORT = '8080' } = process.env;
const DOCS = `${PUBLIC_URL}/docs.jsonld`;
const CONTEXT = {
  '@vocab': `${DOCS}#`,
  hydra: 'http://www.w3.org/ns/hydra/core#',
  potentialAction: { '@id': 'https://schema.org/potentialAction', '@context': { '@vocab': 'https://schema.org/' } },
};
const book = { '@id': '/books/1', '@type': 'Book', title: 'Hyperion', status: 'draft' };

let keys = new Map();
async function keyFor(kid) {
  if (!keys.has(kid)) {
    const { keys: jwks } = await (await fetch(JWKS_URL)).json();
    keys = new Map(jwks.filter((jwk) => 'sig' === jwk.use).map((jwk) => [jwk.kid, createPublicKey({ key: jwk, format: 'jwk' })]));
  }
  return keys.get(kid);
}

async function authenticate(request) {
  const token = (request.headers.authorization ?? '').replace(/^Bearer /i, '');
  const seen = { request: `${request.method} ${request.url}`, token_sha256: createHash('sha256').update(token).digest('hex') };
  try {
    const [header, payload, signature] = token.split('.');
    const { alg, kid } = JSON.parse(Buffer.from(header, 'base64url'));
    const key = 'RS256' === alg && (await keyFor(kid));
    if (!key || !verify('RSA-SHA256', Buffer.from(`${header}.${payload}`), key, Buffer.from(signature, 'base64url'))) throw new Error('signature');
    const claims = JSON.parse(Buffer.from(payload, 'base64url'));
    Object.assign(seen, { azp: claims.azp, aud: claims.aud, sub: claims.sub, roles: claims.realm_access?.roles });
    if (claims.iss !== ISSUER) throw new Error('issuer');
    if (!(claims.exp > Date.now() / 1000)) throw new Error('expired');
    // A token issued for the gateway (or for anything else) stops here: forwarding the caller's token would not work.
    if (![claims.aud].flat().includes(AUDIENCE)) throw new Error('audience');
    return claims;
  } catch (error) {
    seen.refused = error.message;
    return null;
  } finally {
    console.log(JSON.stringify(seen));
  }
}

function send(response, status, body) {
  response.writeHead(status, { 'Content-Type': 'application/ld+json', Link: `<${DOCS}>; rel="http://www.w3.org/ns/hydra/core#apiDocumentation"` });
  response.end(JSON.stringify(body));
}

createServer(async (request, response) => {
  const route = `${request.method} ${request.url}`;
  if ('GET /docs.jsonld' === route) {
    return send(response, 200, {
      '@context': { '@vocab': 'http://www.w3.org/ns/hydra/core#' },
      '@id': '/docs.jsonld',
      '@type': 'ApiDocumentation',
      entrypoint: { '@id': '/' },
      supportedClass: [{ '@id': '#Book', '@type': 'Class', title: 'Book', supportedOperation: [{ '@type': 'Operation', method: 'GET', title: 'getBook' }] }],
    });
  }

  const claims = await authenticate(request);
  if (!claims) {
    response.writeHead(401, { 'WWW-Authenticate': 'Bearer error="invalid_token"' });
    return response.end();
  }
  const admin = (claims.realm_access?.roles ?? []).includes('admin');
  const publish = { '@type': 'PublishAction', target: { '@type': 'EntryPoint', urlTemplate: '/books/1/publication', httpMethod: 'POST' } };

  switch (route) {
    case 'GET /':
      return send(response, 200, { '@context': CONTEXT, '@id': '/', '@type': 'Entrypoint', book: '/books' });
    case 'GET /books':
      return send(response, 200, { '@context': CONTEXT, '@id': '/books', '@type': 'hydra:Collection', 'hydra:totalItems': 1, 'hydra:member': [book] });
    case 'GET /books/1':
      return send(response, 200, { '@context': CONTEXT, ...book, ...(admin && 'draft' === book.status ? { potentialAction: [publish] } : {}) });
    case 'POST /books/1/publication':
      if (!admin) return send(response, 403, { '@type': 'hydra:Error', 'hydra:title': 'Only an admin publishes a book.' });
      return send(response, 200, { '@context': CONTEXT, ...book, status: 'published', publishedBy: claims.preferred_username });
    default:
      return send(response, 404, { '@type': 'hydra:Error', 'hydra:title': 'Not found' });
  }
}).listen(Number(PORT), () => console.log(JSON.stringify({ listening: PORT, audience: AUDIENCE, issuer: ISSUER })));
