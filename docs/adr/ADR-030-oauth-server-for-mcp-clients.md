# ADR-030: OAuth Server for MCP Clients

**Status:** Accepted — 2026-12-24
**Relates to:** [ADR-021](ADR-021-api-token-authentication.md) (scoped tokens and the MCP server this extends), [ADR-018](ADR-018-authentication-extension.md) (the login the consent page relies on)

## Context

The MCP endpoint `/mcp` accepts personal access tokens. That works for clients whose user can store a fixed `Authorization` header, such as Claude Code. It does not work for a claude.ai connector shared by an organization: claude.ai either signs each member in with OAuth, or sends one fixed credential for everybody. With one credential, every member would read and book as the user who issued it.

ADR-021 left OAuth out because the consumers were the user's own scripts, and named third-party apps as the case that would warrant it. claude.ai is that case.

The MCP specification (revisions 2025-11-25 and 2026-07-28) prescribes the parts: a `401` that names the protected resource metadata, authorization server metadata, the authorization code flow with PKCE, and tokens bound to the MCP server.

## Decision

**TimeTracker is its own OAuth 2.1 authorization server, for `/mcp` only.**

1. **Protocol library.** `league/oauth2-server` implements the authorization code and refresh token grants. Only the library is used, not `league/oauth2-server-bundle`: the bundle brings its own client and token tables and a firewall for signed JWTs, whereas the tokens here have to end up in the firewall and scope check of ADR-021.
2. **A connection is an API token row.** When a user allows a client, a row in `api_tokens` is created that names the client and has no token of its own. So the existing list under Settings shows it, the existing revoke button ends it, and scopes, roles and deactivated accounts are handled by the code that already does that. The issued codes, access tokens and refresh tokens are in `oauth_tokens`, as SHA-256 hashes.
3. **Opaque access tokens** with the prefix `tt_oat_`, valid for one hour. A JWT would stay valid after a revocation (ADR-021 §3).
4. **Audience.** An access token is accepted on `/mcp` and nowhere else. A `resource` parameter (RFC 8707) that names anything else is refused.
5. **Clients identify themselves with a Client ID Metadata Document**: the client id is an https URL that returns the client's name and redirect URIs. Only hosts in `OAUTH_CLIENT_HOSTS` (default `claude.ai`) are accepted, and the document is fetched only for a signed-in user. There is no dynamic client registration.
6. **Consent** needs a full login, like creating an API token. The page names the client, the address the user is sent back to and each scope, and the user can untick scopes. By default a client is offered the scopes of the tools every user can run; it has to ask for administrative ones explicitly, and the user's role still limits them.
7. **Refresh tokens** are valid for 30 days and replaced on each use. Presenting a used one ends the connection, except within 60 seconds of its use: clients repeat a request whose answer was lost, or send two at once. The repeated request is refused in either case.
8. **`/mcp` belongs to the token firewall** with and without a token. A caller without one gets the `401` with the OAuth challenge instead of the redirect to the login page.

## Consequences

- Each member of a claude.ai organization connects with their own account and books in their own name.
- New public surface: `/oauth/token` and three metadata documents. `/oauth/authorize` is behind the login.
- The server needs outgoing access to the hosts in `OAUTH_CLIENT_HOSTS`, and claude.ai has to reach the installation from the internet.
- Codes and refresh tokens carry a payload encrypted with a key derived from `APP_ENCRYPTION_KEY` (or `APP_SECRET`). Changing it ends every connection at the next refresh; the users connect again. The connections are not revoked: with the former key back in place, refresh tokens that have not expired work again.
- The consent page's Content Security Policy has no `form-action` directive. Chromium applies it to every redirect that follows a form, and where the client sends the browser after its own redirect address is not known here.
- Each approval creates a connection of its own. A user who connects the same client again sees two entries under Settings until the older one is revoked or expires, at most 30 days after its last use. The older one is not ended automatically, because it can belong to a second device.
- A tool call that needs a scope the connection lacks gets a tool error, no `403` with `insufficient_scope`. So claude.ai, which requests the offered default scopes, does not ask the user for more: after unticking a scope the user has to connect again, and the administrative tools need a personal access token.
- Refused clients, authorization and token requests that the OAuth server refuses, and reused codes or refresh tokens are logged in the channel `oauth`. The consent page itself refuses a form that was open for too long; that is not logged.
- An MCP client that supports only dynamic client registration cannot use OAuth here. It can use a personal access token.

## Alternatives considered

- **One shared API key in the claude.ai connector:** no code, but everybody acts as one user. Rejected: time entries have to belong to the person who worked.
- **An external identity provider** (Keycloak or similar): one more service to run for every installation, and accounts here come from LDAP or the local database.
- **Dynamic client registration (RFC 7591):** lets anybody store clients anonymously, and the MCP specification deprecates it since 2026-07-28. Claude does not need it.
