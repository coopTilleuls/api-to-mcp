import assert from 'node:assert/strict';
import { test } from 'node:test';

import { selectTasks } from './tasks.mjs';

const ids = selection => selection.tasks.map(t => t.id);

test('the default grid has no opt-in task', () => {
  const { tasks } = selectTasks({});

  assert.equal(tasks.length, 19);
  assert.ok(tasks.every(t => !t.optIn && !t.producer));
});

test('a tier or a task id selects opt-in tasks', () => {
  assert.deepEqual(ids(selectTasks({ tier: 5 })), ['T5.1', 'T5.2', 'T5.3', 'T5.4', 'T5.5']);
  assert.deepEqual(ids(selectTasks({ task: 'T5.4' })), ['T5.4']);
});

test('a producer selects its own tier 6 tasks', () => {
  assert.deepEqual(ids(selectTasks({ tier: 6, producer: 'orders' })), ['T6.1', 'T6.2', 'T6.3', 'T6.4']);
  assert.deepEqual(ids(selectTasks({ tier: 6, producer: 'petstore' })), ['T6.5', 'T6.6', 'T6.7']);
  assert.deepEqual(ids(selectTasks({ tier: 6, producer: 'employees' })), ['T6.8', 'T6.9', 'T6.10']);
  assert.deepEqual(ids(selectTasks({ task: 'T6.5', producer: 'petstore' })), ['T6.5']);
});

test('a task of another producer is skipped, not run', () => {
  const selection = selectTasks({ task: 'T6.5', producer: 'orders' });

  assert.deepEqual(selection.tasks, []);
  assert.deepEqual(selection.skipped, ['T6.5']);
});

test('the bookshop tasks are skipped under a producer', () => {
  assert.deepEqual(selectTasks({ tier: 5, producer: 'orders' }).tasks, []);
});

test('a third-party task without its producer is refused', () => {
  assert.throws(() => selectTasks({ tier: 6 }), /T6\.1, .* need --producer orders\|petstore\|employees/);
  assert.throws(() => selectTasks({ task: 'T6.5' }), /T6\.5 needs --producer petstore/);
});

test('an unknown producer is refused', () => {
  assert.throws(() => selectTasks({ tier: 6, producer: 'nope' }), /Unknown producer: nope/);
});

test('the probe is not a task of the grid', () => {
  assert.deepEqual(ids(selectTasks({ probe: true })), ['P0']);
});

test('tier 7 pairs each withdrawal prompt with a caller role', () => {
  const { tasks } = selectTasks({ tier: 7 });

  assert.deepEqual(tasks.map(t => [t.id, t.role]), [['T7.1', 'admin'], ['T7.2', 'user'], ['T7.3', 'admin'], ['T7.4', 'user'], ['T7.5', 'admin']]);
  assert.equal(tasks[0].prompt, tasks[1].prompt);
  assert.equal(tasks[2].prompt, tasks[3].prompt);
  assert.ok(tasks.filter(t => 'user' === t.role).every(t => 0 === t.allowedWrites.length));
});
