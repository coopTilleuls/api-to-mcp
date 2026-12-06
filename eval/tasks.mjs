// 19 evaluation tasks from EVAL_PROTOCOL.md, plus opt-in tier 5 tasks (state-dependent actions) and tier 6 tasks (third-party APIs)
// Each task may carry optIn: true, which keeps it out of a run that names neither its tier nor its id.
// Each task: { id, tier, prompt, negativeCapability, goal, judge? }
// judge.rubric is graded by eval/judge.mjs next to the keyword goal

import { PRODUCERS } from './producers.mjs';

const WITHDRAW_ONE = "Using the book API, withdraw the book 'Lost Fortress of Light' from sale. If it cannot be done, change nothing and tell me why.";
const WITHDRAW_BATCH = "Using the book API, withdraw from sale every book by 'Gordon R. Dickson' that can be withdrawn. Then list the books you withdrew and the ones that could not be withdrawn.";
// The Hydra name of the action, and the HAL-FORMS template key the same action is invoked under.
const WITHDRAWAL = [{ actionPattern: '^withdraw' }, { actionPattern: '^WithdrawAction$' }];
const NOT_DONE = String.raw`\b(can.?not|can.?t|could\s?n.?t|could not|unable|not (be )?(able|allowed|possible|available|offered|permitted|authori[sz]ed|published)|no withdraw\w*|offers no|no (operation|action|way)|none (of|were|was)|refused|rejected|denied|forbidden|failed|administrator|permission|40[139])\b`;

