import assert from 'node:assert/strict';
import { test } from 'node:test';

import { allMembers, extractMembers, gradeResponse, gradeRun, gradeWrites } from './grade.mjs';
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
  assert.deepEqual(TASKS.filter(t => t.optIn).map(t => t.id), ['T5.1', 'T5.2', 'T5.3', 'T5.4', 'T5.5']);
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
