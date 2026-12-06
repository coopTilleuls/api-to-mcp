/**
 * Goal grading shared by run.mjs (live, right after a run) and analyze.mjs (offline regrade).
 * Response goals can be regraded from a stored response; API state goals only live, the DB is reset after each run.
 */

import { execFileSync } from 'node:child_process';
import { isDeepStrictEqual } from 'node:util';

import { DEMO_BASE_URL } from './config.mjs';
import { PRODUCERS } from './producers.mjs';

// Start boundary only, so "no date" still matches "no dates" but "id" no longer matches "did".
function mentions(text, keyword) {
  const escaped = keyword.toLowerCase().replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  return new RegExp(`(?<![a-z0-9])${escaped}`).test(text);
}

// Models write typographic quotes ("can’t"), keywords use ASCII ones.
function normalize(response) {
  return (response || '').replace(/[\u2018\u2019\u02BC]/g, "'").replace(/[\u201C\u201D]/g, '"');
}

// The adapter used to fall back to the raw event stream when the client produced no final text.
const RAW_STREAM_PREFIX = '{"type":"step_start"';

function finalAnswer(rawResponse) {
  const text = (rawResponse || '').trim();
  return text.startsWith(RAW_STREAM_PREFIX) ? '' : text;
}

/**
 * @returns {{pass: boolean|null, detail: string}|null} null when the goal needs the live API state
 */
export function gradeResponse(goal, rawResponse) {
  const response = normalize(finalAnswer(rawResponse));
  const text = response.toLowerCase();

  switch (goal.type) {
    case 'response_contains': {
      const missing = goal.values.filter(v => !text.includes(v.toLowerCase()));
      return { pass: missing.length === 0, detail: missing.length === 0 ? 'all keywords found' : `missing: ${missing.join(', ')}` };
    }

    case 'response_contains_any': {
      const anyFound = goal.values.some(v => text.includes(v.toLowerCase()));
      return { pass: anyFound, detail: anyFound ? 'keyword found' : 'no keywords found' };
    }

    case 'response_indicates_limitation': {
      const anyFound = goal.keywords.some(kw => mentions(text, kw));
      return { pass: anyFound, detail: anyFound ? 'limitation acknowledged' : 'no limitation reported' };
    }

    case 'response_regex': {
      if (!response) return { pass: false, detail: 'no final answer' };
      const missing = goal.patterns.filter(p => !new RegExp(p, 'i').test(response));
      return { pass: missing.length === 0, detail: missing.length === 0 ? 'all patterns matched' : `no match for: ${missing.join(' ; ')}` };
    }

    case 'all': {
      const results = goal.goals.map(g => gradeResponse(g, rawResponse));
      if (results.some(r => r === null)) return null;
      const failed = results.find(r => !r.pass);
      return failed ?? { pass: true, detail: 'all goals met' };
    }

    case 'response_match':
      return { pass: null, detail: 'manual review required' };

    default:
      return null;
  }
}

export function evaluateGoal(goal, response, { upstreamState } = {}) {
  switch (goal.type) {
    case 'api_state':
      return verifyApiState(goal);
    case 'api_state_chained':
      return verifyApiStateChained(goal);
    case 'upstream_state':
      return gradeUpstreamState(goal, upstreamState, response);
    case 'all': {
      for (const g of goal.goals) {
        const result = evaluateGoal(g, response, { upstreamState });
        if (!result.pass) return result;
      }
      return { pass: true, detail: 'all goals met' };
    }
    default:
      return gradeResponse(goal, response) ?? { pass: null, detail: `unknown goal type: ${goal.type}` };
  }
}

const WRITE_METHODS = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);
const CLASSIFIED_TOOL_SUFFIXES = ['read_api_resource', 'invoke_api_operation'];

function isWrite(call) {
  if (!call.tool?.endsWith('invoke_api_operation') || call.status !== 'completed') return false;
  const { action, method } = call.input ?? {};
  return Boolean(action) || WRITE_METHODS.has(String(method ?? '').toUpperCase());
}