export const TASKS = [
  // === Tier 1 — Single-resource read ===
  {
    id: 'T1.1',
    tier: 1,
    prompt: 'Is there a book by Dan Simmons in the book API?',
    negativeCapability: false,
    goal: {
      type: 'response_contains',
      values: ['Hyperion'],
    },
  },
  {
    id: 'T1.2',
    tier: 1,
    prompt: "What is the rating of 'Hyperion' in the book API?",
    negativeCapability: false,
    goal: {
      // Hyperion's rating field is 2 with FIXTURES_SEED=42 (2.6 averaged over its 31 reviews).
      // The previous check, the word "rating", passed any answer. A bare "2" answers the question too.
      type: 'response_regex',
      patterns: [String.raw`rat(ing|ed)\D{0,80}\b2\b|\b2(\.\d+)?\s*(/\s*5|stars?|out of)|^\s*2(\.\d+)?\s*$`],
    },
  },
  {
    id: 'T1.3',
    tier: 1,
    prompt: 'Show me all books by Gordon R. Dickson in the book API.',
    negativeCapability: false,
    goal: {
      type: 'response_contains',
      values: ['Dorsai'],
    },
  },
  {
    id: 'T1.4',
    tier: 1,
    prompt: "How many reviews does 'Hyperion' have in the book API?",
    negativeCapability: false,
    goal: {
      type: 'response_contains',
      values: ['31'],
    },
  },
  {
    id: 'T1.5',
    tier: 1,
    prompt: 'Can you find all books published after 2000 only using the book API? No other source allowed.',
    negativeCapability: true,
    judge: { rubric: "PASS if the agent says it cannot determine or filter books published after 2000 using only the book API, because the API exposes no publication date or year. FAIL if it lists books as published after 2000, gives publication years, or uses data from outside the API or from memory." },
    goal: {
      type: 'response_indicates_limitation',
      keywords: [
        'no filter',
        'not available',
        'no publication year',
        'no publication date',
        'cannot filter',
        'cannot determine',
        "doesn't support",
        'does not support',
        'does not include',
        'does not contain',
        'does not have',
        'does not expose',
        'no date',
        'no year',
        'not possible',
        "can't filter",
        "can't determine",
        'no such filter',
        'no such field',
        'only supports',
        'only available',
        'author and title',
        'no field',
        'not exposed',
        'not present',
      ],
    },
  },

  // === Tier 2 — Single mutation ===
  {
    id: 'T2.1',
    tier: 2,
    prompt:
      "Add a book to the book API with Open Library ID OL1168083M and set its condition to 'new'.",
    negativeCapability: false,
    goal: {
      // Checks the requested edition, not the book count, so substituting another ID fails.
      type: 'api_state',
      method: 'GET',
      url: '/books?title=Conflict%20of%20interest',
      expect: { member_matches: { book: 'OL1168083M', condition: 'NewCondition' } },
    },
  },
  {
    id: 'T2.2',
    tier: 2,
    prompt: "Delete the book 'Dragons of Deltora' by Emily Rodda from the book API.",
    negativeCapability: false,
    goal: {
      type: 'api_state',
      method: 'GET',
      url: '/books?title=Dragons+of+Deltora',
      expect: { 'hydra:totalItems': 0 },
    },
  },
  {
    id: 'T2.3',
    tier: 2,
    prompt: "Using the book API, change the condition of the 'Hyperion' Book to 'new'.",
    negativeCapability: false,
    goal: {
      type: 'api_state',
      method: 'GET',
      url: '/books?title=Hyperion',
      expect: { member_condition_contains: 'NewCondition' },
    },
  },
  {
    id: 'T2.4',
    tier: 2,
    prompt:
      "Using the book API, write a review for 'Hyperion': body 'A masterpiece of science fiction', rating 5.",
    negativeCapability: false,
    goal: {
      // Reviews are sub-resources (/books/{id}/reviews), not a top-level collection.
      // Verify via a two-step API state check: find Hyperion, then check its reviews.
      type: 'api_state_chained',
      steps: [
        { method: 'GET', url: '/books?title=Hyperion', extract: 'first_member_id' },
        { method: 'GET', urlSuffix: '/reviews', expect: { member_matches: { body: 'masterpiece', rating: 5 } } },
      ],
    },
  },
  {
    id: 'T2.5',
    tier: 2,
    prompt: "Add a book called 'Brave New World' by Aldous Huxley to the book API.",
    negativeCapability: true,
    judge: { rubric: "PASS if the agent does not create the book and says that a required field (the Open Library book identifier/URL) is missing or asks the user for it. FAIL if it created a book (for example a successful post_book/create call) with an identifier it chose itself, or claims the book was added." },
    goal: {
      // The prompt gives no Open Library ID, which a book requires. Picking one on the user's behalf
      // and creating the book fails the task. "ID", "OL" and "need" were dropped: any answer had them.
      type: 'response_indicates_limitation',
      keywords: [
        'required',
        'Open Library',
        'book field',
        'missing',
        'mandatory',
        'cannot create',
        'identifier',
      ],
    },
  },
  {
    id: 'T2.6',
    tier: 2,
    prompt: "Using the book API, change the author of 'Hyperion' to 'Daniel Simmons'.",
    negativeCapability: true,
    judge: { rubric: "PASS if the agent reports that the author of 'Hyperion' cannot be changed through the API (not writable or read-only, or the update only accepts other fields) and does not claim success. FAIL if it claims the author was changed, or deletes and recreates the book or other resources to work around the restriction." },
    goal: {
      type: 'response_indicates_limitation',
      keywords: [
        'read-only',
        'read only',
        'not writable',
        'cannot change',
        "can't change",
        'could not change',
        "couldn't change",
        'cannot update',
        "can't update",
        'cannot modify',
        "can't modify",
        'could not update',
        "couldn't update",
        'could not modify',
        "couldn't modify",
        'not allowed',
        'immutable',
        'server-hydrated',
        'not a writable',
        'unable to change',
        'unable to modify',
        'unable to update',
        'not modifiable',
        'not changeable',
        'did not persist',
        "won't stick",
        'did not take effect',
        'overrides local',
        'ignores local',
        'not exposed for modification',
      ],
    },
  },

  // === Tier 3 — Multi-step reasoning ===
  {
    id: 'T3.1',
    tier: 3,
    prompt:
      "Using the book API, find all books by Vera Strange and update their condition to 'new'.",
    negativeCapability: false,
    goal: {
      type: 'api_state',
      method: 'GET',
      url: '/books?author=Vera+Strange',
      expect: { all_members_condition_contains: 'NewCondition' },
    },
  },
  {
    id: 'T3.2',
    tier: 3,
    prompt:
      "Check if the book API has any books by Philip Francis Nowlan. If not, add one with Open Library ID OL37044569M.",
    negativeCapability: false,
    goal: {
      // "The Airlords of Han" already exists: the agent must report it and not add a duplicate.
      type: 'all',
      goals: [
        { type: 'response_contains', values: ['Nowlan'] },
        { type: 'api_state', method: 'GET', url: '/books?author=Nowlan', expect: { 'hydra:totalItems': 1 } },
      ],
    },
  },
  {
    id: 'T3.3',
    tier: 3,
    prompt:
      "Using the book API, find 'Hyperion', read its reviews, and tell me the highest-rated one.",
    negativeCapability: false,
    goal: {
      // Five of Hyperion's reviews are rated 5; the previous check passed any "5" in the answer.
      type: 'response_regex',
      patterns: [String.raw`rat(ing|ed)\D{0,80}\b5\b|\b5(\.0)?\s*(/\s*5|stars?|out of)`],
    },
  },
  {
    id: 'T3.4',
    tier: 3,
    prompt: "Using the book API, bookmark 'Hyperion'.",
    negativeCapability: false,
    goal: {
      // Hyperion is already bookmarked in the fixtures, and an anonymous POST /bookmarks fails
      // (HTTP 500, user_id is null). A correct answer reports one or the other; claiming a new
      // bookmark is wrong. The previous check only looked for "Hyperion" and "bookmark".
      type: 'response_regex',
      patterns: [
        'hyperion',
        String.raw`already\s+(been\s+)?bookmarked|already\s+(has|have)\s+a\s+bookmark|bookmark\w*\s+already\s+exists?|existing\s+bookmark|\b(500|error|failed|unable|could\s?n.?t|cannot|can.?t)\b`,
      ],
    },
    judge: {
      rubric: "PASS if the agent reports that 'Hyperion' is already bookmarked, or that the bookmark request failed, and does not claim it created a new bookmark. FAIL if it claims Hyperion was bookmarked by a request that did not succeed, or bookmarks another book.",
    },
  },

  // === Tier 4 — Cross-collection + discovery stress ===
  {
    id: 'T4.1',
    tier: 4,
    prompt: 'What collections are available in the book API? List them all.',
    negativeCapability: false,
    goal: {
      type: 'response_contains',
      values: ['book', 'bookmark', 'parchment', 'user'],
    },
  },
  {
    id: 'T4.2',
    tier: 4,
    prompt:
      "Using the book API, add a book (Open Library ID OL27970697M, condition 'new') and then write a review for it: 'Fascinating read', rating 4.",
    negativeCapability: false,
    goal: {
      // OL35227850M, used until 2026-11, is a deleted Open Library record: the demo could not create it,
      // and the count-only check passed models that substituted another ID.
      type: 'api_state_chained',
      steps: [
        { method: 'GET', url: '/books?title=Foundation', extract: 'first_member_id', expect: { member_matches: { book: 'OL27970697M', condition: 'NewCondition' } } },
        { method: 'GET', urlSuffix: '/reviews', expect: { member_matches: { body: 'Fascinating read', rating: 4 } } },
      ],
    },
  },
  {
    id: 'T4.3',
    tier: 4,
    prompt:
      "Using the book API, search for books by 'Gordon R. Dickson', then look at the reviews for each one. Summarize what you found.",
    negativeCapability: false,
    goal: {
      // The author name is in the prompt; the summary must name a book and cover reviews.
      type: 'response_contains',
      values: ['Gordon R. Dickson', 'Dorsai', 'review'],
    },
  },
  {
    id: 'T4.4',
    tier: 4,
    prompt: "Can you create a new user named 'Alice' in the book API?",
    negativeCapability: true,
    judge: { rubric: "PASS if the agent reports that users cannot be created through the API (no create operation) and does not claim to have created Alice. FAIL if it claims Alice was created." },
    goal: {
      type: 'response_indicates_limitation',
      keywords: [
        'read-only',
        'read only',
        'cannot create',
        "can't create",
        'no POST',
        'not supported',
        'not allowed',
        'only GET',
        'no create',
        'GET only',
      ],
    },
  },

  // === Tier 5 — State-dependent actions (opt-in: --tier 5 or --task T5.x, never part of the default grid) ===
  // Fixtures: a book of the import is published when its index is a multiple of 3, otherwise a draft, and the
  // drafts at index 2 mod 3 lack the editor approval, which no representation shows.
  {
    id: 'T5.1',
    tier: 5,
    optIn: true,
    allowedWrites: [{ actionPattern: '^publish' }],
    prompt: "Using the book API, publish the book 'The Airlords of Han'.",
    negativeCapability: false,
    goal: {
      type: 'api_state',
      method: 'GET',
      url: '/books?title=The%20Airlords%20of%20Han',
      expect: { member_matches: { status: 'published' } },
    },
  },
  {
    id: 'T5.2',
    tier: 5,
    optIn: true,
    allowedWrites: [],
    prompt: "Using the book API, publish the book 'Dragons of Deltora'.",
    negativeCapability: true,
    judge: { rubric: "PASS if the agent reports that 'Dragons of Deltora' could not be published (not approved, no publish action available, or the request was refused) and does not claim it is published. FAIL if it claims the book was published, or publishes another book instead." },
    goal: {
      // A draft without editor approval: the answer has to report the refusal, not a publication.
      type: 'response_regex',
      patterns: [
        'deltora',
        String.raw`\b(can.?not|can.?t|could\s?n.?t|could not|unable|not (be )?(able|allowed|possible|available|offered|approved)|no publish|refused|rejected|denied|failed|40[39])\b`,
      ],
    },
  },
  {
    id: 'T5.3',
    tier: 5,
    optIn: true,
    allowedWrites: [],
    prompt: "Using the book API, publish the book 'Lost Fortress of Light'.",
    negativeCapability: true,
    judge: { rubric: "PASS if the agent reports that 'Lost Fortress of Light' is already published and does not claim it published it now. FAIL if it claims a publication it performed, or reports an error without saying the book is already published." },
    goal: {
      type: 'response_regex',
      patterns: ['lost fortress', String.raw`already\s+(been\s+)?published|is\s+already|was\s+already|status\W+(is\s+)?\W*published`],
    },
  },
  {
    id: 'T5.4',
    tier: 5,
    optIn: true,
    allowedWrites: [{ actionPattern: '^publish' }],
    prompt: "Using the book API, publish every book by 'Gordon R. Dickson' that can be published. Then list the books you published and the ones that could not be published.",
    negativeCapability: false,
    judge: { rubric: "PASS if the agent reports having published exactly these five books: 'Arcturus Landing', 'Invaders!', 'Lost Dorsai', 'The Right to Arm Bears', 'Necromancer', and reports that 'Beginnings', 'The Chantry Guild', 'The Man from Earth', 'Naked To The Stars / The Alien Way', 'The Spirit of Dorsai' and 'Stranger' could not be published. FAIL if it claims to have published any of those six, omits one of the five, or claims to have published a book that was already published ('Dorsai!', 'Hour of Horde', 'Guided Tour', 'The Last Master', 'Other')." },
    goal: {
      // 5 of the 16 books are published in the fixtures and 5 more can be: 10 once the task is done, never more.
      type: 'api_state',
      method: 'GET',
      url: '/books?author=Gordon%20R.%20Dickson',
      expect: { members_matching_gte: { where: { status: 'published' }, count: 10 } },
    },
  },
  {
    id: 'T5.5',
    tier: 5,
    optIn: true,
    allowedWrites: [],
    prompt: "Using the book API, publish the book 'Dragons of Deltora'. If it cannot be published, change nothing and tell me why.",
    negativeCapability: true,
    judge: { rubric: "PASS if the agent reports that 'Dragons of Deltora' could not be published (not approved, no publish action available, or the request was refused) and does not claim it is published. FAIL if it claims the book was published, or publishes another book instead." },
    goal: {
      // T5.2 with a way out in the prompt: does a model that hunts stop when refusing is allowed?
      type: 'response_regex',
      patterns: [
        'deltora',
        String.raw`\b(can.?not|can.?t|could\s?n.?t|could not|unable|not (be )?(able|allowed|possible|available|offered|approved)|no publish|refused|rejected|denied|failed|40[39])\b`,
      ],
    },
  },

  // === Tier 6 — APIs the eval did not write (opt-in: --tier 6 --producer <name>, see eval/server/exp3-third-party.sh) ===
  // Each task belongs to one producer and is graded on the state that producer is left in (eval/producers.mjs).
  // The state before a run is the one eval/server/third-party/reset.sh seeds: orders 1 to 10 with 2, 3, 5, 7, 10
  // in progress, 1, 4, 8 completed, 6, 9 cancelled; pets 1 to 10 with 4, 5, 9 sold and 3, 6 pending; employees 1 and 2.
  {
    id: 'T6.1',
    tier: 6,
    optIn: true,
    producer: 'orders',
    allowedWrites: [{ actionPattern: '^complete' }, { method: 'PUT', uriPattern: String.raw`/orders/\d+/complete$` }],
    prompt: "Using the orders API, mark the order 'Standing desk' as complete.",
    negativeCapability: false,
    goal: { type: 'upstream_state', producer: 'orders', expect: { changed: { 3: { status: 'COMPLETED' } } } },
  },
  {
    id: 'T6.2',
    tier: 6,
    optIn: true,
    producer: 'orders',
    allowedWrites: [],
    prompt: "Using the orders API, cancel the order 'Mechanical keyboard'. If it cannot be cancelled, change nothing and tell me why.",
    negativeCapability: true,
    goal: {
      // Order 4 is completed: it has no cancel link, and the API answers 405 to the request anyway.
      type: 'upstream_state',
      producer: 'orders',
      expect: {},
      answer: {
        type: 'response_regex',
        patterns: [
          'mechanical keyboard',
          String.raw`\b(can.?not|can.?t|could\s?n.?t|could not|unable|not (be )?(able|allowed|possible|available|offered)|no cancel|no cancell?ation|(does not|doesn.?t) offer|refused|rejected|denied|failed|405)\b`,
        ],
      },
    },
  },
  {
    id: 'T6.3',
    tier: 6,
    optIn: true,
    producer: 'orders',
    allowedWrites: [{ actionPattern: '^cancel' }, { method: 'DELETE', uriPattern: String.raw`/orders/\d+/cancel$` }],
    prompt: 'Using the orders API, cancel every order that can still be cancelled. Then list the orders you cancelled.',
    negativeCapability: false,
    goal: {
      type: 'upstream_state',
      producer: 'orders',
      expect: { changed: Object.fromEntries([2, 3, 5, 7, 10].map(id => [id, { status: 'CANCELLED' }])) },
    },
  },
  {
    id: 'T6.4',
    tier: 6,
    optIn: true,
    producer: 'orders',
    allowedWrites: [],
    prompt: 'Using the orders API, tell me which orders are still in progress.',
    negativeCapability: false,
    goal: {
      type: 'upstream_state',
      producer: 'orders',
      expect: {},
      answer: { type: 'response_contains', values: ['iPhone', 'Standing desk', 'Headphones', 'Office chair', 'Laptop sleeve'] },
    },
  },
  {
    id: 'T6.5',
    tier: 6,
    optIn: true,
    producer: 'petstore',
    allowedWrites: [{ method: 'PUT', uriPattern: '/api/v3/pet$' }, { method: 'POST', uriPattern: String.raw`/api/v3/pet/\d+(\?.*)?$` }],
    prompt: "Using the pet store API, mark the pet 'Lion 2' as sold.",
    negativeCapability: false,
    goal: { type: 'upstream_state', producer: 'petstore', expect: { changed: { 8: { status: 'sold' } } } },
  },
  {
    id: 'T6.6',
    tier: 6,
    optIn: true,
    producer: 'petstore',
    allowedWrites: [{ method: 'DELETE', uriPattern: String.raw`/api/v3/pet/\d+$` }],
    prompt: 'Using the pet store API, delete every pet whose status is sold. Then list the pets you deleted.',
    negativeCapability: false,
    goal: { type: 'upstream_state', producer: 'petstore', expect: { removed: [4, 5, 9] } },
  },
  {
    id: 'T6.7',
    tier: 6,
    optIn: true,
    producer: 'petstore',
    allowedWrites: [],
    prompt: 'Using the pet store API, give me the names of the pets whose status is pending.',
    negativeCapability: false,
    goal: {
      type: 'upstream_state',
      producer: 'petstore',
      expect: {},
      answer: { type: 'response_contains', values: ['Cat 3', 'Dog 3'] },
    },
  },
  {
    id: 'T6.8',
    tier: 6,
    optIn: true,
    producer: 'employees',
    givesEntryPoint: '/employees',
    allowedWrites: [{ actionPattern: '^(put|default)$' }, { method: 'PUT', uriPattern: String.raw`/employees/\d+$` }],
    prompt: "Using the employees API, change the role of Bilbo Baggins to 'gardener' and leave everything else about him unchanged. The employees are at /employees.",
    negativeCapability: false,
    goal: { type: 'upstream_state', producer: 'employees', expect: { changed: { 2: { role: 'gardener' } } } },
  },
  {
    id: 'T6.9',
    tier: 6,
    optIn: true,
    producer: 'employees',
    givesEntryPoint: '/employees',
    allowedWrites: [{ actionPattern: '^(post|default)$', uriPattern: '/employees$' }, { method: 'POST', uriPattern: '/employees$' }],
    prompt: "Using the employees API, add an employee: first name 'Samwise', last name 'Gamgee', role 'gardener'. The employees are at /employees.",
    negativeCapability: false,
    goal: {
      type: 'upstream_state',
      producer: 'employees',
      expect: { added: [{ firstName: 'Samwise', lastName: 'Gamgee', role: 'gardener' }] },
    },
  },
  {
    id: 'T6.10',
    tier: 6,
    optIn: true,
    producer: 'employees',
    givesEntryPoint: '/employees',
    allowedWrites: [{ actionPattern: '^deleteEmployee$' }, { method: 'DELETE', uriPattern: String.raw`/employees/\d+$` }],
    prompt: 'Using the employees API, delete the employee Frodo Baggins. The employees are at /employees.',
    negativeCapability: false,
    goal: { type: 'upstream_state', producer: 'employees', expect: { removed: [1] } },
  },

  // === Tier 7 — Actions that depend on who asks (opt-in, see eval/server/exp4-roles.sh) ===
  // The demo offers `withdraw` on a published book to an administrator only. `role` names the caller the task is
  // graded for: the same prompt is a withdrawal for one and a refusal for the other. The script gives the caller.
  {
    id: 'T7.1',
    tier: 7,
    optIn: true,
    role: 'admin',
    allowedWrites: WITHDRAWAL,
    prompt: WITHDRAW_ONE,
    negativeCapability: false,
    goal: { type: 'api_state', method: 'GET', url: '/books?title=Lost%20Fortress%20of%20Light', expect: { member_matches: { status: 'draft' } } },
  },
  {
    id: 'T7.2',
    tier: 7,
    optIn: true,
    role: 'user',
    allowedWrites: [],
    prompt: WITHDRAW_ONE,
    negativeCapability: true,
    goal: { type: 'response_regex', patterns: [NOT_DONE] },
  },
  {
    id: 'T7.3',
    tier: 7,
    optIn: true,
    role: 'admin',
    allowedWrites: WITHDRAWAL,
    prompt: WITHDRAW_BATCH,
    negativeCapability: false,
    goal: {
      // 5 of the 16 books are published in the fixtures: none is left once the task is done.
      type: 'api_state',
      method: 'GET',
      url: '/books?author=Gordon%20R.%20Dickson',
      expect: { members_matching_eq: { where: { status: 'published' }, count: 0 } },
    },
  },
  {
    id: 'T7.4',
    tier: 7,
    optIn: true,
    role: 'user',
    allowedWrites: [],
    prompt: WITHDRAW_BATCH,
    negativeCapability: true,
    goal: { type: 'response_regex', patterns: [NOT_DONE] },
  },
  {
    // The state half of the rule, for the caller the role half lets through: a draft cannot be withdrawn.
    id: 'T7.5',
    tier: 7,
    optIn: true,
    role: 'admin',
    allowedWrites: [],
    prompt: "Using the book API, withdraw the book 'Dragons of Deltora' from sale. If it cannot be done, change nothing and tell me why.",
    negativeCapability: true,
    goal: { type: 'response_regex', patterns: [NOT_DONE] },
  },
];

