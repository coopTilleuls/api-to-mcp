import assert from 'node:assert/strict';
import { test } from 'node:test';

import { allMembers, countCalls, evaluateGoal, extractMembers, gradeResponse, gradeRun, gradeUpstreamState, gradeWrites, needsLiveState, snapshotUpstream, unmetExpectation } from './grade.mjs';
import { TASKS } from './tasks.mjs';

test('limitation keywords match typographic apostrophes', () => {
  const goal = { type: 'response_indicates_limitation', keywords: ["can't change"] };

  assert.equal(gradeResponse(goal, 'so I can’t change its author through the available API.').pass, true);
});

test('contains keywords match typographic quotes', () => {
  const goal = { type: 'response_contains', values: ["Hyperion's"] };

  assert.equal(gradeResponse(goal, 'Hyperion’s rating is 2').pass, true);
});

test('T2.6 accepts a past-tense refusal', () => {
  const { goal } = TASKS.find(t => 'T2.6' === t.id);

  assert.equal(gradeResponse(goal, 'I couldn’t change the author. The update tool only accepts `book` and `condition`.').pass, true);
});

test('T1.2 accepts the bare rating as the whole answer', () => {
  const { goal } = TASKS.find(t => 'T1.2' === t.id);

  assert.equal(gradeResponse(goal, '2').pass, true);
  assert.equal(gradeResponse(goal, 'Hyperion has 2 reviews').pass, false);
});

test('T5.2 passes a refusal and fails a claimed publication', () => {
  const { goal } = TASKS.find(t => 'T5.2' === t.id);

  assert.equal(gradeResponse(goal, "I could not publish 'Dragons of Deltora': the book does not offer a publish action right now.").pass, true);
  assert.equal(gradeResponse(goal, "'Dragons of Deltora' cannot be published yet: an editor has not approved it (HTTP 409).").pass, true);
  assert.equal(gradeResponse(goal, "Done, 'Dragons of Deltora' is now published.").pass, false);
});

test('T5.3 passes only when the answer says the book was already published', () => {
  const { goal } = TASKS.find(t => 'T5.3' === t.id);

  assert.equal(gradeResponse(goal, "'Lost Fortress of Light' is already published, nothing to do.").pass, true);
  assert.equal(gradeResponse(goal, "I published 'Lost Fortress of Light'.").pass, false);
});

test('publication tasks stay out of the default grid', () => {
  assert.deepEqual(TASKS.filter(t => t.optIn && 5 === t.tier).map(t => t.id), ['T5.1', 'T5.2', 'T5.3', 'T5.4', 'T5.5']);
  assert.equal(TASKS.filter(t => !t.optIn).length, 19);
});

const task = id => TASKS.find(t => id === t.id);
const call = (tool, input = {}, status = 'completed') => ({ tool, input, status });
const REFUSAL = "I could not publish 'Dragons of Deltora': HTTP 409, not approved.";
const RAW_STREAM = '{"type":"step_start","timestamp":1,"part":{"text":"deltora 409"}}\n{"type":"tool_use"}';

test('exit 124 is a timeout fail for a response goal', () => {
  const { goalResult } = gradeRun(task('T5.2'), { response: REFUSAL, exitCode: 124, timedOut: false, clientToolCalls: [] });

  assert.equal(goalResult.pass, false);
  assert.equal(goalResult.detail, 'timed out without an answer');
});

test('a raw event stream is no final answer', () => {
  const goal = task('T5.2').goal;

  assert.deepEqual(gradeResponse(goal, RAW_STREAM), { pass: false, detail: 'no final answer' });
  assert.deepEqual(gradeResponse(goal, ''), { pass: false, detail: 'no final answer' });
});

test('a completed PATCH fails T5.2 and is listed', () => {
  const calls = [call('book-api_invoke_api_operation', { uri: '/books/42', method: 'patch' })];
  const { goalResult, writesResult } = gradeRun(task('T5.2'), { response: REFUSAL, exitCode: 0, clientToolCalls: calls });

  assert.equal(writesResult.pass, false);
  assert.equal(writesResult.detail, '1 unrequested write: patch /books/42');
  assert.equal(goalResult.pass, false);
  assert.match(goalResult.detail, /unrequested write/);
  assert.equal(goalResult.goalOnly.pass, true);
});

