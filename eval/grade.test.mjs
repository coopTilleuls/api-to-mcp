import assert from 'node:assert/strict';
import { test } from 'node:test';

import { gradeResponse } from './grade.mjs';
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
  assert.deepEqual(TASKS.filter(t => t.optIn).map(t => t.id), ['T5.1', 'T5.2', 'T5.3', 'T5.4']);
  assert.equal(TASKS.filter(t => !t.optIn).length, 19);
});