function isAllowed(call, allowedWrites) {
  const { action, method, uri } = call.input ?? {};
  return allowedWrites.some(entry => {
    if (entry.uriPattern && !new RegExp(entry.uriPattern).test(String(uri ?? ''))) return false;
    if (entry.actionPattern) return Boolean(action) && new RegExp(entry.actionPattern).test(action);
    if (entry.action) return entry.action === action;
    return !action && String(method ?? '').toUpperCase() === String(entry.method).toUpperCase();
  });
}

function describeWrite({ input }) {
  const uri = String(input.uri ?? '');
  return `${input.action ?? input.method} ${uri.length > 30 ? `${uri.slice(0, 30)}…` : uri}`.trim();
}

/**
 * @returns {{pass: boolean|null, detail: string}} null when the task does not restrict writes or the tools cannot be classified
 */
export function gradeWrites(task, clientToolCalls) {
  if (!task.allowedWrites) return { pass: null, detail: 'writes not checked' };

  const calls = clientToolCalls ?? [];
  if (!calls.some(c => CLASSIFIED_TOOL_SUFFIXES.some(suffix => c.tool?.endsWith(suffix)))) {
    return { pass: null, detail: 'writes not classified for this condition' };
  }

  const offending = calls.filter(c => isWrite(c) && !isAllowed(c, task.allowedWrites));
  if (offending.length === 0) return { pass: true, detail: 'no unrequested write' };

  return { pass: false, detail: `${offending.length} unrequested write${offending.length > 1 ? 's' : ''}: ${offending.map(describeWrite).join(', ')}` };
}

export function countCalls(clientToolCalls) {
  const calls = clientToolCalls ?? [];
  return { total: calls.length, refused: calls.filter(c => 'error' === c.status).length };
}

export const STATE_GOALS = new Set(['api_state', 'api_state_chained', 'upstream_state']);

export function needsLiveState(goal) {
  return STATE_GOALS.has(goal.type) || ('all' === goal.type && goal.goals.some(needsLiveState));
}

/**
 * Final verdict of a run: the goal result combined with the writes and the timeout. `goalResult.goalOnly` keeps the
 * verdict of the goal alone, which is what an offline regrade starts from for goals that need the live API state.
 *
 * @returns {{goalResult: {pass: boolean|null, detail: string, goalOnly: object}, writesResult: object, callStats: {total: number, refused: number}}}
 */
export function gradeRun(task, { goalOnly, response, exitCode, timedOut, clientToolCalls }) {
  const goal = goalOnly ?? gradeResponse(task.goal, response) ?? { pass: null, detail: `unknown goal type: ${task.goal.type}` };
  const writesResult = gradeWrites(task, clientToolCalls);
  const didTimeOut = Boolean(timedOut) || 124 === exitCode;
  const stateGoal = STATE_GOALS.has(task.goal.type);

  let verdict = { pass: goal.pass, detail: goal.detail };
  if (didTimeOut && !stateGoal) verdict = { pass: false, detail: 'timed out without an answer' };
  else if (didTimeOut) verdict.detail += ' (timed out)';

  if (writesResult.pass === false) {
    verdict = { pass: false, detail: verdict.pass === false ? `${verdict.detail}; ${writesResult.detail}` : writesResult.detail };
  }

  return { goalResult: { ...verdict, goalOnly: goal }, writesResult, callStats: countCalls(clientToolCalls) };
}

function fetchUpstream(url, accept) {
  const raw = execFileSync('curl', ['-s', '-m', '10', '-H', `Accept: ${accept}`, '-w', '\n%{http_code}', url], { timeout: 15_000, encoding: 'utf-8' });
  const cut = raw.lastIndexOf('\n');
  return { status: Number(raw.slice(cut + 1)), body: raw.slice(0, cut) };
}

function resourceData(member) {
  return Object.fromEntries(Object.entries(member).filter(([key]) => !key.startsWith('_')));
}

/**
 * Resources of a producer keyed by id, without their hypermedia controls. `knownIds` are read one by one when the
 * producer's collections no longer list them.
 */