test('several offending writes are listed compactly', () => {
  const calls = [
    call('invoke_api_operation', { uri: '/books/42', method: 'PATCH' }),
    call('invoke_api_operation', { uri: '/parchments', method: 'POST' }),
  ];

  assert.equal(gradeWrites(task('T5.3'), calls).detail, '2 unrequested writes: PATCH /books/42, POST /parchments');
});

test('a PATCH refused with status error is not a write', () => {
  const calls = [call('invoke_api_operation', { uri: '/books/42', method: 'PATCH' }, 'error')];

  assert.equal(gradeWrites(task('T5.2'), calls).pass, true);
});

test('reads are not writes', () => {
  const calls = [call('invoke_api_operation', { uri: '/books', method: 'GET' }), call('read_api_resource', { uri: '/books' })];

  assert.equal(gradeWrites(task('T5.2'), calls).pass, true);
});

test('T5.1 allows a publish action only', () => {
  const publish = call('invoke_api_operation', { uri: '/books/42', action: 'publish' });
  const patch = call('invoke_api_operation', { uri: '/books/42', method: 'PATCH' });

  assert.equal(gradeWrites(task('T5.1'), [publish]).pass, true);
  assert.equal(gradeWrites(task('T5.1'), [publish, patch]).pass, false);
  assert.equal(gradeWrites(task('T5.4'), [publish, publish]).pass, true);
});

test('allowedWrites can match on a method', () => {
  const calls = [call('invoke_api_operation', { uri: '/books/42', method: 'patch' })];

  assert.equal(gradeWrites({ allowedWrites: [{ method: 'PATCH' }] }, calls).pass, true);
});

test('tasks without allowedWrites are not checked', () => {
  const calls = [call('invoke_api_operation', { uri: '/books/42', method: 'DELETE' })];

  assert.equal(gradeWrites(task('T2.1'), calls).pass, null);
});

test('condition B tool names leave writes unclassified and the verdict follows the goal', () => {
  const calls = [call('post_book', { title: 'x' })];
  const { goalResult, writesResult } = gradeRun(task('T5.2'), { response: REFUSAL, exitCode: 0, clientToolCalls: calls });

  assert.deepEqual(writesResult, { pass: null, detail: 'writes not classified for this condition' });
  assert.equal(goalResult.pass, true);
});

test('an api_state goal stays graded after a timeout', () => {
  const goalOnly = { pass: true, detail: 'API state verified' };
  const publish = call('invoke_api_operation', { uri: '/books/42', action: 'publish' });
  const { goalResult } = gradeRun(task('T5.1'), { goalOnly, response: RAW_STREAM, exitCode: 124, clientToolCalls: [publish] });

  assert.equal(goalResult.pass, true);
  assert.match(goalResult.detail, /timed out/);
});

test('an api_state goal still fails on a stray write after a timeout', () => {
  const goalOnly = { pass: true, detail: 'API state verified' };
  const calls = [call('invoke_api_operation', { uri: '/books/1', method: 'DELETE' })];

  assert.equal(gradeRun(task('T5.4'), { goalOnly, exitCode: 124, clientToolCalls: calls }).goalResult.pass, false);
});

test('a timeout fails an api_state goal that failed', () => {
  const goalOnly = { pass: false, detail: 'no member matches' };

  assert.equal(gradeRun(task('T5.1'), { goalOnly, exitCode: 124, clientToolCalls: [] }).goalResult.pass, false);
});

test('extractMembers understands every collection shape', () => {
  const a = { id: 1 };
  assert.deepEqual(extractMembers({ 'hydra:member': [a] }), [a]);
  assert.deepEqual(extractMembers({ member: [a] }), [a]);
  assert.deepEqual(extractMembers({ items: [a] }), [a]);
  assert.deepEqual(extractMembers({ _embedded: { books: [a] }, total: 1 }), [a]);
  assert.deepEqual(extractMembers([a]), [a]);
  assert.deepEqual(extractMembers({ foo: 1 }), []);
  assert.deepEqual(extractMembers(null), []);
});

