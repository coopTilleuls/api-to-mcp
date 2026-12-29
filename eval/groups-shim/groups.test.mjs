import { test } from 'node:test';
import assert from 'node:assert/strict';
import { GroupsView, LOAD_TOOL, negotiateVersion, Relist } from './groups.mjs';

const read = { name: 'read_api_resource', description: 'Navigate.', inputSchema: { type: 'object', properties: { uri: { type: 'string' } } } };
const postBook = { name: 'post_book', description: 'Creates a Book resource.', inputSchema: { type: 'object', properties: {} } };
const getBook = { name: 'get_book', description: 'Retrieves a Book resource.', inputSchema: { type: 'object', properties: {} } };
const postReview = { name: 'post_review', description: 'Creates a Review resource.', inputSchema: { type: 'object', properties: {} } };
const groups = [
  { name: 'book', title: 'Book', description: 'A book.' },
  { name: 'review', title: 'Review' },
];

test('lists the server tools then load_group with every group inline, as the fork does', () => {
  const view = new GroupsView('book-api', groups);
  const tools = view.tools([read]);
  assert.deepEqual(tools.map(t => t.name), ['read_api_resource', LOAD_TOOL]);
  const load = tools[1];
  assert.equal(load.description, "Load a group of this server's tools so they become callable in your next step. Available groups:\n- book: A book.\n- review: Review");
  assert.deepEqual(load.inputSchema, { type: 'object', properties: { name: { type: 'string', enum: ['book', 'review'] } }, required: ['name'] });
});

test('adds the tools of loaded groups after the listed ones, each name once', () => {
  const view = new GroupsView('book-api', groups);
  assert.equal(view.loaded('book', { tools: [postBook, getBook, read] }), true);
  assert.equal(view.loaded('review', { tools: [postReview, postBook] }), true);
  assert.deepEqual(view.tools([read]).map(t => t.name), ['read_api_resource', 'post_book', 'get_book', 'post_review', LOAD_TOOL]);
});

test('a group loaded twice changes nothing the second time', () => {
  const view = new GroupsView('book-api', groups);
  view.loaded('book', { tools: [postBook] });
  assert.equal(view.loaded('book', { tools: [postBook, getBook] }), false);
  assert.deepEqual(view.tools([]).map(t => t.name), ['post_book', LOAD_TOOL]);
  assert.ok(view.cached('book'));
});

test('describes a load with the names the model calls, instructions and child groups', () => {
  const view = new GroupsView('book-api', groups);
  assert.deepEqual(view.describe({ tools: [postBook, getBook] }), {
    content: [{ type: 'text', text: 'Loaded tools: mcp__book-api__post_book, mcp__book-api__get_book' }],
  });
  assert.equal(
    view.describe({ instructions: ' Use it. ', tools: [postBook], groups: [{ name: 'shelf', description: 'Shelves.' }] }).content[0].text,
    'Use it.\n\nLoaded tools: mcp__book-api__post_book\n\nChild groups:\n- shelf: Shelves.',
  );
});

test('child groups of a loaded group join the load_group enum', () => {
  const view = new GroupsView('book-api', groups);
  view.loaded('book', { tools: [], groups: [{ name: 'shelf', description: 'Shelves.' }, { name: 'review' }] });
  const load = view.tools([]).at(-1);
  assert.deepEqual(load.inputSchema.properties.name.enum, ['book', 'review', 'shelf']);
});

test('without groups the server list passes through unchanged', () => {
  const view = new GroupsView('book-api', []);
  assert.deepEqual(view.tools([read]), [read]);
});

test('a server tool named load_group is replaced by the meta tool', () => {
  const view = new GroupsView('book-api', groups);
  assert.deepEqual(view.tools([read, { name: LOAD_TOOL }]).map(t => t.name), ['read_api_resource', LOAD_TOOL]);
  assert.match(view.tools([read, { name: LOAD_TOOL }])[1].description, /Available groups/);
});

test('answers a stateless client with the newest version that still has list_changed', () => {
  assert.equal(negotiateVersion('2026-07-28'), '2025-11-25');
  assert.equal(negotiateVersion('2025-06-18'), '2025-06-18');
  assert.equal(negotiateVersion('2023-01-01'), '2025-11-25');
});

test('a load waits until the client listed the tools again, as the fork awaits its tool refresh', async () => {
  const relist = new Relist(1000);
  let done = false;
  const waiting = relist.next().then(() => { done = true; });
  await new Promise(r => setTimeout(r, 20));
  assert.equal(done, false);
  relist.listed();
  await waiting;
  assert.equal(done, true);
});

test('a load stops waiting for a client that never lists again', async () => {
  const relist = new Relist(30);
  assert.equal(await relist.next(), false);
});
