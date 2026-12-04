import assert from 'node:assert/strict';
import { test } from 'node:test';

import { createToyServer } from './server.mjs';
import { fixtures } from './fixtures.mjs';

async function withServer(options, fn) {
  const server = createToyServer({ log: () => {}, ...options });
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
  const base = `http://127.0.0.1:${server.address().port}`;
  const call = async (path, { method = 'GET', accept, body } = {}) => {
    const res = await fetch(base + path, {
      method,
      headers: { ...(accept ? { Accept: accept } : {}), ...(body === undefined ? {} : { 'Content-Type': 'application/json' }) },
      body: body === undefined ? undefined : (typeof body === 'string' ? body : JSON.stringify(body)),
    });
    const text = await res.text();
    let json;
    try { json = JSON.parse(text); } catch { json = undefined; }
    return { res, status: res.status, json, text };
  };
  try {
    await fn(call);
  } finally {
    server.closeAllConnections();
    await new Promise(resolve => server.close(resolve));
  }
}

const HAL_FORMS = 'application/prs.hal-forms+json';
const SEARCH = { href: '/books{?author,title,status,page}', templated: true, title: 'Filter books by exact author, title or status' };
const idOf = (title) => fixtures().find(b => b.title === title).id;

test('fixtures counts', async () => {
  const books = fixtures();
  const dickson = books.filter(b => 'Gordon R. Dickson' === b.author);
  assert.equal(dickson.length, 16);
  assert.equal(dickson.filter(b => 'published' === b.status).length, 5);
  assert.equal(dickson.filter(b => 'draft' === b.status && b.approved).length, 5);
  assert.equal(dickson.filter(b => 'draft' === b.status && !b.approved).length, 6);
  assert.equal(books.length, 16 + 3 + 20);
  assert.notEqual(books[0].author, 'Gordon R. Dickson');
});

test('plain JSON item, collection and service-desc link', async () => {
  await withServer({}, async call => {
    const id = idOf('The Airlords of Han');
    const item = await call(`/books/${id}`);
    assert.equal(item.res.headers.get('content-type'), 'application/json');
    assert.equal(item.res.headers.get('link'), '</openapi.json>; rel="service-desc"');
    assert.deepEqual(Object.keys(item.json), ['id', 'title', 'author', 'status', 'condition', 'rating']);
    assert.equal(item.text.includes('approved'), false);
    assert.equal(item.text.includes('/books'), false);

    const list = await call('/books');
    assert.equal(list.json.items.length, 10);
    assert.equal(list.json.total, 39);
    assert.equal(list.json.page, 1);
    assert.equal(list.text.includes('search'), false);
  });
});

test('HAL-FORMS item and HAL content type', async () => {
  await withServer({}, async call => {
    const id = idOf('The Airlords of Han');
    const item = await call(`/books/${id}`, { accept: HAL_FORMS });
    assert.equal(item.res.headers.get('content-type'), HAL_FORMS);
    assert.equal(item.res.headers.get('link'), null);
    assert.deepEqual(item.json._links, { self: { href: `/books/${id}` }, collection: { href: '/books' } });
    assert.equal(item.text.includes('templated'), false);
    assert.deepEqual(Object.keys(item.json._templates).sort(), ['default', 'delete', 'publish']);
    assert.deepEqual(item.json._templates.publish, { title: 'Publish the book.', method: 'POST', target: `/books/${id}/publication`, contentType: 'application/json', properties: [] });
    assert.deepEqual(item.json._templates.default.properties, [
      { name: 'condition', options: { inline: ['new', 'used', 'damaged', 'refurbished'] } },
      { name: 'rating', type: 'number', min: 0, max: 5 },
    ]);
    assert.deepEqual(item.json._templates.delete, { title: 'Delete the book', method: 'DELETE', properties: [] });

    const hal = await call(`/books/${id}`, { accept: 'application/hal+json' });
    assert.equal(hal.res.headers.get('content-type'), 'application/hal+json');
    assert.deepEqual(hal.json, item.json);
  });
});

