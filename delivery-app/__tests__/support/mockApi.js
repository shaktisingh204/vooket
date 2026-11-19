/**
 * Mocked backend for the UI smoke tests.
 *
 * `mockApi(routes)` replaces `global.fetch`. Each route key is
 * `"METHOD /path"` (path relative to the `/api/v1` base, query string
 * ignored); its value is either the `data` payload to wrap in the API
 * envelope or a function `(ctx) => data | { status, body }`. Requests that
 * match nothing answer 404 so a missing mock is visible, and every call is
 * recorded on the returned `calls` array.
 */
function jsonResponse(status, body) {
  return {
    ok: status >= 200 && status < 300,
    status,
    headers: { get: () => 'application/json' },
    json: async () => body,
    text: async () => JSON.stringify(body),
  };
}

function mockApi(routes = {}) {
  const calls = [];
  const fetchMock = jest.fn(async (input, init = {}) => {
    const url = typeof input === 'string' ? input : input.url;
    const method = (init.method || 'GET').toUpperCase();
    const { pathname, searchParams } = new URL(url, 'http://localhost');
    const path = pathname.replace(/^.*\/api\/v1/, '');
    let body;
    try {
      body = init.body ? JSON.parse(init.body) : undefined;
    } catch {
      body = init.body;
    }
    calls.push({ method, path, body, query: Object.fromEntries(searchParams) });

    const key = `${method} ${path}`;
    const handler = Object.prototype.hasOwnProperty.call(routes, key) ? routes[key] : undefined;
    if (handler === undefined) {
      return jsonResponse(404, { success: false, message: `No mock for ${key}` });
    }
    const result = typeof handler === 'function' ? handler({ method, path, body, query: searchParams }) : handler;
    if (result && typeof result === 'object' && result.__raw) {
      return jsonResponse(result.status, result.body);
    }
    return jsonResponse(200, { success: true, message: 'OK', data: result });
  });
  global.fetch = fetchMock;
  return { calls, fetch: fetchMock };
}

/** Answer a route with a non-2xx status (e.g. a validation error). */
function respond(status, body) {
  return { __raw: true, status, body };
}

module.exports = { mockApi, respond };
