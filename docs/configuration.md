# Configuration Guide

All configuration the application actually reads, verified against
[.env](../.env), [.env.example](../.env.example), [.env.test](../.env.test),
[compose.yml](../compose.yml) and [config/services.yaml](../config/services.yaml).

## How configuration is loaded

Two layers, two owners:

1. **Symfony (application)** — [symfony/dotenv](https://symfony.com/doc/current/configuration.html#configuring-environment-variables-in-env-files)
   loads `.env` → `.env.local` → `.env.$APP_ENV` → `.env.$APP_ENV.local`
   (later files win; real environment variables win over all files).
   Committed defaults live in [.env](../.env); put local overrides in the
   uncommitted `.env.local`.
2. **Docker Compose (infrastructure)** — [compose.yml](../compose.yml)
   interpolates variables like `${HTTP_PORT:-8765}` from the shell environment
   or the `.env` file. [.env.example](../.env.example) documents this layer.

## Application

Defined as parameters in [config/services.yaml](../config/services.yaml),
defaults in [.env](../.env):

| Variable | Default | Purpose |
|----------|---------|---------|
| `APP_ENV` | `dev` | Symfony environment (`dev`, `prod`, `test`) |
| `APP_DEBUG` | derived from `APP_ENV` | Debug mode |
| `APP_SECRET` | change it | Symfony kernel secret |
| `APP_ENCRYPTION_KEY` | falls back to `APP_SECRET` | Key for encrypting Jira OAuth tokens at rest and the OAuth codes and refresh tokens issued for `/mcp` (generate: `openssl rand -base64 32`). It also protects authenticator app secrets and the Personio client secret; read [what a change of the key ends](security.md#2-tokenencryptionservice) first |
| `APP_TITLE` | `Lufox TimeTracker` | Title shown in the UI |
| `APP_LOCALE` | `en` | Default locale |
| `APP_LOGO_URL` | `/images/lufox_kopf_blau-favicon.svg` | Logo shown in the UI |
| `APP_HEADER_URL` | empty | Optional link target for the header/logo |
| `APP_THEME_STYLESHEET_URL` | empty | Optional stylesheet loaded after the app's CSS on the login page and in the app, for an instance theme. It overrides the `--color-*` tokens in [frontend/src/styles/app.css](../frontend/src/styles/app.css), e.g. `--color-accent`. Must be same-origin (CSP `style-src 'self'`). See [Variables compose.yml does not forward](#variables-composeyml-does-not-forward) |
| `APP_LOGIN_NOTICE` | empty | Optional plain-text notice shown under the login form, e.g. which account to use and whom to contact; line breaks are kept. See [Variables compose.yml does not forward](#variables-composeyml-does-not-forward) |
| `APP_SHOW_BILLABLE_FIELD_IN_EXPORT` | `false` | Include the billable column in exports and offer the "billable entries only" filter |
| `REQUIRE_TWO_FACTOR` | `false` | Org-wide mandatory 2FA: every user must enrol a second factor (authenticator app or passkey) before they can use the app. A user whose only factor is a passkey must sign in with it; the password login is refused. See [Variables compose.yml does not forward](#variables-composeyml-does-not-forward) |
| `MCP_ALLOWED_HOSTS` | `localhost,127.0.0.1,[::1]` when missing | Comma-separated host names (no port, no spaces) the MCP endpoint `/mcp` accepts; list the public domain to use MCP there. See [Variables compose.yml does not forward](#variables-composeyml-does-not-forward) |
| `OAUTH_CLIENT_HOSTS` | `claude.ai` when missing | Comma-separated host names (no port, no spaces) whose OAuth clients may ask a user for access to `/mcp`. The application reads the client's metadata document from that host over https, so the server needs outgoing access to it. Empty refuses every client; connections that exist already keep working until they are revoked or expire. See [Connecting Claude to the MCP endpoint](#connecting-claude-to-the-mcp-endpoint) and [Variables compose.yml does not forward](#variables-composeyml-does-not-forward) |

### Booking rule for agent work

While the rule is on, the server calculates the human minutes of an agent session
that is booked with the MCP tool `log_time`, and it joins the sessions of one
person on one ticket and window into one human entry
([ADR-031](adr/ADR-031-booking-rule-for-agent-work.md)).

| Variable | Default when missing | Purpose |
|----------|---------|---------|
| `AGENT_BOOKING_RULE` | `off` | `on` or `off`. While it is off, the agent sends the human minutes and each session gets a human entry of its own |
| `AGENT_BOOKING_PERCENT` | `10` | Human share of the agent minutes in percent, 1 to 100; the result is rounded down |
| `AGENT_BOOKING_MINIMUM` | `5` | Smallest human entry in minutes, 1 to 1440. An entry ends on its own day, so it never gets more than 1439 minutes |
| `AGENT_BOOKING_WINDOW` | `60` | Length of a window in minutes, 1 to 1440, counted from midnight. A session belongs to the window it starts in |

A change applies to the next booking, and to an entry when one of its agent
entries is booked, changed or deleted; stored entries are not calculated again
by themselves. Switching the rule off changes no entry. A deletion follows the
links between the entries and calculates with the present values, also while the
rule is off.

A value outside its range, or anything but `on` and `off` for the first
variable, stops no other part of the application. These requests are refused with
a message that names the variable, and nothing of them is stored:

- `log_time` with `agentWalltimeMinutes`,
- a save of an entry that the rule wrote, or of one of its agent entries, in the
  web UI or with a token,
- a save with a token that marks a human entry as estimated,
- the deletion of one of several agent entries of a human entry that the rule
  still calculates (`AGENT_BOOKING_PERCENT` and `AGENT_BOOKING_MINIMUM` only).

The other three variables are not checked while `AGENT_BOOKING_RULE` is `off`,
except for that deletion. The instructions of the MCP server name the present
values, or the wrong variable. See
[Variables compose.yml does not forward](#variables-composeyml-does-not-forward).

#### Applying the rule to a day that is booked already

`tt:recalculate-agent-bookings` applies the rule to the agent sessions that one
person booked on one day, also on an old one. Without `--apply` it only shows
the old and the new human entries, and it works while the rule is off:

```bash
docker compose exec app php bin/console tt:recalculate-agent-bookings --user=jdoe --date=2026-07-14
```

With `--apply` it writes them. The rule has to be on, and `--old-values` names a
new file inside the container. The command stores every entry of the person on
that day there with all its columns, before the first change, so that you can
restore them; copy the file out of the container:

```bash
docker compose exec app php bin/console tt:recalculate-agent-bookings --user=jdoe --date=2026-07-14 --apply --old-values=/tmp/jdoe-2026-07-14.json
docker compose cp app:/tmp/jdoe-2026-07-14.json .
```

The oldest human entry of a unit stays and takes over the agent entries of the
others. Each other one is deleted, but only after the ticket system confirmed
that its worklog is gone. The worklog of the entry that stays is sent once at the
end, with the Jira connection of that person. Agent entries keep their values.

These entries stay as they are and are listed:

- an agent entry without a human entry,
- a human entry that somebody changed since it was booked. One that was booked
  while the rule was off and mirrored into an internal Jira counts as changed
  too, because the mirroring rewrites its ticket,
- a human entry whose worklog is parked (see [Worklog sync](worklog-sync.md)),
- a human entry that is linked with an entry of another day or person,
- a human entry whose agent entries are on several tickets, projects or
  customers. A save while the rule is off can move one of them; the next change
  of that agent entry while the rule is on gives it a human entry of its own,
- a human entry whose worklog the ticket system did not delete.

Run the command again after a refusal or an interruption: it goes on with what is
left. When nothing is left, it changes nothing and asks no ticket system.
`--format=json` prints the same as one JSON document. The exit code is 0 when
everything is done, 1 when an entry was refused or failed, and 2 when the call or
a setting is wrong.

### Size of a billing export

The billing export builds its workbook in memory. An export raises PHP's
`memory_limit` to 512 MB for its own request where it is lower. An export over all
months or all years is refused with a message when it has more than 20,000
entries. An export of one month is never refused.

PHP ends a request after 30 seconds (`max_execution_time`); the PHP of the image
counts the time it waits for Jira, too. All requests to Jira of one export
together therefore get 15 seconds.

Measured in the production image with its own settings, behind nginx, with 50
users, 5,000 tickets, the billable filter and ticket titles:

| Entries | Jira | Memory | Time |
|---|---|---|---|
| 10,000 | 10 searches of 0.3 s | 173 MB | 7 s |
| 20,000 | 10 searches of 0.3 s | 324 MB | 10 s |
| 20,000, titles without the filter | uses up its 15 s | 315 MB | 22 s |

To allow larger exports, set `memory_limit` above 512 MB, for example `1G` (or
`-1` for none), in a file under `/usr/local/etc/php/conf.d/` of the `app`
container. The application then neither changes the limit nor refuses an export.
The application cannot raise a limit set with `php_admin_value`, and raises it no
further than `max_memory_limit`; below 512 MB fewer entries are possible. Larger
exports, and slower servers, can also need a higher `max_execution_time`. nginx
and any proxy in front of it then need a read timeout of at least the same length
(60 seconds in nginx where nothing is set).

### Variables compose.yml does not forward

The bundled `compose.yml` does not forward `REQUIRE_TWO_FACTOR`,
`WEBAUTHN_RP_ID`, `WEBAUTHN_ALLOWED_ORIGINS`, `WEBAUTHN_LEGACY_RP_ID`,
`WEBAUTHN_LEGACY_RP_ID_DEADLINE`, `MCP_ALLOWED_HOSTS`, `OAUTH_CLIENT_HOSTS`,
`APP_THEME_STYLESHEET_URL`, `APP_LOGIN_NOTICE`, `LDAP_TLS_CA_FILE`,
`LDAP_TLS_SKIP_VERIFY` and the four `AGENT_BOOKING_*`
variables to the production `app` service. Setting one of them in the Compose `.env` or in the
shell has no effect there. When they are missing from the container, the
defaults in [config/services.yaml](../config/services.yaml) apply: no mandatory
2FA, RP ID `localhost`, no passkey origin (every passkey is rejected), no legacy
RP ID, MCP on
local host names only, OAuth clients of `claude.ai` only, the CA list of the
system for LDAPS, and no booking rule.

Set them on the `app` service in `compose.override.yml`:

```yaml
services:
  app:
    environment:
      REQUIRE_TWO_FACTOR: "true"
      WEBAUTHN_RP_ID: tt.example.com
      WEBAUTHN_ALLOWED_ORIGINS: https://tt.example.com
      MCP_ALLOWED_HOSTS: tt.example.com
```

`env_file:` works too. An `environment:` entry overrides the same variable from
`env_file:`, and an entry without a value (`- WEBAUTHN_RP_ID`) removes it when
Compose has no value for it.

## Connecting Claude to the MCP endpoint

claude.ai, the Claude apps and Claude Code sign in to `/mcp` with OAuth
([ADR-030](adr/ADR-030-oauth-server-for-mcp-clients.md)). The server has to meet
these conditions:

- `MCP_ALLOWED_HOSTS` contains the public host name.
- claude.ai and the Claude apps connect from Anthropic's network, so `/mcp`,
  `/oauth/token` and `/.well-known/` have to be reachable from there on port 443.
- The server can open `https://claude.ai`.
- Behind a reverse proxy, the application knows its public https address
  (`TRUSTED_PROXY_LIST` or `TRUSTED_PROXY_ALL`): the addresses it gives the client
  are built from it. `/.well-known/oauth-authorization-server` shows them.

In claude.ai, an owner adds a custom connector with the address
`https://<your-timetracker>/mcp` and the sign-in method OAuth with Claude's own
client. claude.ai suggests a name; enter one your members recognize, for example
"TimeTracker". It has no effect on the connection. Each member then connects with
their own TimeTracker account and books in their own name. A member ends the
connection under Settings, API tokens.

The connector asks for the permissions of the tools every user can run. To allow
one that was unticked, the member connects again. The administrative tools need a
personal access token.

A personal access token still works, for clients that send a fixed
`Authorization` header.

## Passkeys (WebAuthn)

| Variable | Default ([.env](../.env); production image: see below) | Purpose |
|----------|---------------------------|---------|
| `WEBAUTHN_RP_ID` | `localhost` | Relying party ID: a domain without scheme and port. New passkeys are registered for it. Every passkey is bound to the RP ID it was registered for, so changing this value makes the registered passkeys unusable unless the old value goes into `WEBAUTHN_LEGACY_RP_ID` |
| `WEBAUTHN_ALLOWED_ORIGINS` | `http://localhost` | Comma-separated list of the full origins (scheme, host and, if not the default, port; no path) a passkey may be registered or used on. Whitespace around entries and empty entries are ignored. Subdomains and wildcards are not matched; an empty list rejects every passkey. The [userscript for Jira Cloud](features.md#jira-cloud-time-display-userscript) takes its address from this list as well: the entry with the host and port it is requested from, otherwise the first entry. A local entry such as the default `http://localhost` serves only requests to that same address |
| `WEBAUTHN_LEGACY_RP_ID` | empty | RP ID of passkeys registered before a move to a new host name. They keep signing in, and a sign-in with one shows a notice asking for a new passkey. Empty, or equal to `WEBAUTHN_RP_ID`, turns this off. See [Moving passkeys to a new RP ID](#moving-passkeys-to-a-new-rp-id) |
| `WEBAUTHN_LEGACY_RP_ID_DEADLINE` | empty | Last day the old passkeys work, as `YYYY-MM-DD`; the notice names it. From the next day (PHP's default timezone, `date.timezone`, UTC unless set) `WEBAUTHN_LEGACY_RP_ID` is off: pages loaded from then on show no second button (an open page keeps it until reloaded) and old passkeys are refused; see [Moving passkeys to a new RP ID](#moving-passkeys-to-a-new-rp-id) for users left without a factor. Empty or malformed: the notice names no date and old passkeys keep working |

All four are read at container runtime. Recreate the container after a change
(`docker compose --profile prod up -d --force-recreate app`); a restart keeps the
old environment. The
bundled `compose.yml` does not forward them; see
[Variables compose.yml does not forward](#variables-composeyml-does-not-forward).
Without them the production image uses the RP ID `localhost` and no origin, so
every passkey is rejected and the userscript for Jira Cloud is not served. An entry that is not a valid URL,
such as `https://` without a host, fails every request, not only passkeys.

When upgrading from a release that took a single origin, remove a persisted
`var/cache` (the `app-cache` volume) before adding a second one. The compiled
container in it treats the whole value as one origin, which matches none:

```bash
docker compose --profile prod down
docker volume rm <project>_app-cache   # e.g. timetracker_app-cache
docker compose --profile prod up -d
```

### Several origins with one RP ID

To use the same passkeys on a second domain, for example while moving an
installation, keep `WEBAUTHN_RP_ID` and add the new origin:

```bash
WEBAUTHN_RP_ID=tt.example.com
WEBAUTHN_ALLOWED_ORIGINS=https://tt.example.com,https://tt.example.org
```

TimeTracker publishes the list at `/.well-known/webauthn`
([Related Origin Requests](https://www.w3.org/TR/webauthn-3/#sctn-related-origins)).
A browser on `https://tt.example.org` fetches it from the RP ID's host, so
`https://tt.example.com/.well-known/webauthn` must keep answering with status
200, without a redirect and without a login, for as long as those passkeys are
used. The browser has to support Related Origin Requests.

### Moving passkeys to a new RP ID

To register new passkeys for the new host name while the old ones keep working,
set the new RP ID and name the old one as legacy, in the same change:

```bash
WEBAUTHN_RP_ID=tt.example.org
WEBAUTHN_LEGACY_RP_ID=tt.example.com
WEBAUTHN_LEGACY_RP_ID_DEADLINE=2026-12-31
WEBAUTHN_ALLOWED_ORIGINS=https://tt.example.com,https://tt.example.org
```

- New passkeys are registered for `tt.example.org`.
- The login page and the re-login dialog show a second button, "Sign in with a
  passkey from tt.example.com". One ceremony carries one RP ID, so the first
  button and the username field's autofill offer only passkeys of the new RP ID.
- After a sign-in with an old passkey the app shows a notice that links to
  Settings → Security, naming the old host and the deadline. The user can hide it
  for the rest of that login session. Settings → Security marks old passkeys.
- `webauthn_credentials.rp_id` stores each passkey's RP ID. Passkeys registered
  before this column count as `WEBAUTHN_LEGACY_RP_ID` until their next sign-in
  stores the RP ID they were verified against.
- On the new host, the old passkeys use Related Origin Requests, so
  `https://tt.example.com/.well-known/webauthn` has to keep answering as described
  above, and both origins stay in `WEBAUTHN_ALLOWED_ORIGINS`.
- After the deadline day the second button is gone (a page loaded before
  midnight keeps showing it until it is reloaded), `/login/options` refuses
  `{"legacy":true}`, and an old passkey is refused also when its login options
  were fetched before midnight. Settings → Security keeps marking old passkeys.
  `/.well-known/webauthn` does not depend on the deadline.
- A user whose only second factor is an old passkey can no longer sign in after
  the deadline when `REQUIRE_TWO_FACTOR` is on: the passkey is refused, and the
  password login still asks for a passkey because the old one counts as an
  enrolled factor. An administrator resets that user's two-factor (Administration
  → Users, "Reset two-factor"), after which the user signs in with the password and enrols again.

Once the old passkeys are replaced, or after the deadline, remove
`WEBAUTHN_LEGACY_RP_ID` and `WEBAUTHN_LEGACY_RP_ID_DEADLINE`. Passkeys still
stored for the old RP ID then fail to sign in. Their owners remove them in
Settings → Security, which keeps marking a passkey stored for another RP ID;
an old passkey that was not used during the transition has no stored RP ID and
is no longer marked. The admin reset of a
user's two-factor removes all of that user's passkeys and TOTP.

## Database

| Variable | Default ([.env](../.env)) | Purpose |
|----------|---------------------------|---------|
| `DATABASE_URL` | `mysql://timetracker:timetracker@db:3306/timetracker?serverVersion=mariadb-12.3.3` | Doctrine DBAL connection ([config/packages/doctrine.yaml](../config/packages/doctrine.yaml)) |

The test environment ([.env.test](../.env.test)) points at the dedicated
`db_unittest` container:
`mysql://unittest:unittest@db_unittest:3306/unittest?serverVersion=mariadb-12.3.3&charset=utf8mb4`
(no host port is published for it).

## Authentication (LDAP + local accounts)

Each account authenticates against exactly one source (ADR-018 D1): a user
with a stored password hash is a **local account** (verified against the hash;
LDAP is never consulted for it), any other user is an **LDAP account**. LDAP is
optional — leaving `LDAP_HOST` empty puts the instance in **local-only mode**
and only password accounts can log in.

Bootstrap a local admin (also the LDAP-outage escape hatch / password reset):

```bash
bin/console app:user:create <username> --type=ADMIN
```

Login attempts are throttled to 5 per username+IP.

### LDAP

Defaults in [.env](../.env) target the bundled `ldap-dev` container:

| Variable | Default | Purpose |
|----------|---------|---------|
| `LDAP_HOST` | `ldap-dev` | LDAP server host (**empty = local-only mode**) |
| `LDAP_PORT` | `389` | Port (`636` for LDAPS) |
| `LDAP_READUSER` | `cn=readuser,dc=dev,dc=local` | Read/bind user DN |
| `LDAP_READPASS` | `readuser` | Read/bind user password |
| `LDAP_BASEDN` | `dc=dev,dc=local` | Search base DN |
| `LDAP_USERNAMEFIELD` | `uid` | Username attribute (`sAMAccountName` for Active Directory) |
| `LDAP_USESSL` | `false` | Use LDAPS. The [certificate of the LDAP server](#certificate-of-the-ldap-server) is checked |
| `LDAP_TLS_CA_FILE` | empty | PEM file with the CA certificate(s) to trust instead of the CA list of the system; needed for a private CA. See [Variables compose.yml does not forward](#variables-composeyml-does-not-forward) |
| `LDAP_TLS_SKIP_VERIFY` | `false` | `true` accepts every certificate. See [Variables compose.yml does not forward](#variables-composeyml-does-not-forward) |
| `LDAP_CREATE_USER` | `true` | Auto-create TimeTracker users after successful LDAP authentication |

#### Certificate of the LDAP server

With `LDAP_USESSL=true`, a connection is made only when the certificate of the
server is valid today, signed by a trusted CA and issued for the name in
`LDAP_HOST`. Otherwise no password is sent, the login is refused, and the log
names the reason
([LDAP certificate refused](TROUBLESHOOTING.md#ldap-certificate-refused)).

- **Public CA:** no setting. The CA list of the image is used.
- **Private CA:** mount its root certificate as a PEM file into the container and
  name the path in `LDAP_TLS_CA_FILE`. The file replaces the CA list of the
  system for LDAP. If a second CA below the root issued the certificate of the
  server, put both into the file, one after the other; the root alone is enough
  only when the server sends the certificate of the issuing CA. A file that is
  missing, unreadable or not PEM refuses every directory login.

  ```yaml
  services:
    app:
      environment:
        LDAP_TLS_CA_FILE: /run/ldap-ca.pem
      volumes:
        - ./ldap-ca.pem:/run/ldap-ca.pem:ro
  ```

- **No check:** `LDAP_TLS_SKIP_VERIFY=true`. The connection is encrypted, but
  nothing proves that the other end is your directory, and it receives the
  passwords. Each login writes a warning to the log. `1`, `yes`, `on` and every
  other number except 0 mean `true` as well; any other text keeps the check on.

These two settings win over the variables of the LDAP library:
`LDAPTLS_REQCERT`, `LDAPTLS_CACERT`, `LDAPTLS_CACERTDIR` and the same options in
an `ldap.conf` neither switch the check off nor add a CA. The other options of
the library still apply. One of them can remove the check without a warning in the
log: a list in `LDAPTLS_CIPHER_SUITE` (`TLS_CIPHER_SUITE` in an `ldap.conf`) that
allows anonymous suites (`aNULL`, `ADH`, `AECDH`, also as part of
`ALL:@SECLEVEL=0`). With such a suite the server sends no certificate, so there is
nothing to check. End a list of your own with `:!aNULL`.

To test a server before you change a setting, use the command in
[BREAKING-CHANGES.md](BREAKING-CHANGES.md#2026-12-31--v800-the-certificate-of-the-ldap-server-is-checked).

## Jira / ticket systems (admin UI, not env vars)

Jira integration is **not** configured through environment variables. Each
ticket system is a database record (`ticket_systems` table, entity
[src/Entity/TicketSystem.php](../src/Entity/TicketSystem.php)) managed in the
admin UI (*Administration → Ticket systems*, requires `ROLE_ADMIN`):

| Field | Meaning |
|-------|---------|
| Name | Unique display name |
| Type | `JIRA`, `OTRS` or `FRESHDESK` ([src/Enum/TicketSystemType.php](../src/Enum/TicketSystemType.php)); only Jira has an integration, OTRS and Freshdesk are used for ticket links only |
| Deployment type | Jira only: `SERVER` (Server / Data Center, OAuth 1.0a) or `CLOUD` (OAuth 2.0); decides which credentials below are used |
| URL | Jira: base URL (Server) or site URL (Cloud), required. OTRS/Freshdesk: informational only |
| Ticket URL | Per-ticket link pattern; `%s` becomes the ticket key or number |
| Time booking | Jira only: whether worklogs are pushed to Jira |
| OAuth consumer key + Private key (PEM) | `SERVER`: the consumer key of the incoming application link and the RSA private key in PKCS#8 PEM. The key is stored in the `oauth_consumer_secret` column, which the Server stack reads as the private key |
| OAuth 2.0 client ID / client secret | `CLOUD`: the 3LO app's credentials; the dialog also shows the callback URL to register and, once resolved at the first authorization, the Atlassian `cloudId` |
| Sync default activity | Jira only: activity for worklogs the scheduled sync imports; empty turns the unattended import off |

The dialog shows only the fields the chosen type and deployment type use.
*Show all fields* also reveals the `login`, `password`, `public_key` and
`private_key` columns, which no live code path reads, marked as not used.
Secrets are write-only: a blank field keeps the stored value, and with *Show
all fields* each secret of a stored system offers *Clear stored value*
(`clearSecrets` in the save payload).

Deployment type is `SERVER` or `CLOUD`
([src/Enum/DeploymentType.php](../src/Enum/DeploymentType.php)). Secret fields
are never sent back to the browser (`TicketSystem::SECRET_KEYS`). Per-user
Jira access tokens are encrypted at rest with `APP_ENCRYPTION_KEY`; migrate
plaintext tokens with `bin/console tt:encrypt-jira-tokens`
([src/Command/EncryptJiraTokensCommand.php](../src/Command/EncryptJiraTokensCommand.php)).

### Setting up Jira Cloud (OAuth 2.0 / 3LO)

1. In the [Atlassian developer console](https://developer.atlassian.com/console/myapps/),
   create an **OAuth 2.0 (3LO)** app.
2. Add the **Jira platform REST API** with the scopes `read:jira-work` and
   `write:jira-work` (`offline_access` for refresh tokens is requested
   automatically at authorize time).
3. Register the callback URL — exactly
   `https://<your-timetracker>/jiraoauthcallback`, no query string (the ticket
   system id travels inside the encrypted `state` parameter).
4. In *Administration → Ticket systems*, set type `JIRA`, deployment type
   `CLOUD`, the site URL (`https://<site>.atlassian.net`), and the app's
   **Client ID** / **Client Secret**. The dialog shows the callback URL to
   register in step 3.
5. Each user authorizes once via *Settings → Synchronization → Connect Jira*
   (or the notice shown when a save could not reach Jira); the Atlassian
   `cloudId` is resolved and stored automatically, access tokens refresh
   themselves (rotating refresh tokens).

### Tracking external tickets in an internal Jira project

A project can mirror worklogs for tickets from a *customer's* ticket system
into your *own* Jira: set **Internal Jira project key** and **Internal Jira
ticket system** on the project (admin UI; fields
`internal_jira_project_key` / `internal_jira_ticket_system` on
[src/Entity/Project.php](../src/Entity/Project.php)). When a user books time
on an external ticket, the app searches the internal project for an issue
whose summary references that ticket and creates one if none exists, then
books the worklog there
([src/EventSubscriber/EntryEventSubscriber.php](../src/EventSubscriber/EntryEventSubscriber.php)).

## Error tracking (Sentry)

| Variable | Default | Purpose |
|----------|---------|---------|
| `SENTRY_DSN` | empty (disabled) | DSN for [sentry/sentry-symfony](https://github.com/getsentry/sentry-symfony); set to enable error reporting. Request bodies are not sent, because they can hold passwords and tokens. Of a web request, the signed-in user, the cookies and the client address (also in the usual proxy headers) are not sent either. The command line of a failed console command is sent and can hold a user name: only the values of options with a sensitive name are hidden, and the whole line of `app:user:create` ([config/packages/sentry.yaml](../config/packages/sentry.yaml)). Disabled in tests via [config/packages/test/sentry.yaml](../config/packages/test/sentry.yaml) |

## Docker Compose level

Read by [compose.yml](../compose.yml) (template: [.env.example](../.env.example)):

| Variable | Default | Purpose |
|----------|---------|---------|
| `COMPOSE_PROFILES` | `dev` | Which services start: `dev`, `prod`, `tools`, `test`, `e2e` |
| `HTTP_PORT` | `8765` | Host port of the dev/prod web server |
| `E2E_HTTP_PORT` | `8766` | Host port of the e2e web server |
| `DB_ROOT_PASSWORD`, `DB_USER`, `DB_PASSWORD`, `DB_NAME` | `global123` / `timetracker` / `timetracker` / `timetracker` | Main database credentials |
| `UNITTEST_DB_ROOT_PASSWORD`, `UNITTEST_DB_USER`, `UNITTEST_DB_PASSWORD`, `UNITTEST_DB_NAME` | `global123` / `unittest` / `unittest` / `unittest` | Test database (`db_unittest`) credentials |
| `E2E_DB_ROOT_PASSWORD`, `E2E_DB_USER`, `E2E_DB_PASSWORD`, `E2E_DB_NAME` | `global123` / `timetracker` / `timetracker` / `timetracker` | E2E database (`db-e2e`) credentials |
| `LDAP_ADMIN_PASSWORD` | `admin123` | Dev LDAP directory admin password |
| `LDAP_READONLY_USER_USERNAME` / `LDAP_READONLY_USER_PASSWORD` | `readuser` / `readuser` | Dev LDAP read-only bind user |
| `TRUSTED_PROXY_ALL` | empty | Set to `1`, `true`, `yes` or `on` to trust `X-Forwarded-*` headers from the direct peer ([public/index.php](../public/index.php)) |
| `TRUSTED_PROXY_LIST` | empty | JSON array of trusted proxy IPs/ranges, e.g. `["10.0.0.0/8"]` ([public/index.php](../public/index.php)) |
| `COVERAGE_ENABLED` / `XDEBUG_MODE` | `0` / `off` | E2E backend coverage collection (see [testing.md](testing.md)) |

Note: [.env.example](../.env.example) still lists the test DB credentials as
`TEST_DB_*`, but [compose.yml](../compose.yml) reads them as `UNITTEST_DB_*`
(the defaults are identical either way).

## Test-only variables

| Variable | Where | Purpose |
|----------|-------|---------|
| `APP_FROZEN_TIME` | `app-e2e` service in [compose.yml](../compose.yml) (`2024-01-15 12:00:00`) | Freezes the application clock ([src/Service/ClockFactory.php](../src/Service/ClockFactory.php)) so e2e tests are deterministic against [sql/testdata.sql](../sql/testdata.sql) |
| `KERNEL_CLASS`, `SYMFONY_DEPRECATIONS_HELPER`, … | [.env.test](../.env.test), [phpunit.xml.dist](../phpunit.xml.dist) | Standard Symfony test harness settings |
| `VAR_DUMPER_SERVER` | [config/packages/dev/debug.yaml](../config/packages/dev/debug.yaml) | Target of the dev-only `server:dump` var-dumper server |

## Console commands

The application ships exactly two own commands
([src/Command/](../src/Command/)):

```bash
bin/console tt:encrypt-jira-tokens   # encrypt plaintext Jira OAuth tokens at rest (idempotent)
bin/console tt:sync-subtickets       # update project subtickets from Jira
```

For inspecting configuration use the standard Symfony tooling:
`bin/console debug:config`, `bin/console debug:container --env-vars`,
`bin/console debug:router`.