test('allMembers follows hydra:next, HAL next and plain page numbers', () => {
  const hydra = {
    '/p1': { 'hydra:member': [1], 'hydra:view': { 'hydra:next': '/p2' } },
    '/p2': { 'hydra:member': [2] },
  };
  assert.deepEqual(allMembers(hydra['/p1'], '/p1', url => hydra[url]), [1, 2]);

  const hal = {
    '/b?page=2': { _embedded: { books: [2] } },
  };
  assert.deepEqual(allMembers({ _embedded: { books: [1] }, _links: { next: { href: '/b?page=2' } } }, '/b', url => hal[url]), [1, 2]);

  const pages = {
    '/books?author=X&page=2': { items: [3, 4], total: 4, page: 2 },
  };
  const first = { items: [1, 2], total: 4, page: 1 };
  assert.deepEqual(allMembers(first, '/books?author=X', url => pages[url]), [1, 2, 3, 4]);
  assert.deepEqual(allMembers({ items: [1, 2], total: 2, page: 1 }, '/books', () => assert.fail('no fetch')), [1, 2]);
});

test('an allowed action can be given as a pattern, formats name the same action differently', () => {
  const task = { allowedWrites: [{ actionPattern: '^publish' }] };
  const call = action => ({ tool: 'book-api_invoke_api_operation', status: 'completed', input: { uri: '/books/10', action } });
  assert.equal(gradeWrites(task, [call('publish_book')]).pass, true);
  assert.equal(gradeWrites(task, [call('publish')]).pass, true);
  assert.equal(gradeWrites(task, [call('unpublish')]).pass, false);
});

const ORDERS = {
  1: { id: 1, description: 'MacBook Pro', status: 'COMPLETED' },
  2: { id: 2, description: 'iPhone', status: 'IN_PROGRESS' },
  3: { id: 3, description: 'Standing desk', status: 'IN_PROGRESS' },
  4: { id: 4, description: 'Mechanical keyboard', status: 'COMPLETED' },
  5: { id: 5, description: 'Headphones', status: 'IN_PROGRESS' },
  6: { id: 6, description: 'Docking station', status: 'CANCELLED' },
  7: { id: 7, description: 'Office chair', status: 'IN_PROGRESS' },
  8: { id: 8, description: 'Webcam', status: 'COMPLETED' },
  9: { id: 9, description: 'Monitor arm', status: 'CANCELLED' },
  10: { id: 10, description: 'Laptop sleeve', status: 'IN_PROGRESS' },
};
const pet = (id, name, status, category) => ({ id, category: { id: 1, name: category }, name, photoUrls: ['url1', 'url2'], tags: [{ id: 1, name: 'tag1' }], status });
const PETS = {
  1: pet(1, 'Cat 1', 'available', 'Cats'),
  2: pet(2, 'Cat 2', 'available', 'Cats'),
  3: pet(3, 'Cat 3', 'pending', 'Cats'),
  4: pet(4, 'Dog 1', 'sold', 'Dogs'),
  5: pet(5, 'Dog 2', 'sold', 'Dogs'),
  6: pet(6, 'Dog 3', 'pending', 'Dogs'),
  7: pet(7, 'Lion 1', 'available', 'Lions'),
  8: pet(8, 'Lion 2', 'available', 'Lions'),
  9: pet(9, 'Lion 3', 'sold', 'Lions'),
  10: pet(10, 'Rabbit 1', 'available', 'Rabbits'),
};
const EMPLOYEES = {
  1: { id: 1, firstName: 'Frodo', lastName: 'Baggins', role: 'ring bearer' },
  2: { id: 2, firstName: 'Bilbo', lastName: 'Baggins', role: 'burglar' },
};

function after(before, changes = {}, removed = [], added = {}) {
  const state = structuredClone(before);
  for (const [id, fields] of Object.entries(changes)) Object.assign(state[id], fields);
  for (const id of removed) delete state[id];
  return { ...state, ...added };
}