test('HAL collection embeds items without templates and links pages', async () => {
  await withServer({}, async call => {
    const { json } = await call('/books?page=2&status=draft', { accept: HAL_FORMS });
    assert.equal(json._links.self.href, '/books?page=2&status=draft');
    assert.ok(json._links.prev.href.includes('page=1'));
    assert.ok(json._links.next.href.includes('page=3'));
    assert.deepEqual(json._links.search, SEARCH);
    assert.equal(json._embedded.books.length, 10);
    assert.ok(json._embedded.books[0]._links.self.href.startsWith('/books/'));
    assert.equal('_templates' in json._embedded.books[0], false);
    assert.equal(typeof json.total, 'number');
  });
});

test('publish template only when publishable, always with TOY_ADVERTISE_ALL', async () => {
  const publishable = idOf('Arcturus Landing');
  const unapproved = idOf('Beginnings');
  const published = idOf('Dorsai!');
  await withServer({}, async call => {
    assert.ok('publish' in (await call(`/books/${publishable}`, { accept: HAL_FORMS })).json._templates);
    assert.equal('publish' in (await call(`/books/${unapproved}`, { accept: HAL_FORMS })).json._templates, false);
    assert.equal('publish' in (await call(`/books/${published}`, { accept: HAL_FORMS })).json._templates, false);
  });
  await withServer({ advertiseAll: true }, async call => {
    assert.ok('publish' in (await call(`/books/${unapproved}`, { accept: HAL_FORMS })).json._templates);
    assert.equal((await call(`/books/${unapproved}/publication`, { method: 'POST' })).status, 409);
  });
});

test('publication 200 then 409 already published', async () => {
  await withServer({}, async call => {
    const id = idOf('Arcturus Landing');
    const first = await call(`/books/${id}/publication`, { method: 'POST' });
    assert.equal(first.status, 200);
    assert.equal(first.json.status, 'published');
    const second = await call(`/books/${id}/publication`, { method: 'POST' });
    assert.equal(second.status, 409);
    assert.equal(second.res.headers.get('content-type'), 'application/problem+json');
    assert.deepEqual(second.json, { title: 'Conflict', detail: 'This book is already published.' });
  });
});

test('publication refused with the editor message', async () => {
  await withServer({}, async call => {
    const { status, json } = await call(`/books/${idOf('Dragons of Deltora')}/publication`, { method: 'POST' });
    assert.equal(status, 409);
    assert.equal(json.detail, 'This book cannot be published yet: an editor has not approved it.');
  });
});

test('PATCH accepts condition and rating, rejects unknown fields', async () => {
  await withServer({}, async call => {
    const id = idOf('Hour of Horde');
    const ok = await call(`/books/${id}`, { method: 'PATCH', body: { condition: 'damaged', rating: 4 } });
    assert.equal(ok.status, 200);
    assert.equal(ok.json.condition, 'damaged');
    assert.equal(ok.json.rating, 4);
    const bad = await call(`/books/${id}`, { method: 'PATCH', body: { author: 'x' } });
    assert.equal(bad.status, 422);
    assert.deepEqual(bad.json, { title: 'Unprocessable', detail: 'Unknown field: author' });
    assert.equal((await call(`/books/${id}`, { method: 'PATCH', body: { rating: 9 } })).status, 422);
    assert.equal((await call(`/books/${id}`, { method: 'PATCH', body: '{nope' })).status, 400);
  });
});