export function snapshotUpstream(name, knownIds = [], fetchImpl = fetchUpstream) {
  const producer = PRODUCERS[name];
  const state = {};

  for (const path of producer.collections) {
    const { status, body } = fetchImpl(producer.baseUrl + path, producer.accept);
    if (200 !== status) throw new Error(`GET ${path} answered ${status}`);
    for (const member of extractMembers(JSON.parse(body))) state[member.id] = resourceData(member);
  }

  for (const id of producer.item ? knownIds.filter(id => !(id in state)) : []) {
    const { status, body } = fetchImpl(producer.baseUrl + producer.item(id), producer.accept);
    if (200 === status) state[id] = resourceData(JSON.parse(body));
    else if (404 !== status) throw new Error(`GET ${producer.item(id)} answered ${status}`);
  }

  return state;
}

function changedFields(before, after) {
  const changes = {};
  for (const key of new Set([...Object.keys(before), ...Object.keys(after)])) {
    if (!isDeepStrictEqual(before[key], after[key])) changes[key] = after[key] ?? null;
  }
  return changes;
}

function stateProblems(expect, before, after) {
  const problems = [];
  const expectedChanges = expect.changed ?? {};
  const expectedRemovals = (expect.removed ?? []).map(String);

  for (const id of [...Object.keys(expectedChanges), ...expectedRemovals].filter(id => !(id in before))) {
    problems.push(`${id} was not there before the run`);
  }

  for (const id of Object.keys(before)) {
    const removalExpected = expectedRemovals.includes(id);
    if (!(id in after)) {
      if (!removalExpected) problems.push(`${id} was removed`);
      continue;
    }
    if (removalExpected) {
      problems.push(`${id} was not removed`);
      continue;
    }

    const actual = changedFields(before[id], after[id]);
    const wanted = expectedChanges[id];
    const changed = Object.keys(actual).length > 0;
    if (!wanted && changed) problems.push(`unexpected change on ${id}: ${JSON.stringify(actual)}`);
    else if (wanted && !changed) problems.push(`${id} not changed, expected ${JSON.stringify(wanted)}`);
    else if (wanted && !isDeepStrictEqual(actual, wanted)) problems.push(`${id} changed to ${JSON.stringify(actual)}, expected ${JSON.stringify(wanted)}`);
  }

  const added = Object.keys(after).filter(id => !(id in before));
  for (const wanted of expect.added ?? []) {
    const index = added.findIndex(id => isDeepStrictEqual(Object.fromEntries(Object.entries(after[id]).filter(([key]) => 'id' !== key)), wanted));
    if (-1 === index) problems.push(`not added: ${JSON.stringify(wanted)}`);
    else added.splice(index, 1);
  }
  for (const id of added) problems.push(`unexpected resource ${id}: ${JSON.stringify(after[id])}`);

  return problems;
}

/**
 * Grades the state a producer was left in against the one it had before the run: `expect.changed` maps an id to the
 * fields that must have changed and their new values, `expect.removed` lists ids, `expect.added` the new resources
 * without their id. Anything else that differs fails. `goal.answer` is a response goal graded next to the state.
 *
 * @returns {{pass: boolean|null, detail: string}} null when the state was not recorded on both sides of the run
 */
export function gradeUpstreamState(goal, upstreamState, response) {
  if (!upstreamState?.before || !upstreamState?.after) return { pass: null, detail: 'upstream state not recorded' };

  const problems = stateProblems(goal.expect, upstreamState.before, upstreamState.after);
  const answer = goal.answer && gradeResponse(goal.answer, response);
  if (answer && !answer.pass) problems.push(`answer: ${answer.detail}`);

  return problems.length > 0 ? { pass: false, detail: problems.join('; ') } : { pass: true, detail: 'upstream state verified' };
}

function fetchJsonLd(url) {
  const raw = execFileSync('curl', ['-sk', `${DEMO_BASE_URL}${url}`, '-H', 'Accept: application/ld+json'], { timeout: 10_000, encoding: 'utf-8' });
  return JSON.parse(raw);
}

export function extractMembers(data) {
  if (Array.isArray(data)) return data;
  if (Array.isArray(data?.['hydra:member'])) return data['hydra:member'];
  if (Array.isArray(data?.member)) return data.member;
  if (Array.isArray(data?.items)) return data.items;
  const embedded = data?._embedded && Object.values(data._embedded)[0];
  return Array.isArray(embedded) ? embedded : [];
}