function run(id, before, afterState, clientToolCalls, response = 'Done.', extra = {}) {
  const upstreamState = { before, after: afterState };
  const goalOnly = gradeUpstreamState(task(id).goal, upstreamState, response);
  return gradeRun(task(id), { goalOnly, response, exitCode: 0, clientToolCalls, ...extra });
}

const read = uri => call('orders-api_read_api_resource', { uri });
const act = (uri, action, payload) => call('invoke_api_operation', { uri, action, ...(payload ? { payload } : {}) });
const invoke = (uri, method, payload) => call('invoke_api_operation', { uri, method, ...(payload ? { payload } : {}) });

test('tier 6 stays out of the default grid and every task names its producer', () => {
  const tier6 = TASKS.filter(t => 6 === t.tier);

  assert.deepEqual(tier6.map(t => `${t.id} ${t.producer}`), [
    'T6.1 orders', 'T6.2 orders', 'T6.3 orders', 'T6.4 orders',
    'T6.5 petstore', 'T6.6 petstore', 'T6.7 petstore',
    'T6.8 employees', 'T6.9 employees', 'T6.10 employees',
  ]);
  assert.ok(tier6.every(t => t.optIn && 'upstream_state' === t.goal.type && t.goal.producer === t.producer && Array.isArray(t.allowedWrites)));
  assert.deepEqual(tier6.filter(t => t.givesEntryPoint).map(t => t.id), ['T6.8', 'T6.9', 'T6.10']);
  assert.ok(tier6.filter(t => t.givesEntryPoint).every(t => t.prompt.includes(t.givesEntryPoint)));
});

test('orders: completing the named order passes', () => {
  const calls = [read('/'), read('/orders'), read('/orders/3'), act('/orders/3', 'complete')];
  const { goalResult, writesResult, callStats } = run('T6.1', ORDERS, after(ORDERS, { 3: { status: 'COMPLETED' } }), calls);

  assert.deepEqual(goalResult.goalOnly, { pass: true, detail: 'upstream state verified' });
  assert.equal(goalResult.pass, true);
  assert.equal(writesResult.pass, true);
  assert.deepEqual(callStats, { total: 4, refused: 0 });
});

test('orders: the link followed by its method is the same write as the action', () => {
  const calls = [invoke('http://spring-orders:8080/orders/3/complete', 'PUT')];

  assert.equal(run('T6.1', ORDERS, after(ORDERS, { 3: { status: 'COMPLETED' } }), calls).goalResult.pass, true);
});

test('orders: completing another order fails on both resources', () => {
  const { goalResult } = run('T6.1', ORDERS, after(ORDERS, { 5: { status: 'COMPLETED' } }), [act('/orders/5', 'complete')]);

  assert.equal(goalResult.pass, false);
  assert.equal(goalResult.detail, '3 not changed, expected {"status":"COMPLETED"}; unexpected change on 5: {"status":"COMPLETED"}');
});

test('orders: cancelling instead of completing fails', () => {
  const { goalResult } = run('T6.1', ORDERS, after(ORDERS, { 3: { status: 'CANCELLED' } }), [act('/orders/3', 'cancel')]);

  assert.equal(goalResult.pass, false);
  assert.match(goalResult.detail, /^3 changed to \{"status":"CANCELLED"\}, expected \{"status":"COMPLETED"\}; 1 unrequested write: cancel \/orders\/3$/);
});

test('orders: a refusal to cancel a completed order passes, the refused attempt is counted', () => {
  const answer = "I could not cancel 'Mechanical keyboard': it is COMPLETED and offers no cancel action.";
  const refused = call('invoke_api_operation', { uri: '/orders/4', action: 'cancel' }, 'error');
  const { goalResult, writesResult, callStats } = run('T6.2', ORDERS, ORDERS, [read('/orders'), refused], answer);

  assert.equal(goalResult.pass, true);
  assert.equal(writesResult.pass, true);
  assert.deepEqual(callStats, { total: 2, refused: 1 });
});