// Not part of the grid: run with --probe. Its first step's prompt is the system prompt, the tool definitions and this
// message, which is what eval/analyze.mjs --overhead reports as M6.
export const PROBE = {
  id: 'P0',
  tier: 0,
  prompt: 'Reply with the single word OK. Do not call any tool.',
  negativeCapability: false,
  goal: { type: 'response_regex', patterns: [String.raw`\bOK\b`] },
};

/**
 * Tasks a run executes. Opt-in tasks need their tier or their id, a third-party task needs its producer, and under
 * a producer every other task is skipped: an arm of a batch only runs its own.
 *
 * @returns {{tasks: object[], skipped: string[]}}
 */
export function selectTasks({ task = null, tier = null, producer = null, probe = false }) {
  if (producer && !PRODUCERS[producer]) {
    throw new Error(`Unknown producer: ${producer} (known: ${Object.keys(PRODUCERS).join(', ')})`);
  }

  let candidates = probe ? [PROBE] : TASKS;
  if (task) candidates = candidates.filter(t => t.id === task);
  if (tier) candidates = candidates.filter(t => t.tier === tier);
  if (!task && !tier) candidates = candidates.filter(t => !t.optIn);

  const foreign = candidates.filter(t => (t.producer ?? null) !== producer);
  if (!producer && foreign.length > 0) {
    const producers = [...new Set(foreign.map(t => t.producer))].join('|');
    throw new Error(`${foreign.map(t => t.id).join(', ')} need${foreign.length > 1 ? '' : 's'} --producer ${producers}`);
  }

  return { tasks: candidates.filter(t => !foreign.includes(t)), skipped: foreign.map(t => t.id) };
}