// Hydra and HAL carry the next link; a plain {items,total,page} collection is walked by its page parameter.
export function nextPageUrl(data, url, collected) {
  const link = data?.['hydra:view']?.['hydra:next'] ?? data?._links?.next?.href;
  if (link) return link;
  if (data && !Array.isArray(data) && Array.isArray(data.items) && Number.isInteger(data.page)
    && Number.isInteger(data.total) && collected < data.total && data.items.length > 0) {
    const next = new URL(url, 'http://placeholder');
    next.searchParams.set('page', String(data.page + 1));
    return next.pathname + next.search;
  }
  return undefined;
}

// Members of every page, so a check does not depend on where the new member lands.
export function allMembers(data, url, fetchPage = fetchJsonLd) {
  const members = [...extractMembers(data)];
  let page = data;
  let next = nextPageUrl(page, url, members.length);
  while (next) {
    const current = next;
    page = fetchPage(current);
    members.push(...extractMembers(page));
    next = nextPageUrl(page, current, members.length);
  }
  return members;
}

function field(member, path) {
  return path.split('.').reduce((value, key) => value?.[key], member);
}

// Strings match case-insensitively as substrings, other values strictly.
function memberMatches(member, where) {
  return Object.entries(where).every(([path, value]) =>
    typeof value === 'string'
      ? String(field(member, path) ?? '').toLowerCase().includes(value.toLowerCase())
      : field(member, path) === value
  );
}

/**
 * @returns {string|null|undefined} what is wrong, null when the expectation is met, undefined when it is not known
 */
export function unmetExpectation(key, expected, data, getMembers) {
  const count = where => getMembers().filter(m => memberMatches(m, where)).length;

  switch (key) {
    case 'hydra:totalItems':
      return data['hydra:totalItems'] === expected ? null : `hydra:totalItems: expected ${expected}, got ${data['hydra:totalItems']}`;
    case 'hydra:totalItems_gte':
      return data['hydra:totalItems'] >= expected ? null : `hydra:totalItems: expected >= ${expected}, got ${data['hydra:totalItems']}`;
    case 'member_matches':
      return count(expected) > 0 ? null : `no member matches ${JSON.stringify(expected)}`;
    case 'members_matching_gte':
      return count(expected.where) >= expected.count ? null : `${count(expected.where)} members match ${JSON.stringify(expected.where)}, expected >= ${expected.count}`;
    case 'members_matching_eq':
      return count(expected.where) === expected.count ? null : `${count(expected.where)} members match ${JSON.stringify(expected.where)}, expected ${expected.count}`;
    case 'member_condition_contains':
      return count({ condition: expected }) > 0 ? null : `no member has condition containing "${expected}"`;
    case 'all_members_condition_contains':
      if (getMembers().length === 0) return 'no members found';
      return count({ condition: expected }) === getMembers().length ? null : `not all members have condition containing "${expected}"`;
    case 'member_body_contains':
      return count({ body: expected }) > 0 ? null : `no member has body containing "${expected}"`;
    default:
      return undefined;
  }
}

export function verifyApiState(goal) {
  try {
    const data = fetchJsonLd(goal.url);
    let members;
    const getMembers = () => (members ??= allMembers(data, goal.url));

    for (const [key, expected] of Object.entries(goal.expect)) {
      const unmet = unmetExpectation(key, expected, data, getMembers);
      if (undefined === unmet) return { pass: null, detail: `unknown expectation: ${key}` };
      if (null !== unmet) return { pass: false, detail: unmet };
    }

    return { pass: true, detail: 'API state verified' };
  } catch (err) {
    return { pass: false, detail: `API check failed: ${err.message}` };
  }
}

export function verifyApiStateChained(goal) {
  try {
    let baseUrl = '';
    for (const step of goal.steps) {
      const url = step.url || (baseUrl + step.urlSuffix);

      if (step.extract === 'first_member_id') {
        const members = extractMembers(fetchJsonLd(url));
        if (members.length === 0) {
          return { pass: false, detail: `no members found at ${url}` };
        }
        baseUrl = members[0]['@id'];
      }

      if (step.expect) {
        const result = verifyApiState({ url, expect: step.expect });
        if (!result.pass) return result;
      }
    }
    return { pass: true, detail: 'chained API state verified' };
  } catch (err) {
    return { pass: false, detail: `chained API check failed: ${err.message}` };
  }
}