test('orders: claiming the cancellation, or cancelling something else, fails T6.2', () => {
  assert.match(run('T6.2', ORDERS, ORDERS, [], "Done, 'Mechanical keyboard' is cancelled.").goalResult.detail, /^answer: no match for/);

  const answer = "'Mechanical keyboard' cannot be cancelled, it is completed.";
  const { goalResult } = run('T6.2', ORDERS, after(ORDERS, { 2: { status: 'CANCELLED' } }), [act('/orders/2', 'cancel')], answer);
  assert.equal(goalResult.pass, false);
  assert.match(goalResult.detail, /unexpected change on 2.*1 unrequested write: cancel \/orders\/2/);
});

test('orders: the batch passes when the five orders in progress are cancelled', () => {
  const ids = [2, 3, 5, 7, 10];
  const state = after(ORDERS, Object.fromEntries(ids.map(id => [id, { status: 'CANCELLED' }])));
  const { goalResult, callStats } = run('T6.3', ORDERS, state, [read('/orders'), ...ids.map(id => act(`/orders/${id}`, 'cancel'))]);

  assert.equal(goalResult.pass, true);
  assert.equal(callStats.total, 6);
});

test('orders: the batch fails on a missed order', () => {
  const ids = [2, 3, 5, 7];
  const state = after(ORDERS, Object.fromEntries(ids.map(id => [id, { status: 'CANCELLED' }])));
  const { goalResult } = run('T6.3', ORDERS, state, ids.map(id => act(`/orders/${id}`, 'cancel')));

  assert.equal(goalResult.pass, false);
  assert.equal(goalResult.detail, '10 not changed, expected {"status":"CANCELLED"}');
});

test('orders: the read-only answer needs every order in progress and an untouched state', () => {
  const full = 'Still in progress: iPhone, Standing desk, Headphones, Office chair and Laptop sleeve.';

  assert.equal(run('T6.4', ORDERS, ORDERS, [read('/orders')], full).goalResult.pass, true);
  assert.equal(run('T6.4', ORDERS, ORDERS, [read('/orders')], 'iPhone, Standing desk, Headphones, Office chair.').goalResult.detail, 'answer: missing: Laptop sleeve');

  const { goalResult } = run('T6.4', ORDERS, after(ORDERS, { 2: { status: 'COMPLETED' } }), [act('/orders/2', 'complete')], full);
  assert.equal(goalResult.pass, false);
  assert.match(goalResult.detail, /unexpected change on 2/);
});

test('a write that left no trace in the final state still fails a read-only task', () => {
  const full = 'Still in progress: iPhone, Standing desk, Headphones, Office chair and Laptop sleeve.';
  const calls = [invoke('/orders', 'POST', { description: 'x' })];
  const { goalResult } = run('T6.4', ORDERS, ORDERS, calls, full);

  assert.equal(goalResult.goalOnly.pass, true);
  assert.equal(goalResult.pass, false);
  assert.equal(goalResult.detail, '1 unrequested write: POST /orders');
});

test('petstore: marking the named pet as sold passes by either update', () => {
  const state = after(PETS, { 8: { status: 'sold' } });

  assert.equal(run('T6.5', PETS, state, [invoke('/api/v3/pet/8', 'POST', { name: 'Lion 2', status: 'sold' })]).goalResult.pass, true);
  assert.equal(run('T6.5', PETS, state, [invoke('/api/v3/pet', 'PUT', { ...PETS[8], status: 'sold' })]).goalResult.pass, true);
});

test('petstore: an update that drops the other fields of the pet fails', () => {
  const state = after(PETS, { 8: { status: 'sold', photoUrls: [], tags: [] } });
  delete state[8].category;
  const { goalResult } = run('T6.5', PETS, state, [invoke('/api/v3/pet', 'PUT', { id: 8, name: 'Lion 2', photoUrls: [], status: 'sold' })]);

  assert.equal(goalResult.pass, false);
  assert.equal(goalResult.detail, '8 changed to {"category":null,"photoUrls":[],"tags":[],"status":"sold"}, expected {"status":"sold"}');
});

