import assert from 'node:assert/strict'

const { ESCALATED_CONFORMANCE_URL: base, ESCALATED_CONFORMANCE_WEB_SESSION: cookie,
  ESCALATED_CONFORMANCE_CONNECT_REDIRECT_URI: callback } = process.env
const origin = new URL(base).origin
assert.equal(new URL(base).hostname, '127.0.0.1')
const consent = new URLSearchParams({
  action: 'escalated_connect_extension', redirect_uri: callback,
  code_challenge_method: 'S256', code_challenge: 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
  state: 'test', client_name: 'Contract',
})

for (const [path, title] of [
  ['admin.php?page=escalated-ai-assist', 'AI assist'],
  ['admin.php?page=escalated-mcp', 'MCP server'],
  ['admin.php?page=escalated-ai-assistants', 'Connect an AI assistant'],
  ['admin.php?page=escalated-browser-extensions', 'Browser extensions'],
  ['admin-post.php?' + consent, 'Connect a browser extension'],
]) {
  const response = await fetch(origin + '/wp-admin/' + path, { headers: { cookie }, redirect: 'manual' })
  assert.equal(response.status, 200, title + ' returned HTTP ' + response.status)
  const html = await response.text()
  assert.ok(html.includes('<h1>' + title + '</h1>'), 'Missing heading for ' + title)
  assert.ok(!html.includes('Fatal error'), 'Failed rendering ' + title)
  if (path.startsWith('admin-post')) {
    for (const field of ['_wpnonce', 'code_challenge', 'redirect_uri', 'decision']) {
      assert.ok(html.includes('name="' + field + '"'), 'Missing ' + field)
    }
  }
  console.log('Passed ' + title)
}

async function api(path, expected, payload) {
  const response = await fetch(base + path, {
    method: payload ? 'POST' : 'GET', redirect: 'error',
    headers: { Authorization: 'Bearer ' + process.env.ESCALATED_CONFORMANCE_NATIVE_TOKEN, 'Content-Type': 'application/json' },
    body: JSON.stringify(payload),
  })
  assert.equal(response.status, expected, path + ' returned HTTP ' + response.status)
  return (await response.json()).data
}

const ticket = await api('/tickets', 201, { subject: 'Office delivery', description: 'When will it arrive?' })
assert.equal(ticket.subject, 'Office delivery')
assert.equal(ticket.requester.kind, 'user')
const path = '/tickets/' + encodeURIComponent(ticket.reference)
await api(path + '/macro', 422, { macro_id: Number(process.env.ESCALATED_CONFORMANCE_INVALID_MACRO) })
const after = await api(path, 200)
assert.equal(after.priority, ticket.priority)
assert.equal(after.assignee, null)
console.log('Passed ticket creation and macro validation')

const limited = await fetch(base + '/tickets', {
  headers: { Authorization: 'Bearer ' + process.env.ESCALATED_CONFORMANCE_LIMITED_TOKEN }, redirect: 'error',
})
assert.equal(limited.status, 429)
assert.equal(limited.headers.get('x-ratelimit-remaining'), '0')
assert.ok(Number(limited.headers.get('retry-after')) > 0)
console.log('Passed rate limit response')
