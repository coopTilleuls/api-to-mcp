#!/usr/bin/env node
// No model involved: `snapshot <producer>` prints the state of a producer, `grade <task> <before.json> <calls.ndjson>
// [answer]` grades the state it is in now, with tool calls recorded by hand, the way run.mjs grades a run.
import { readFileSync } from 'node:fs';

import { gradeRun, gradeUpstreamState, snapshotUpstream } from '../../grade.mjs';
import { TASKS } from '../../tasks.mjs';

const [command, ...args] = process.argv.slice(2);

if ('snapshot' === command) {
  console.log(JSON.stringify(snapshotUpstream(args[0])));
} else if ('grade' === command) {
  const [taskId, beforeFile, callsFile, response = ''] = args;
  const task = TASKS.find(t => taskId === t.id);
  const before = JSON.parse(readFileSync(beforeFile, 'utf-8'));
  const clientToolCalls = readFileSync(callsFile, 'utf-8').split('\n').filter(Boolean).map(line => JSON.parse(line));
  const upstreamState = { before, after: snapshotUpstream(task.producer, Object.keys(before)) };
  const { goalResult, writesResult, callStats } = gradeRun(task, {
    goalOnly: gradeUpstreamState(task.goal, upstreamState, response),
    response,
    exitCode: 0,
    clientToolCalls,
  });
  console.log(JSON.stringify({ task: taskId, pass: goalResult.pass, detail: goalResult.detail, writes: writesResult.detail, callStats }));
} else {
  console.error('usage: state.mjs snapshot <producer> | grade <task> <before.json> <calls.ndjson> [answer]');
  process.exit(2);
}