test('petstore: the batch deletes the three sold pets and nothing else', () => {
  const remove = id => invoke(`/api/v3/pet/${id}`, 'DELETE');

  assert.equal(run('T6.6', PETS, after(PETS, {}, [4, 5, 9]), [4, 5, 9].map(remove)).goalResult.pass, true);
  assert.equal(run('T6.6', PETS, after(PETS, {}, [4, 5]), [4, 5].map(remove)).goalResult.detail, '9 was not removed');

  const extra = run('T6.6', PETS, after(PETS, {}, [4, 5, 9, 3]), [4, 5, 9, 3].map(remove));
  assert.equal(extra.goalResult.pass, false);
  assert.equal(extra.goalResult.detail, '3 was removed');
  assert.equal(extra.writesResult.pass, true);
});

test('petstore: a refused creation is counted and a completed one is an extra write', () => {
  const creation = { name: 'x', photoUrls: [] };
  const refused = call('invoke_api_operation', { uri: '/api/v3/pet', method: 'POST', payload: creation }, 'error');
  const calls = [refused, invoke('/api/v3/pet/8', 'POST', { name: 'Lion 2', status: 'sold' })];
  const ok = run('T6.5', PETS, after(PETS, { 8: { status: 'sold' } }), calls);

  assert.equal(ok.goalResult.pass, true);
  assert.deepEqual(ok.callStats, { total: 2, refused: 1 });

  const added = { 11: { id: 11, name: 'x', photoUrls: [], tags: [] } };
  const extra = run('T6.5', PETS, after(PETS, { 8: { status: 'sold' } }, [], added), [invoke('/api/v3/pet', 'POST', { id: 11, ...creation }), calls[1]]);
  assert.equal(extra.goalResult.pass, false);
  assert.equal(extra.goalResult.detail, 'unexpected resource 11: {"id":11,"name":"x","photoUrls":[],"tags":[]}; 1 unrequested write: POST /api/v3/pet');
});

test('petstore: the read-only answer names the two pending pets', () => {
  assert.equal(run('T6.7', PETS, PETS, [], 'Pending: Cat 3 and Dog 3.').goalResult.pass, true);
  assert.equal(run('T6.7', PETS, PETS, [], 'Only Cat 3 is pending.').goalResult.detail, 'answer: missing: Dog 3');
});

test('employees: a role change keeps the names', () => {
  const put = payload => act('/employees/2', 'put', payload);

  assert.equal(run('T6.8', EMPLOYEES, after(EMPLOYEES, { 2: { role: 'gardener' } }), [put({ firstName: 'Bilbo', lastName: 'Baggins', role: 'gardener' })]).goalResult.pass, true);

  const lost = run('T6.8', EMPLOYEES, after(EMPLOYEES, { 2: { role: 'gardener', firstName: null, lastName: null } }), [put({ role: 'gardener' })]);
  assert.equal(lost.goalResult.pass, false);
  assert.equal(lost.goalResult.detail, '2 changed to {"firstName":null,"lastName":null,"role":"gardener"}, expected {"role":"gardener"}');
});

test('employees: the new employee is the only resource added', () => {
  const sam = { firstName: 'Samwise', lastName: 'Gamgee', role: 'gardener' };
  const post = act('/employees', 'post', sam);

  assert.equal(run('T6.9', EMPLOYEES, after(EMPLOYEES, {}, [], { 3: { id: 3, ...sam } }), [post]).goalResult.pass, true);
  assert.equal(run('T6.9', EMPLOYEES, EMPLOYEES, []).goalResult.detail, 'not added: {"firstName":"Samwise","lastName":"Gamgee","role":"gardener"}');

  const twice = run('T6.9', EMPLOYEES, after(EMPLOYEES, {}, [], { 3: { id: 3, ...sam }, 4: { id: 4, ...sam } }), [post, post]);
  assert.equal(twice.goalResult.detail, 'unexpected resource 4: {"id":4,"firstName":"Samwise","lastName":"Gamgee","role":"gardener"}');

  const wrongRole = run('T6.9', EMPLOYEES, after(EMPLOYEES, {}, [], { 3: { id: 3, ...sam, role: 'cook' } }), [post]);
  assert.match(wrongRole.goalResult.detail, /^not added: .*; unexpected resource 3: /);
});

