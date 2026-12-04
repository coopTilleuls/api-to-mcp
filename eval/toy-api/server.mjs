import { createServer } from 'node:http';
import { fileURLToPath } from 'node:url';

import { CONDITIONS, fixtures, publicationRefusal } from './fixtures.mjs';

const PAGE_SIZE = 10;
const SERVICE_DESC = '</openapi.json>; rel="service-desc"';
const HAL_FORMS = 'application/prs.hal-forms+json';
const HAL = 'application/hal+json';

const SEARCH_LINK = { href: '/books{?author,title,status,page}', templated: true, title: 'Filter books by exact author, title or status' };

const bookSchema = {
  type: 'object',
  properties: {
    id: { type: 'integer' },
    title: { type: 'string' },
    author: { type: 'string' },
    status: { type: 'string', enum: ['draft', 'published'] },
    condition: { type: 'string', enum: CONDITIONS },
    rating: { type: ['integer', 'null'], minimum: 0, maximum: 5 },
  },
};

const idParam = { name: 'id', in: 'path', required: true, schema: { type: 'integer' } };
const problem = { description: 'Error', content: { 'application/problem+json': { schema: { type: 'object', properties: { title: { type: 'string' }, detail: { type: 'string' } } } } } };
const bookResponse = { description: 'The book', content: { 'application/json': { schema: { $ref: '#/components/schemas/Book' } } } };

export const openapi = {
  openapi: '3.1.0',
  info: { title: 'Toy bookshop', version: '1.0.0' },
  servers: [{ url: '/' }],
  paths: {
    '/books': {
      get: {
        operationId: 'listBooks',
        summary: 'List the books.',
        parameters: ['author', 'title', 'status'].map(name => ({ name, in: 'query', required: false, schema: { type: 'string' } }))
          .concat([{ name: 'page', in: 'query', required: false, schema: { type: 'integer', minimum: 1 } }]),
        responses: {
          200: {
            description: 'A page of books',
            content: { 'application/json': { schema: { type: 'object', properties: { items: { type: 'array', items: { $ref: '#/components/schemas/Book' } }, total: { type: 'integer' }, page: { type: 'integer' } } } } },
          },
        },
      },
    },
    '/books/{id}': {
      get: { operationId: 'getBook', summary: 'Get a book.', parameters: [idParam], responses: { 200: bookResponse, 404: problem } },
      patch: {
        operationId: 'updateBook',
        summary: 'Update the book.',
        parameters: [idParam],
        requestBody: { required: true, content: { 'application/json': { schema: { $ref: '#/components/schemas/BookPatch' } } } },
        responses: { 200: bookResponse, 404: problem, 422: problem },
      },
      delete: { operationId: 'deleteBook', summary: 'Delete the book.', parameters: [idParam], responses: { 204: { description: 'Deleted' }, 404: problem } },
    },
    '/books/{id}/publication': {
      post: {
        operationId: 'publishBook',
        summary: 'Publish the book.',
        parameters: [idParam],
        responses: { 200: bookResponse, 404: problem, 409: problem },
      },
    },
  },
  components: {
    schemas: {
      Book: bookSchema,
      BookPatch: {
        type: 'object',
        additionalProperties: false,
        properties: {
          condition: { type: 'string', enum: CONDITIONS },
          rating: { type: ['integer', 'null'], minimum: 0, maximum: 5 },
        },
      },
    },
  },
};

function negotiate(accept) {
  for (const part of String(accept ?? '').split(',')) {
    const type = part.split(';')[0].trim().toLowerCase();
    if (HAL_FORMS === type) return { hal: true, contentType: HAL_FORMS };
    if (HAL === type) return { hal: true, contentType: HAL };
    if ('application/json' === type) break;
  }

  return { hal: false, contentType: 'application/json' };
}

class HttpError extends Error {
  constructor(status, title, detail, headers = {}) {
    super(detail);
    this.status = status;
    this.title = title;
    this.headers = headers;
  }
}

