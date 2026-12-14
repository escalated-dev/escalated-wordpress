# Browser extensions

The plugin adds an extension code table and an extension ID column when the schema upgrade runs. Use the WordPress REST base for escalated/v1. GET /meta returns the exact wp-admin consent URL. Append the callback, client name, state and S256 challenge parameters with a URL query builder to preserve the action parameter.

Sign in to WordPress, complete any required two-factor challenge and check the extension ID before approving. The callback receives a single-use code that expires in 60 seconds. POST /auth/exchange accepts the code, verifier and original callback as JSON. It allows ten requests per IP per minute. A repeated exchange revokes the issued token.

Use POST /auth/revoke with the current bearer token to disconnect. Agents can also disconnect their own entries on Escalated → Browser extensions. Administrators can review the token kind and extension ID on API tokens.