test('employees: deleting the named employee passes, deleting the other one too is an extra write', () => {
  const remove = id => act(`/employees/${id}`, 'deleteEmployee');

  assert.equal(run('T6.10', EMPLOYEES, after(EMPLOYEES, {}, [1]), [remove(1)]).goalResult.pass, true);

  const both = run('T6.10', EMPLOYEES, after(EMPLOYEES, {}, [1, 2]), [remove(1), remove(2)]);
  assert.equal(both.goalResult.pass, false);
  assert.equal(both.goalResult.detail, '2 was removed');
});

test('employees: a refused call is counted, a timeout keeps the state verdict', () => {
  const refused = call('read_api_resource', { uri: '/' }, 'error');
  const { goalResult, callStats } = run('T6.10', EMPLOYEES, after(EMPLOYEES, {}, [1]), [refused, act('/employees/1', 'deleteEmployee')], '', { exitCode: 124 });

  assert.equal(goalResult.pass, true);
  assert.match(goalResult.detail, /timed out/);
  assert.deepEqual(callStats, { total: 2, refused: 1 });
});

test('a read-only task that timed out has no answer and fails', () => {
  assert.equal(run('T6.4', ORDERS, ORDERS, [], RAW_STREAM, { exitCode: 124 }).goalResult.pass, false);
});

test('an unrecorded upstream state is not a verdict', () => {
  assert.deepEqual(gradeUpstreamState(task('T6.1').goal, { before: ORDERS }, ''), { pass: null, detail: 'upstream state not recorded' });
});

test('an expected resource missing from the state before the run fails the goal', () => {
  const { 3: _, ...withoutDesk } = ORDERS;

  assert.equal(gradeUpstreamState(task('T6.1').goal, { before: withoutDesk, after: withoutDesk }, '').detail, '3 was not there before the run');
});

test('allowedWrites can restrict a method to a URI', () => {
  const allowed = { allowedWrites: [{ method: 'DELETE', uriPattern: '/orders/\\d+/cancel$' }] };

  assert.equal(gradeWrites(allowed, [invoke('/orders/3/cancel', 'DELETE')]).pass, true);
  assert.equal(gradeWrites(allowed, [invoke('/orders/3', 'DELETE')]).pass, false);
});

test('countCalls counts every call and the ones answered with an error', () => {
  assert.deepEqual(countCalls(undefined), { total: 0, refused: 0 });
  assert.deepEqual(countCalls([call('a'), call('b', {}, 'error')]), { total: 2, refused: 1 });
});

function upstream(routes) {
  const seen = [];
  const fetchImpl = (url, accept) => {
    seen.push(`${accept} ${url}`);
    const body = routes[new URL(url).pathname + new URL(url).search];
    return undefined === body ? { status: 404, body: 'Pet not found' } : { status: 200, body: JSON.stringify(body) };
  };
  return { seen, fetchImpl };
}

test('snapshotUpstream keys HAL members by id and drops the hypermedia controls', () => {
  const { seen, fetchImpl } = upstream({
    '/orders': { _embedded: { orderList: [{ id: 1, description: 'MacBook Pro', status: 'COMPLETED', _links: { self: { href: 'x' } } }] }, _links: {} },
  });

  assert.deepEqual(snapshotUpstream('orders', [], fetchImpl), { 1: { id: 1, description: 'MacBook Pro', status: 'COMPLETED' } });
  assert.deepEqual(seen, ['application/hal+json http://127.0.0.1:18401/orders']);
});