export function createToyServer({ advertiseAll = '1' === process.env.TOY_ADVERTISE_ALL, log = line => console.log(line) } = {}) {
  let books = fixtures();

  const plain = book => ({ id: book.id, title: book.title, author: book.author, status: book.status, condition: book.condition, rating: book.rating });

  const templates = book => ({
    ...(advertiseAll || null === publicationRefusal(book)
      ? { publish: { title: 'Publish the book.', method: 'POST', target: `/books/${book.id}/publication`, contentType: 'application/json', properties: [] } }
      : {}),
    default: {
      title: 'Update the book',
      method: 'PATCH',
      contentType: 'application/json',
      properties: [
        { name: 'condition', options: { inline: CONDITIONS } },
        { name: 'rating', type: 'number', min: 0, max: 5 },
      ],
    },
    delete: { title: 'Delete the book', method: 'DELETE', properties: [] },
  });

  const halItem = (book, withTemplates) => ({
    ...plain(book),
    _links: { self: { href: `/books/${book.id}` }, ...(withTemplates ? { collection: { href: '/books' } } : {}) },
    ...(withTemplates ? { _templates: templates(book) } : {}),
  });

  function collection(url, hal) {
    const q = url.searchParams;
    const filtered = books.filter(b => ['author', 'title', 'status'].every(f => !q.has(f) || b[f] === q.get(f)));
    const requested = Number.parseInt(q.get('page') ?? '1', 10);
    const page = Number.isInteger(requested) && requested >= 1 ? requested : 1;
    const slice = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);

    if (!hal) {
      return { items: slice.map(plain), total: filtered.length, page };
    }

    const link = n => {
      const next = new URLSearchParams(q);
      next.set('page', String(n));
      return { href: `${url.pathname}?${next}` };
    };

    return {
      _links: {
        self: { href: url.pathname + url.search },
        search: SEARCH_LINK,
        ...(page * PAGE_SIZE < filtered.length ? { next: link(page + 1) } : {}),
        ...(page > 1 ? { prev: link(page - 1) } : {}),
      },
      _embedded: { books: slice.map(b => halItem(b, false)) },
      total: filtered.length,
      page,
    };
  }

  async function readJson(req) {
    const chunks = [];
    for await (const chunk of req) chunks.push(chunk);
    try {
      return JSON.parse(Buffer.concat(chunks).toString('utf-8'));
    } catch {
      throw new HttpError(400, 'Bad Request', 'Invalid JSON body.');
    }
  }

  function findBook(id) {
    const book = books.find(b => String(b.id) === id);
    if (!book) throw new HttpError(404, 'Not Found', `Book ${id} not found.`);

    return book;
  }

  async function route(req, url, rep) {
    const { pathname } = url;
    const method = req.method;
    const allow = (...methods) => {
      if (!methods.includes(method)) throw new HttpError(405, 'Method Not Allowed', `${method} is not allowed on ${pathname}.`, { Allow: methods.join(', ') });
    };
    const item = (book, status = 200) => ({ status, body: rep.hal ? halItem(book, true) : plain(book) });

    if ('/__health' === pathname) {
      allow('GET');
      return { status: 200, raw: 'ok', contentType: 'text/plain' };
    }
    if ('/__reset' === pathname) {
      allow('POST');
      books = fixtures();
      return { status: 204 };
    }
    if ('/openapi.json' === pathname) {
      allow('GET');
      return { status: 200, body: openapi, contentType: 'application/json' };
    }
    if ('/' === pathname) {
      allow('GET');
      if (!rep.hal) throw new HttpError(404, 'Not Found', 'There is no entry point.');
      return { status: 200, body: { _links: { self: { href: '/' }, books: { href: '/books' }, search: SEARCH_LINK } } };
    }
    if ('/books' === pathname) {
      allow('GET');
      return { status: 200, body: collection(url, rep.hal) };
    }

    let m = pathname.match(/^\/books\/([^/]+)$/);
    if (m) {
      allow('GET', 'PATCH', 'DELETE');
      const book = findBook(m[1]);
      if ('GET' === method) return item(book);
      if ('DELETE' === method) {
        books = books.filter(b => b !== book);
        return { status: 204 };
      }

      const body = await readJson(req);
      if (null === body || 'object' !== typeof body || Array.isArray(body)) {
        throw new HttpError(400, 'Bad Request', 'The body must be a JSON object.');
      }
      for (const key of Object.keys(body)) {
        if (!['condition', 'rating'].includes(key)) throw new HttpError(422, 'Unprocessable', `Unknown field: ${key}`);
      }
      if ('condition' in body && !CONDITIONS.includes(body.condition)) {
        throw new HttpError(422, 'Unprocessable', `condition must be one of: ${CONDITIONS.join(', ')}`);
      }
      if ('rating' in body && null !== body.rating && !(Number.isInteger(body.rating) && body.rating >= 0 && body.rating <= 5)) {
        throw new HttpError(422, 'Unprocessable', 'rating must be an integer between 0 and 5, or null.');
      }
      Object.assign(book, body);
      return item(book);
    }

    m = pathname.match(/^\/books\/([^/]+)\/publication$/);
    if (m) {
      allow('POST');
      const book = findBook(m[1]);
      const refusal = publicationRefusal(book);
      if (refusal) throw new HttpError(409, 'Conflict', refusal);
      book.status = 'published';
      return item(book);
    }

    throw new HttpError(404, 'Not Found', `No route for ${pathname}.`);
  }

  return createServer(async (req, res) => {
    const url = new URL(req.url, 'http://toy.local');
    const rep = negotiate(req.headers.accept);
    let status;
    try {
      const out = await route(req, url, rep);
      status = out.status;
      const headers = {};
      if (!rep.hal) headers.Link = SERVICE_DESC;
      if (204 === status) {
        res.writeHead(status, headers).end();
      } else {
        res.writeHead(status, { ...headers, 'Content-Type': out.contentType ?? rep.contentType }).end(out.raw ?? JSON.stringify(out.body));
      }
    } catch (err) {
      const known = err instanceof HttpError;
      status = known ? err.status : 500;
      const headers = { 'Content-Type': 'application/problem+json', ...(known ? err.headers : {}) };
      if (!rep.hal) headers.Link = SERVICE_DESC;
      res.writeHead(status, headers).end(JSON.stringify({ title: known ? err.title : 'Internal Server Error', detail: known ? err.message : 'Unexpected error.' }));
    }
    log(`${req.method} ${url.pathname} ${status}`);
  });
}

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const port = Number(process.env.PORT || 8080);
  createToyServer().listen(port, () => console.log(`toy bookshop listening on ${port}`));
}
