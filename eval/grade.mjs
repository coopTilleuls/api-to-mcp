/**
 * Goal grading shared by run.mjs (live, right after a run) and analyze.mjs (offline regrade).
 * Response goals can be regraded from a stored response; API state goals only live, the DB is reset after each run.
 */

import { execFileSync } from 'node:child_process';

import { DEMO_BASE_URL } from './config.mjs';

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

export function evaluateGoal(goal, response) {
  switch (goal.type) {
    case 'api_state':
      return verifyApiState(goal);
    case 'api_state_chained':
      return verifyApiStateChained(goal);
    case 'all': {
      for (const g of goal.goals) {
        const result = evaluateGoal(g, response);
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
  const { action, method } = call.input ?? {};
  return allowedWrites.some(entry => {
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

const STATE_GOALS = new Set(['api_state', 'api_state_chained']);

/**
 * Final verdict of a run: the goal result combined with the writes and the timeout. `goalResult.goalOnly` keeps the
 * verdict of the goal alone, which is what an offline regrade starts from for goals that need the live API state.
 *
 * @returns {{goalResult: {pass: boolean|null, detail: string, goalOnly: object}, writesResult: object}}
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

  return { goalResult: { ...verdict, goalOnly: goal }, writesResult };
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

export function verifyApiState(goal) {
  try {
    const data = fetchJsonLd(goal.url);
    let members;
    const getMembers = () => (members ??= allMembers(data, goal.url));

    for (const [key, expected] of Object.entries(goal.expect)) {
      if (key === 'hydra:totalItems') {
        const actual = data['hydra:totalItems'];
        if (actual !== expected) {
          return { pass: false, detail: `hydra:totalItems: expected ${expected}, got ${actual}` };
        }
      } else if (key === 'hydra:totalItems_gte') {
        const actual = data['hydra:totalItems'];
        if (actual < expected) {
          return { pass: false, detail: `hydra:totalItems: expected >= ${expected}, got ${actual}` };
        }
      } else if (key === 'member_matches') {
        if (!getMembers().some(m => memberMatches(m, expected))) {
          return { pass: false, detail: `no member matches ${JSON.stringify(expected)}` };
        }
      } else if (key === 'members_matching_gte') {
        const count = getMembers().filter(m => memberMatches(m, expected.where)).length;
        if (count < expected.count) {
          return { pass: false, detail: `${count} members match ${JSON.stringify(expected.where)}, expected >= ${expected.count}` };
        }
      } else if (key === 'member_condition_contains') {
        if (!getMembers().some(m => memberMatches(m, { condition: expected }))) {
          return { pass: false, detail: `no member has condition containing "${expected}"` };
        }
      } else if (key === 'all_members_condition_contains') {
        if (getMembers().length === 0) {
          return { pass: false, detail: 'no members found' };
        }
        if (!getMembers().every(m => memberMatches(m, { condition: expected }))) {
          return { pass: false, detail: `not all members have condition containing "${expected}"` };
        }
      } else if (key === 'member_body_contains') {
        if (!getMembers().some(m => memberMatches(m, { body: expected }))) {
          return { pass: false, detail: `no member has body containing "${expected}"` };
        }
      } else {
        return { pass: null, detail: `unknown expectation: ${key}` };
      }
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
