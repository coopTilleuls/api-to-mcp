// APIs the eval did not write, read directly over HTTP to grade the state a run left behind (tier 6).
const env = process.env;

export const PRODUCERS = {
  orders: {
    baseUrl: env.EVAL_ORDERS_URL || 'http://127.0.0.1:18401',
    accept: 'application/hal+json',
    collections: ['/orders'],
    // Spring answers 500, not 404, for an order that does not exist: a model asking for one is not an outage.
    upstreamAnswer: /HTTP\/1\.1 500 +returned for "\S+\/orders\/\d+"/,
  },
  petstore: {
    baseUrl: env.EVAL_PETSTORE_URL || 'http://127.0.0.1:18500',
    accept: 'application/json',
    collections: ['available', 'pending', 'sold'].map(status => `/api/v3/pet/findByStatus?status=${status}`),
    // A pet takes any status and then leaves the three lists: the ones known before the run are read by id.
    item: id => `/api/v3/pet/${id}`,
  },
  employees: {
    baseUrl: env.EVAL_EMPLOYEES_URL || 'http://127.0.0.1:18400',
    accept: 'application/prs.hal-forms+json',
    collections: ['/employees'],
  },
};