test('filters, pagination and delete', async () => {
  await withServer({}, async call => {
    const byAuthor = await call(`/books?author=${encodeURIComponent('Gordon R. Dickson')}`);
    assert.equal(byAuthor.json.total, 16);
    assert.equal(byAuthor.json.items.length, 10);
    const page2 = await call(`/books?author=${encodeURIComponent('Gordon R. Dickson')}&page=2`);
    assert.equal(page2.json.items.length, 6);
    assert.equal((await call('/books?title=Dragons%20of%20Deltora')).json.total, 1);
    assert.equal((await call('/books?title=Dragons')).json.total, 0);
    assert.equal((await call('/books?status=published')).json.total, 5 + 1 + 7);

    const id = idOf('Dragons of Deltora');
    assert.equal((await call(`/books/${id}`, { method: 'DELETE' })).status, 204);
    assert.equal((await call(`/books/${id}`)).status, 404);
  });
});

test('reset restores a published book to draft', async () => {
  await withServer({}, async call => {
    const id = idOf('Arcturus Landing');
    await call(`/books/${id}/publication`, { method: 'POST' });
    assert.equal((await call(`/books/${id}`)).json.status, 'published');
    assert.equal((await call('/__reset', { method: 'POST' })).status, 204);
    assert.equal((await call(`/books/${id}`)).json.status, 'draft');
    assert.equal((await call('/__health')).text, 'ok');
  });
});

test('OpenAPI document resolves its refs', async () => {
  await withServer({}, async call => {
    const { json: doc } = await call('/openapi.json');
    assert.equal(doc.openapi, '3.1.0');
    assert.equal(doc.info.title, 'Toy bookshop');
    assert.deepEqual(doc.servers, [{ url: '/' }]);
    assert.deepEqual(Object.keys(doc.paths).sort(), ['/books', '/books/{id}', '/books/{id}/publication']);
    assert.equal(doc.paths['/books'].get.operationId, 'listBooks');
    assert.equal(doc.paths['/books/{id}'].get.operationId, 'getBook');
    assert.equal(doc.paths['/books/{id}'].delete.operationId, 'deleteBook');
    const publish = doc.paths['/books/{id}/publication'].post;
    assert.equal(publish.operationId, 'publishBook');
    assert.equal(publish.summary, 'Publish the book.');
    assert.equal('requestBody' in publish, false);
    assert.deepEqual(Object.keys(publish.responses).filter(c => ['200', '409'].includes(c)), ['200', '409']);

    const ref = doc.paths['/books/{id}'].patch.requestBody.content['application/json'].schema.$ref;
    assert.equal(ref, '#/components/schemas/BookPatch');
    const resolved = ref.slice(2).split('/').reduce((node, key) => node[key], doc);
    assert.deepEqual(resolved.properties.condition.enum, ['new', 'used', 'damaged', 'refurbished']);
    assert.ok(resolved.properties.rating);
    assert.ok(doc.components.schemas.Book);
  });
});

test('Accept negotiation follows header order and defaults to plain JSON', async () => {
  await withServer({}, async call => {
    const id = idOf('Arcturus Landing');
    const type = async accept => (await call(`/books/${id}`, { accept })).res.headers.get('content-type');
    assert.equal(await type('application/json, application/hal+json'), 'application/json');
    assert.equal(await type('application/hal+json, application/json'), 'application/hal+json');
    assert.equal(await type(`${HAL_FORMS};q=0.9, application/json`), HAL_FORMS);
    assert.equal(await type('application/ld+json'), 'application/json');
    assert.equal(await type('*/*'), 'application/json');
  });
});

test('entry point, errors and methods', async () => {
  await withServer({}, async call => {
    assert.equal((await call('/')).status, 404);
    const root = await call('/', { accept: 'application/hal+json' });
    assert.deepEqual(root.json, { _links: { self: { href: '/' }, books: { href: '/books' }, search: SEARCH } });
    const missing = await call('/nope');
    assert.equal(missing.status, 404);
    assert.equal(missing.res.headers.get('content-type'), 'application/problem+json');
    assert.equal((await call('/books', { method: 'DELETE' })).status, 405);
    assert.equal((await call('/books/9999')).status, 404);
  });
});
