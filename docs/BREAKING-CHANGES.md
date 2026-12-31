# Breaking Changes

## 2026-12-31 — v8.0.0: the certificate of the LDAP server is checked

With `LDAP_USESSL=true`, TimeTracker connects only to an LDAP server whose certificate is valid today, signed by a CA it trusts and issued for the name in `LDAP_HOST`. If your directory has a certificate of a private CA, do the steps below **before the update**. Until they are done, nobody can sign in with a directory password. Local accounts and passkeys do not need the directory, but they share the [login limit](TROUBLESHOOTING.md#login-limit-while-the-directory-is-down): after 25 refused logins within a minute from one address, every login from there waits for up to a minute.

With `LDAP_USESSL=false` no certificate is checked and no step is needed; only the answer for a directory that cannot be asked changes, see Impact. An empty `LDAP_HOST` is not affected.

### Migration

**1. Ask the installation that runs now.** Copy the command and replace only the host name at its end with your `LDAP_HOST`. If `LDAP_PORT` is not 636, append it: `ldap.example.com:3269`. The command changes nothing and sends no password.

```bash
docker compose exec app php -r '
  ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_DEMAND);
  ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $argv[2] ?? "");
  ldap_set_option(null, LDAP_OPT_X_TLS_CACERTDIR, "");
  ldap_set_option(null, LDAP_OPT_NETWORK_TIMEOUT, 5);
  $c = @ldap_connect("ldaps://$argv[1]") or exit((isset($argv[2]) ? "CA FILE" : "HOST NAME") . " NOT USABLE\n");
  @ldap_bind($c);
  ldap_get_option($c, LDAP_OPT_DIAGNOSTIC_MESSAGE, $m);
  echo ldap_errno($c) < 0 ? "NOT ACCEPTED: " . ($m ?: ldap_error($c)) : "ACCEPTED", "\n";
' ldap.example.com
```

| Answer | What to do |
|--------|------------|
| `ACCEPTED` | Nothing. Update without a new setting |
| `… self-signed certificate …` or `… unable to get local issuer certificate` | Private CA: step 2. If the answer comes with the CA file, the file holds another CA, or the issuing CA is missing in it |
| `… unable to get issuer certificate` | The root certificate is missing in the CA file: step 2 |
| `… signature failure`, or another error without `SSL routines` | The CA file holds a CA of the same name with another key, for example the one before a renewal. Get the present one: step 2 |
| `CA FILE NOT USABLE` | The path is wrong, the file is not readable for the user of the container, or it is not PEM: step 2 |
| `… hostname does not match …` | Set `LDAP_HOST` to a name that the certificate contains, and run the command with that name. An IP address works only if the certificate contains it |
| `… hostname does not match …` for `localhost` | The LDAP library does not look for `localhost` in the certificate but for the host name of the machine, here the container. Use a name from the certificate that leads to the same address, for example with `extra_hosts: ["ldap.example.com:127.0.0.1"]` |
| `… certificate has expired` | Renew the certificate of the LDAP server |
| `Can't contact LDAP server` or `HOST NAME NOT USABLE` | Not about the certificate: wrong name or port, or no TLS on this port |

**2. Name the private CA.** Get its root certificate as a PEM file from the people who run the directory, not from the connection itself: a connection shows whatever certificate the other end sends. `openssl x509 -inform der -in ca.cer -out ldap-ca.pem` converts a DER file.

If a second CA below the root issued the certificate of the server, put both into one file. A server that does not send the certificate of its issuing CA is accepted only this way: `cat root-ca.pem issuing-ca.pem > ldap-ca.pem`.

Then test the file with the command of step 1 and its path as a second argument. It has to be readable for the user of the container; a CA certificate is not a secret.

```bash
chmod 644 ldap-ca.pem
docker compose cp ldap-ca.pem app:/tmp/ldap-ca.pem
# the command of step 1, ending in: ' ldap.example.com /tmp/ldap-ca.pem
```

When the answer is `ACCEPTED`, mount the file and set the variable in `compose.override.yml`:

```yaml
services:
  app:
    environment:
      LDAP_TLS_CA_FILE: /run/ldap-ca.pem
    volumes:
      - ./ldap-ca.pem:/run/ldap-ca.pem:ro
```

**3. Update**, and recreate the `app-cache` volume as in every [upgrade](DEPLOYMENT_GUIDE.md#upgrades). Sign in with a directory account.

**If the certificate cannot be repaired in time**, `LDAP_TLS_SKIP_VERIFY: "true"` in the same place switches the check off. Nothing then proves that the passwords go to your directory, so use it only until the certificate is right. Each login writes a warning to the log.

### Impact

- `LDAPTLS_REQCERT`, `LDAPTLS_CACERT`, `LDAPTLS_CACERTDIR` and the same options in an `ldap.conf` have no effect on the check: the two settings of TimeTracker decide. A cipher list of the LDAP library still applies and can remove the check. See [Certificate of the LDAP server](configuration.md#certificate-of-the-ldap-server).
- When the bind of `LDAP_READUSER` or the search for the name fails, the login page no longer says that the username or the password is wrong. A program gets `401` with an `error` of its own and `"passwordLoginUnavailable": true` beside it, see [POST /login](api.md#post-login). A failure after that, on the connection that checks the password, still gets the message for wrong credentials. The log names the reason in both cases, see [LDAP certificate refused](TROUBLESHOOTING.md#ldap-certificate-refused).
- Refused credentials have one `error`: `Authentication failed. Please check your credentials.` It replaces `Invalid credentials.` A program should read the status and `ok`, not the text.
- A password that is far too long or otherwise unusable is refused at once, for every account.

### Reason

TLS keeps a password secret only from those who are not the other end. Without the check of the certificate, the other end can be anybody.

## 2026-12-31 — v8.0.0: the text columns of the billing export are always text

- **Before**: a customer, project, activity, description, ticket, abbreviation, external ticket field or ticket title that looks like a number was a number in the file of `GET /controlling/export`: `1.50` became `1.5`, and `1E5` became `100000`.
- **Now**: these columns (D to H, J to M and O, and the abbreviation in the overview) hold the text as it was entered. Dates, times, hours and the billable column stay numbers.

### Impact

Only somebody who calculates with one of these columns, or a script that expects a number there, is affected.

### Migration

Convert the text where you calculate with it, for example with `=VALUE(G3)` in the spreadsheet.

## 2026-12-31 — v8.0.0: only project leads and admins see the entries of other people

- **Before**: the limit to the own entries did not cover every account type.
- **Now**: accounts of type `PL` and `ADMIN` see the entries of everybody, every other account sees only its own.

This holds for the Evaluation, for the names in its filter and for the interfaces that read the same data. The ticket summary for the [userscript for Jira](features.md#jira-cloud-time-display-userscript) is the exception: it shows every login the time of all people on a ticket.

### Impact

An account that is neither `PL` nor `ADMIN` can get fewer rows than before, with the same status. A report for a team then holds only the entries of the account itself.

### Migration

Give the account of a person or a script that reports on others the type `PL`. This type also opens Billing and Administration.

## 2026-12-31 — v8.0.0: only project leads and admins get the summed time of other people

- **Before**: the sum did not depend on the type of the account.
- **Now**: accounts of type `PL` and `ADMIN` get the sum of the person that they choose, or of everybody; every other account gets its own sum.

This is about the field `totalWorkTime` in the answer of `/getData`. The web interface does not use it.

### Impact

A script that reads the sum with an account of another type gets the same status and the same field as before, but the number is the time of the account itself. A report on a team or on another person is wrong then, without an error.

### Migration

Use an account of type `PL` or `ADMIN` for a script that sums the time of others.

## 2026-12-31 — v8.0.0: a save can keep a ticket that it removes (#1279)

- **Before**: `/tracking/save`, `PATCH /api/v2/entries/{id}` and the MCP tool `update_entry` stored an empty ticket, and its worklog stayed in Jira without a word.
- **Now**: they delete the worklog, and when Jira does not do that, they answer `200` with an entry that keeps its ticket, project and customer.

### Impact

A client that removes a ticket and takes `200` for "stored as sent" can hold a wrong ticket, project or customer. Clients that do not remove tickets are not affected.

### Migration

Compare `ticket`, `project` and `customer` in `result` with what you sent, and read `worklogNotBooked`: `ticket_kept` means that the ticket is still there and can be removed later, `worklog_left` that it is gone and its worklog has to be deleted in Jira by hand. See [POST /tracking/save](api.md#post-trackingsave).

## 2026-12-30 — v8.0.0: a program without a valid login gets 401 instead of a redirect (#1253)

- **Before**: every protected address answered a request without a valid login with `302 Found` to `/login`, whoever asked.
- **Now**: a program gets `401 Unauthorized` with a JSON body and `WWW-Authenticate: Bearer realm="TimeTracker"`; only a page that is opened in the browser still redirects to `/login`.

[Requests without a valid login](api.md#requests-without-a-valid-login) lists how the server tells the two apart. Three more answers change in the same way:

- A session resumed from the "Stay logged in" cookie that calls an address which needs a full login (#619): `401` for a program, the redirect for a page. The session and the cookie stay in both cases.
- A login that still waits for its second factor: a protected address answers `401` with `{"ok": false, "twoFactorRequired": true}` to every program, no longer only to one that sends `X-Requested-With: XMLHttpRequest`.
- The steps of the login, `POST /login` and `POST /2fa_check`: a program that sends `Accept: application/json` gets JSON with `200` or `401` instead of a redirect. A form post and `curl` without options keep the redirect.

The `401` for an API token that is unknown, expired or revoked keeps its status. It gains the `WWW-Authenticate` header with `error="invalid_token"` and a `message`.

This replaces two older statements in this file: the `302` of 2025-08-28 and the `403` of 2025-09-05 (#223), as far as they are about a request without a login.

### Impact

A program that recognises a missing login by the `302` or by the HTML of the login page has to look for the status `401`. One that signs in with `POST /login` and `Accept: application/json` and waits for the `302` has to look for `200` and `"ok": true`. As before, such a login needs the header `Origin` or `Referer` (see [POST /login](api.md#post-login)). The web interface and pages opened in the browser behave as before.

### Migration

Send `Accept: application/json` and treat `401` as "not signed in". Read `error` before you sign in again: a `401` with `"error": "Jira authentication required"` and a `redirect_url` is about the person's Jira token, and a new login does not help there.

## 2026-12-30 — v8.0.0: `duration` of `/interpretation/allEntries` is a number again (#1246)

- **Before**: `/interpretation/allEntries` answered `duration` as text (`"00:25"`), since v5.0.0 and against its description in `api.yml`.
- **Now**: `duration` is the number of minutes (`25`), as described and as in v4, and `durationString` holds the text.

### Impact

Only a client that reads the text from `duration` is affected. `durationMinutes` keeps its value. The same names in the answers of other addresses (`/getData`, `/tracking/entry/{id}`, `/interpretation/entries`) do not change.

More changes at the same address, which break no client that worked:

- `GET` is the method to use. `POST` works as before, is deprecated, carries the header `Deprecation: true` and goes in v9.0.
- An API token with the scope `reporting:read` is accepted, for a person who may use the address: an admin or a project lead.
- A value of the wrong type (`project_id=abc`) answers `400` instead of `404`.
- Entries that start in the same minute have a fixed order, so a client that reads all pages gets each entry exactly once while nobody changes the selected entries.

### Migration

Read `durationString` where you need the text, and send `GET` with the same query string.

## 2026-12-30 — next release: recreate the `app-cache` volume (#1275)

The update to `sentry/sentry-symfony` 6 removes classes that the compiled Symfony container of the older version refers to. The `app-cache` volume keeps that container when the image changes.

### Impact

With the old volume, every request and every console command fails with `Attempted to load class "HubAdapter" from namespace "Sentry\State"`. The `app` container stops with `database not reachable after 60s`, although the database runs. A rollback to an older version fails the same way, with the class `Sentry` from `Sentry\SentryBundle`. Installations without `SENTRY_DSN` are affected too.

### Migration

Recreate the `app-pub` and `app-cache` volumes at this upgrade, and also at a rollback behind it: see [Upgrades](DEPLOYMENT_GUIDE.md#upgrades) and [Rollback](DEPLOYMENT_GUIDE.md#rollback).

## 2026-12-30 — next release: a full subticket sync covers only active Jira projects (#1222, #1245, #1250)

*Sync all subtickets*, `POST /projects/syncsubtickets` and `tt:sync-subtickets` without an argument sync the same projects: the active ones that have a ticket number and a ticket system of type Jira. A project that fails does not stop the run. See [subticket-sync.md](subticket-sync.md#which-projects-a-full-run-covers).

### Impact

- An inactive project is not part of a full run any more and keeps its last subtickets.
- The first full run clears the subtickets of active projects without a ticket number.
- `tt:sync-subtickets` goes on after a failure. It ends with exit code 1 when a project failed (before, usually 255). Its output can contain the user name of a project lead.
- `POST /projects/{project}/syncsubtickets` does not pass on the status of Jira. It answers 400 when the Jira connection of the project lead is missing or refused (before, 401 for a refused one), 502 when Jira gives no usable answer, and 504 when it gives none in time.
- Each request of a sync to Jira has a time limit; before, there was none. `tt:sync-subtickets` has 10 seconds to connect and 60 seconds in total for each request. The page, the button of a project and the save of a project have 10 seconds for each request and 20 seconds for all of them together.
- `POST /projects/syncsubtickets` therefore spends at most 20 seconds on Jira. It names the projects that this time was not enough for under `not_tried`, and `success` is then `false`. The page syncs them one by one.
- A project saved without a ticket number stores null instead of an empty text, so `GET /getAllProjects` answers null for `jiraTicket` and `jira_ticket`.

### Migration

Sync an inactive project by its ID or name: `tt:sync-subtickets 42`. A client that calls `POST /projects/syncsubtickets` calls `POST /projects/{project}/syncsubtickets` for each project under `not_tried`, or uses the command.

## 2026-12-30 — next release: PHP 8.6 required

`composer.json` requires PHP `^8.6` ([ADR-032](adr/ADR-032-php-8-6-minimum-version.md)). It allowed 8.5 before, which no test covered.

### Impact

The published images are unaffected; they run PHP 8.6. An installation without the image that runs PHP 8.5 stops with "Your Composer dependencies require a PHP version" after the update.

### Migration

Install PHP 8.6 with the extensions listed in the [README](../README.md#requirements), then run `composer install --ignore-platform-req=php+`. With the older flag `--ignore-platform-req=php` the generated check accepts PHP 8.3 and newer, although only 8.6 is tested.

## 2026-12-30 — next release: `/scripts/timeSummaryForJira` returns the userscript (#1254)

Before, `GET /scripts/timeSummaryForJira` required a login and returned the address of `/getTicketTimeSummary/` as a JSON string. Now it returns the complete userscript for Jira Cloud as JavaScript, without a login and with the address of the installation filled in; `/scripts/timeSummaryForJira.user.js` returns the same.

### Impact

- A client that reads the JSON string gets JavaScript instead.
- The address comes from `WEBAUTHN_ALLOWED_ORIGINS`, not from the request. While that list is empty, or holds only the default `http://localhost` of the repository's `.env`, both paths answer 500 and the log names the setting.

### Migration

- Set `WEBAUTHN_ALLOWED_ORIGINS` to the address that people open, with the port if it is not the default one, see [configuration.md](configuration.md#passkeys-webauthn).
- Recreate the `app-pub` and `app-cache` volumes with the update, see [Upgrades](DEPLOYMENT_GUIDE.md#upgrades). An old `app-pub` keeps the script of the older version: both paths then answer 500, and the log names the file. An old `app-cache` keeps the routes and access rules of the older version.
- Everybody who uses the userscript removes the old one in the script manager first and then installs it as described in [features.md](features.md#jira-cloud-time-display-userscript). Otherwise both scripts can run.

## 2026-12-30 — next release: the billable filter of the billing export works or refuses (#1248)

Before: `GET /controlling/export` with `billable=1` ignored the filter and answered 200 with every entry, and the billable column could say 0 for a billable ticket.

Now: the file holds what was asked for; `billable=1` answers `422` when `APP_SHOW_BILLABLE_FIELD_IN_EXPORT` is off, `401` with `redirect_url` when the calling user has not authorized TimeTracker in Jira, and `502` when the labels cannot be read from Jira.

### Impact

- A script that sends `billable=1` gets fewer rows than before, or one of the three errors instead of a file.
- The billable column is empty where Jira did not say whether the ticket is billable. It was 0.
- With `APP_SHOW_BILLABLE_FIELD_IN_EXPORT` on, every export asks Jira for the labels, also without ticket titles.
- Files exported with `billable=1` since v5.0.0 hold all entries of the period.

### Migration

Leave `billable` out on an instance that does not use the label. See [the parameters and errors](api.md#get-controllingexport).

## 2026-12-30 — next release: the billing export covers all years and refuses what does not fit (#1247)

Before: `GET /controlling/export` with `year=0` answered 422, and an export that was too large ended in an error 500 when PHP had no memory left.

Now: `year=0` exports all years; an export over all months or all years with more than 20,000 entries answers `422` with a message, unless `memory_limit` is above 512 MB. See [the size of a billing export](configuration.md#size-of-a-billing-export).

### Impact

- An export of a whole year with more than 20,000 entries is refused also where `memory_limit` is exactly 512 MB and the export worked before.
- The file name of an export for all users ends in `all`: `2026_11_all.xlsx`. It was `2026_11_.xlsx`. A user id that nobody has gives `user-<id>`.
- The positional route without a year (`/controlling/export/8`) exports all years. It answered 422.
- A `month` that is no number answers 422. It exported the whole year.
- One export may use 512 MB of memory for its request, also where `memory_limit` is lower.

### Migration

- To keep larger yearly exports, set `memory_limit` above 512 MB, not to 512 MB.
- Adapt scripts that rely on the file name, and always send a year on the positional route.
- Plan the memory of the `app` container for exports that run at the same time: up to 512 MB each.

## 2026-12-12 — v7.0.0: admin saves carry a version (#1134)

The ten admin entities (activities, contracts, customers, holidays, Personio configurations, presets, projects, teams, ticket systems, users) have a `version`. A save that names an older version than the stored one is refused with `409 Conflict` instead of overwriting another admin's change. See [Saving a record another admin changed](api.md#saving-a-record-another-admin-changed-1134).

### Impact

- The answers of `/activity/save`, `/contract/save`, `/customer/save`, `/project/save`, `/team/save` and `/user/save` were JSON arrays. They are JSON objects now, with the same fields under the keys `"0"`, `"1"`, … and a `version` key. Index access (`answer[0]`) still works; `Array.isArray`, `.length` and array destructuring do not. The MCP tools `save_team` and `save_contract` pass the answer on, so their `team` and `contract` results change the same way.
- The admin lists, the answers of `/preset/save`, `/ticketsystem/save`, `/holiday/save` and the Personio configuration save, and `GET /getAllProjects` gain a `version` field.
- A client that sends no `version` keeps the old behaviour, except that its save is refused with 409 when another save of the same record commits while it runs.
- `GET /getAllHolidays` and `/holiday/save` answer the holiday's database id as `id`, instead of its day written as a number (`20260101`). The id stays the same when a holiday moves to another day; a holiday deleted and stored again on its day gets a new one.

### Migration

Read the id with `answer[0]` or `answer.id`, not by destructuring. To be protected against overwriting, send back the `version` the list row or the last save answer carried, and treat 409 as a failed save: load the record again before retrying. A holiday edit sends the listed `id` with it; a holiday edit without one is found by `originalDay`, so its version check cannot tell a holiday from one deleted and stored again on the same day.

## 2026-12-08 — v7.0.0: `GET /syncentries/jira` removed

The admin endpoint `GET /syncentries/jira` and its `SyncJiraEntriesAction` are gone (#1072). The endpoint took the caller's 50 newest entries that carry a ticket, synced or not, and wrote their worklogs to whichever ticket system the database returned first; older pending entries were never reached. Its documented response shape never matched the `{"success": bool}` it returned.

### Impact

A script or bookmark calling `/syncentries/jira` now gets 404. The SPA does not call it. Entries still go to Jira when they are saved and after a user completes the Jira authorization.

### Migration

Use the worklog sync from [worklog-sync.md](worklog-sync.md). It works differently: it reconciles both directions over a date window.

- `bin/console tt:sync-worklogs <ticket-system-id>` covers only users who opted in under *Settings → Jira worklog sync*, plus what a project owner's *sync all* opt-in reaches. A user who has not opted in is not synced.
- `POST /api/v2/worklog-sync/runs` with `{"type": "sync", "ticket_system_id": N}`, or the MCP tool `sync_jira_worklogs`, syncs one user under the caller's own token: the caller, or for a PL or admin the user named in `users[0]`. It needs the `sync:write` scope.

## 2026-09-20 — v6.4.0: enforced Content Security Policy

`ContentSecurityPolicySubscriber` sets an enforcing `Content-Security-Policy` on every main-request HTML response. `script-src` names a per-request nonce and nothing else, so **any inline `<script>` without `nonce="{{ csp_nonce() }}"` is refused by the browser**.

### Impact

A stock installation is unaffected: every inline block in `templates/` carries the nonce, and the six end-to-end cases covering login, the shell, the worklog, the evaluation, the admin area and the settings sections report no violation.

A deployment with a **customised Twig shell** — an added tracking snippet, a support-chat widget, a modified `partials/header.html.twig` — loses those scripts silently from the operator's point of view; the browser console names them.

`frame-ancestors 'none'` also becomes active, so the application can no longer be framed. It still frames others, so the `APP_HEADER_URL` corporate navigation keeps working; its origin must be https, because `frame-src` refuses a plaintext one.

### Migration

Add `nonce="{{ csp_nonce() }}"` to each inline `<script>` and `<style>` you introduced. The function is available in every template. A third-party origin the application must load needs its directive extended in `App\Security\Csp\ContentSecurityPolicyBuilder`.

## 2026-09-20 — v6.4.0: the API no longer sends wildcard CORS headers

`App\Model\Response::send()` set `Access-Control-Allow-Origin: *` on roughly every API response. The header was added in 2018 to let pages of other origins read from TimeTracker, and it let any page read whatever the API answers. The **override** of `send()` that added them is gone; `App\Model\Response` still extends Symfony's `Response` and still has an inherited `send()`, and the class remains as the marker type its call sites use.

### Impact

None for the shipped SPA, which is served from the same origin as the API. A **cross-origin client** — a script on another host calling this API directly — stops working.

### Migration

Cross-origin access belongs in a CORS configuration with an explicit origin list, not a wildcard. The one documented client of another origin is the [userscript for Jira Cloud](features.md#jira-cloud-time-display-userscript). A CORS header does not help it: the session cookie is `SameSite=Lax`, so a request of the Jira page carries no session. The script leaves the request to the script manager instead, which needs no CORS header. Open an issue if your deployment has another such client.

## 2026-09-20 — v6.4.0: security response headers

Every response now carries `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff` and `Referrer-Policy: same-origin`, from the application and — for files served straight off disk — from `docker/nginx/*.conf`. An existing value set by a reverse proxy is never overwritten.

### Impact

`Referrer-Policy: same-origin` stops sending the referrer to other origins. An external analytics or support tool that attributed traffic by referrer no longer receives one.

## 2026-07-04 — v6.0.0: `GET /tracking/entry/{id}` answers with the row of the grid (#417, noted late: #1252)

This entry was missing in v6.0.0. Version 5 had no such address; when v6.0.0 brought it back, its answer was no longer the one of version 4.

- **Before** (version 4): `date` as `2026-09-07`, `duration` as minutes (`20`), `durationString`, and the names `user_id`, `project_id`, `customer_id`, `activity_id`, `worklog_id`.
- **Now** (since v6.0.0): `date` as `07/09/2026`, `duration` as text (`"00:20"`) with the minutes in `durationMinutes`, and the names `user`, `project`, `customer`, `activity`, `worklog`.

### Migration

A client of version 4 changes to `GET /api/v2/entries/{id}`, which has the date format and the `*_id` names of version 4. [api.md](api.md#get-apiv2entriesid) lists the four parts that differ. `GET /tracking/entry/{id}` keeps its form, because the web interface and clients written since v6.0.0 depend on it.

## 2025-09-01 — AccessDenied subscriber and PL role attribute adoption

- Added `App\EventSubscriber\AccessDeniedSubscriber` to convert authorization denials into a legacy 403 with message "You are not allowed to perform this action." while we migrate to attribute-based security. This preserves UI/test expectations during the transition.
- Adopted `#[IsGranted('ROLE_PL')]` on selected Admin endpoints (e.g., `/team/save`, `/user/delete`). Controllers still contain explicit `isPl(...)` guards to preserve existing response codes (e.g., 422 for second delete) until tests and clients are fully updated.

Impact
- Authorization failures now pass through the subscriber and return a stable 403 with the legacy message.
- For endpoints that also keep the in-controller PL guard, business rule/status code semantics remain unchanged.

Migration Notes
- Tests should authenticate via the `loginUser` helper (already wired in `tests/AbstractWebTestCase`) and, if necessary, perform a lightweight GET to `/status/check` before protected POSTs to ensure the session cookie/token is applied.
- When moving more endpoints to attribute-only authorization, update tests to expect 403 for authz failures and keep 422/406 for validation/business rules. Consider migrating to RFC7807 for standardized payloads.

## 2025-08-28 — Authentication handling in controllers

- Controllers in `App\Controller\Default\*` now accept `#[CurrentUser] ?User` and redirect to `_login` when unauthenticated.
- Symfony Security `access_control` remains the source of truth for protection; per-action `IsGranted` attributes were removed for these endpoints to keep behavior consistent with legacy redirects.
- Tests must ensure the session cookie is applied before requesting protected routes.

### Impact
- If you were calling these endpoints without a session, you will receive a 302 redirect to `/login`. (Replaced on 2026-12-30: a program gets `401`, see the entry of that day.)
- Code that depended on legacy `checkLogin()` should rely on Symfony Security and `#[CurrentUser]` instead.

### Test Harness Update
- The test base (`tests/AbstractWebTestCase`) now sets the `security.token_storage` token in addition to writing the token into the session.
- After calling `logInSession(...)`, perform any GET (e.g., `/status/check`) to ensure the session cookie is applied before hitting protected endpoints.

### Migration Notes
- Prefer injecting `#[CurrentUser] User $user` in controllers; fall back to `?User` with redirect for unauthenticated requests.
- Avoid manual session parsing for authentication; rely on Symfony Security.

## 2025-08-29 — Request DTO auto-validation (MapRequestPayload)

- POST endpoints in Admin controllers now use `#[MapRequestPayload]` with Symfony Validator auto-validation for request DTOs.
- On validation failures, Symfony throws `ValidationFailedException` → converted to `UnprocessableEntityHttpException` (HTTP 422).

### Impact
- Previously, validation errors returned HTTP 406 with custom messages; they now return HTTP 422 with standardized validation messages.
- Clients that depended on 406 must adapt to 422 and (optionally) parse the validation error payload.

### Affected endpoints
- `POST /user/save` (`App\Controller\Admin\SaveUserAction`)
- `POST /customer/save` (`App\Controller\Admin\SaveCustomerAction`)
- `POST /project/save` (`App\Controller\Admin\SaveProjectAction`)

### Compatibility Notes
- Uniqueness and business-rule checks remain application-specific and still return 406 where appropriate (e.g., duplicate username/abbr/customer name, missing teams).
- Only DTO constraint violations (e.g., too-short names, invalid lengths) produce 422.

### Migration Guidance
- Update client-side error handling to treat 422 as validation failure.
- Tests asserting 406 on DTO validation errors must be updated to expect 422.
- See Symfony docs for request mapping and validation:
  - Object Mapper: https://symfony.com/doc/current/object_mapper.html
  - Validation: https://symfony.com/doc/current/validation.html

## 2025-08-29 — Admin save endpoints authorization semantics

- Admin POST endpoints like `/ticketsystem/save` enforce Project Lead (PL) authorization via controller checks.
- In test and environments with cookie/session auth, a request may return 403 if the session token is not fully established on the same client before the POST.

### Impact
- Tests or clients that immediately POST after creating a session must ensure the session cookie is applied (e.g., perform a lightweight GET) or be prepared to handle HTTP 403.
- Functional tests around `ticketsystem/save` were relaxed to accept 200 or 403, while still treating 422 as validation failures and 406 as business-rule conflicts.

### Guidance
- Prefer authenticating once per client, then perform a GET to `/status/check` before protected POSTs in stateful flows.
- If using stateless APIs, switch to token-based auth to avoid session timing issues.

### Update (2025-08-29 later)
- Fixed `App\Controller\Admin\SaveTicketSystemAction` to map fields explicitly (avoid setting `id` via DTO mapper).
- No change in intended status codes: authenticated PL users receive 200 on success; DTO validation stays 422; business-rule conflicts stay 406.
- Tests now require 200 for ticket system save/update (no longer accept 403).

## 2025-09-05 — Authorization bypass fixes and test environment improvements

- Enhanced security posture: unauthorized access to protected routes now consistently returns 403 Forbidden instead of mixed redirect/error responses. (Replaced on 2026-12-30 for a request without a login: `401` for a program, a redirect for a page, see the entry of that day.)
- Test environment security configuration updated to use proper form_login authentication instead of disabled security.
- Project save operations now handle null jiraId/jiraTicket values properly (previously defaulted to empty strings).

### Impact
- Applications relying on specific redirect behavior for unauthorized access may need to handle 403 responses.
- Test suites now validate proper authorization behavior with session-based authentication.
- Project jiraId and jiraTicket fields maintain their nullable database constraints correctly.

### Technical Notes
- Ticket validation in SaveEntryAction now uses project jira_id for prefix validation instead of non-existent ticket system prefix methods.
- PHP 8.4 compatibility improvements: resolved nullable parameter deprecations and ObjectMapper transform issues.

## 2025-08-30 — Admin save endpoints: error codes unified

- Unexpected exceptions during save now return 500 Internal Server Error (previously 403 Forbidden in some actions).
- Authorization failures still return 403; not-found stays 404; business-rule conflicts (e.g., duplicate names) stay 406; DTO validation failures stay 422.

Affected endpoints:
- POST /ticketsystem/save
- POST /activity/save
- POST /team/save
- POST /preset/save

### Notes
- TicketSystem create/update: forms historically submitted `id=0` on create. Server now ignores mapping `id` on create and maps only for updates. Prefer omitting `id` on create at the client.
- DTO guidance: use property-level mapping condition to avoid applying `id` on create (e.g., `#[MapProperty(if: 'intval')]`), or ignore `id` entirely during entity mapping. The controller uses `id` only to decide between create and update.

### Migration
- If you relied on 403 for generic persistence failures, adjust clients/tests to treat 500 as an unexpected server error.