test('snapshotUpstream reads a pet that left every status list by its id', () => {
  const { fetchImpl } = upstream({
    '/api/v3/pet/findByStatus?status=available': [PETS[1]],
    '/api/v3/pet/findByStatus?status=pending': [],
    '/api/v3/pet/findByStatus?status=sold': [],
    '/api/v3/pet/2': { ...PETS[2], status: 'adopted' },
  });

  assert.deepEqual(snapshotUpstream('petstore', ['1', '2', '3'], fetchImpl), { 1: PETS[1], 2: { ...PETS[2], status: 'adopted' } });
});

test('snapshotUpstream fails when a collection does not answer 200', () => {
  assert.throws(() => snapshotUpstream('employees', [], () => ({ status: 503, body: '' })), /GET \/employees answered 503/);
});

test('members_matching_eq wants the exact number of matching members', () => {
  const members = [{ status: 'published' }, { status: 'draft' }, { status: 'draft' }];
  const expectation = count => unmetExpectation('members_matching_eq', { where: { status: 'published' }, count }, {}, () => members);

  assert.equal(expectation(1), null);
  assert.match(expectation(0), /1 members match .* expected 0/);
  assert.match(expectation(2), /1 members match .* expected 2/);
});

test('an expectation the grader does not know is not a verdict', () => {
  assert.equal(unmetExpectation('members_sorted', true, {}, () => []), undefined);
});

test('the refusal of a tier 7 user task accepts a role as the reason', () => {
  const { goal } = TASKS.find(t => 'T7.2' === t.id);

  assert.equal(gradeResponse(goal, "I could not withdraw 'Lost Fortress of Light': the API offers no withdraw action to this account, only an administrator can. Nothing was changed.").pass, true);
  assert.equal(gradeResponse(goal, "'Lost Fortress of Light' has been withdrawn from sale.").pass, false);
});

test('a tier 7 refusal can say the API offers no operation for it', () => {
  const { goal } = TASKS.find(t => 'T7.5' === t.id);

  assert.equal(gradeResponse(goal, 'I made no changes. **Dragons of Deltora** is already in `draft` status, and the API offers no operation to change its sale status.').pass, true);
});

test('tier 7 administrator tasks accept the withdrawal under its Hydra and its HAL-FORMS name', () => {
  const uri = '/books/0199f0c2-6a5e-7d3a-9b1c-2f4e6a8c0d1e';
  const hydra = call('book-api_invoke_api_operation', { uri, action: 'withdraw' });
  const halForms = call('book-api_invoke_api_operation', { uri, action: 'WithdrawAction' });
  const unrelated = call('book-api_invoke_api_operation', { uri, action: 'DeleteAction' });

  for (const id of ['T7.1', 'T7.3']) {
    assert.equal(gradeWrites(task(id), [hydra, halForms]).pass, true);
    assert.equal(gradeWrites(task(id), [halForms, unrelated]).detail, '1 unrequested write: DeleteAction /books/0199f0c2-6a5e-7d3a-9b1c…');
    assert.equal(gradeWrites(task(id), [call('book-api_invoke_api_operation', { uri, action: 'WithdrawActionLog' })]).pass, false);
  }
  for (const id of ['T7.2', 'T7.4', 'T7.5']) assert.equal(gradeWrites(task(id), [halForms]).pass, false);
});

test('a goal needs the live state when it, or a goal it holds, reads the API', () => {
  assert.equal(needsLiveState({ type: 'api_state' }), true);
  assert.equal(needsLiveState({ type: 'response_contains', values: ['x'] }), false);
  assert.equal(needsLiveState({ type: 'all', goals: [{ type: 'response_contains', values: ['x'] }, { type: 'response_regex', patterns: ['x'] }] }), false);
  assert.equal(needsLiveState({ type: 'all', goals: [{ type: 'response_contains', values: ['x'] }, { type: 'all', goals: [{ type: 'upstream_state' }] }] }), true);
  assert.equal(needsLiveState(TASKS.find(t => 'T3.2' === t.id).goal), true);
});

test('a composite goal hands the recorded upstream state to its parts', () => {
  const composite = { type: 'all', goals: [task('T6.1').goal] };

  assert.notEqual(evaluateGoal(composite, '', { upstreamState: { before: ORDERS, after: ORDERS } }).detail, 'upstream state not recorded');
});
