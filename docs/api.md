# TimeTracker API Reference

This document provides comprehensive reference documentation for all API endpoints in the TimeTracker application.

## Table of Contents

1. [API Overview](#api-overview)
2. [Authentication & Authorization](#authentication--authorization)
3. [Entry Tracking APIs](#entry-tracking-apis)
4. [Administrative APIs](#administrative-apis)
5. [Data Retrieval APIs](#data-retrieval-apis)
6. [Interpretation & Reporting APIs](#interpretation--reporting-apis)
7. [System Status APIs](#system-status-apis)
8. [Configuration APIs](#configuration-apis)
9. [Error Handling](#error-handling)
10. [Response Formats](#response-formats)

---

## API Overview

### Base URL Patterns
The TimeTracker application provides RESTful endpoints organized by functional domains:

- **Entry Tracking**: `/tracking/*` - Time entry operations
- **Resource Management**: `/customer/*`, `/project/*`, `/activity/*`, `/team/*`, `/user/*`, `/preset/*`, `/contract/*`, `/ticketsystem/*`, `/holiday/*` - CRUD operations (require `ROLE_ADMIN`)
- **Data Access**: `/get*` - Data retrieval operations
- **Interpretation**: `/interpretation/*` - Reporting and analysis
- **Status**: `/status/*` - System health checks
- **Configuration**: `/settings/*` - User preferences

### Content Types
- **Request**: `application/json` (for POST requests with DTOs)
- **Response**: `application/json` (standard), `text/csv` (exports)
- **Form Data**: `application/x-www-form-urlencoded` (legacy endpoints)

### Common Response Formats
- **Success**: JSON with data or confirmation message
- **Error**: JSON with error message and appropriate HTTP status code
- **Pagination**: Links object with `first`, `last`, `next`, `prev` URLs

---

## Authentication & Authorization

### Authentication Methods
- **Form login**: `POST /login` is handled by `App\Security\LoginFormAuthenticator` (custom authenticator on the `main` firewall). An account with a local password is checked against its password hash, any other account against LDAP; the first LDAP login can create the local `User`. `App\Security\UserChecker` refuses deactivated accounts.
- **Session-based**: Cookie session after login, plus optional "remember me" (30-day lifetime).
- **CSRF**: Stateless CSRF protection is enabled (`config/packages/framework.yaml` → `csrf_protection.stateless_token_ids: ['authenticate', 'logout']`). The login form submits `_csrf_token`, validated against the `authenticate` token id (`CsrfTokenBadge('authenticate', …)`); logout is likewise CSRF-protected via the `logout` token id.
- **Impersonation**: `switch_user` is enabled via the `simulateUserId` parameter for users holding `ROLE_ALLOWED_TO_SWITCH`.

### Authorization Levels
User types are defined in `App\Enum\UserType` (`USER`, `DEV`, `PL`, `ADMIN`; `UNKNOWN` for unconfigured) and mapped to Symfony roles in `UserType::getRoles()`:

| User type | Roles granted |
|-----------|---------------|
| `USER`, `DEV` | `ROLE_USER` |
| `PL` | `ROLE_USER`, `ROLE_PL`, `ROLE_ADMIN` (PL carries `ROLE_ADMIN` for v4 compatibility) |
| `ADMIN` | `ROLE_USER`, `ROLE_ADMIN` |

Resource-management endpoints are guarded with `#[IsGranted('ROLE_ADMIN')]`, so both `PL` and `ADMIN` users can reach them. Regular endpoints use `#[IsGranted('IS_AUTHENTICATED_FULLY')]` (or `ROLE_USER`).

### Requests without a valid login
A protected address answers a program with `401 Unauthorized`, a JSON body and the header `WWW-Authenticate: Bearer realm="TimeTracker"`:

```json
{"error": "Unauthorized", "message": "You need to login."}
```

A page that is opened in the browser redirects to `/login` (`302 Found`) instead. The first rule that matches the request decides which of the two it is:

| # | Request | Answer |
|---|---------|--------|
| 1 | `X-Requested-With: XMLHttpRequest` | `401` |
| 2 | `Accept` contains `json` | `401` |
| 3 | `Accept` contains `text/html` (each browser sends it when it opens an address) | `302` |
| 4 | `Content-Type` contains `json` | `401` |
| 5 | None of these, and the address is a page: `/`, `/login`, `/login_check`, `/ui/*`, `/2fa`, `/2fa_check`, `/jira/connect/*`, `/jiraoauthcallback` | `302` |
| 6 | None of these, and any other address (`curl` without options, for example) | `401` |

Send `Accept: application/json` to be independent of the defaults of your HTTP library; one that sends `text/html` gets the redirect.

The steps of the login itself follow the same rules, see [POST /login](#post-login).

There are other answers with status `401`. Read the body before you sign in again:
- `"message": "The API token is not valid."`, with `error="invalid_token"` in the header: the request carried a personal access token (`Bearer tt_pat_…`) that is unknown, expired or revoked, or an OAuth access token (`Bearer tt_oat_…`), which is valid only on `/mcp`. A `Bearer` value of another kind counts as no login (`You need to login.`)
- `"twoFactorRequired": true`: the password was accepted, the second factor is missing
- `"ok": false` with an `error`: [POST /login](#post-login) or [POST /2fa_check](#post-2fa_check) refused the login
- `"error": "passkey_authentication_failed"`: `POST /login/passkey` refused the passkey, with `retryAfterMinutes` after too many failed logins. This answer has no `WWW-Authenticate` header
- `"error": "Jira authentication required"` with a `redirect_url`: Jira refused the person's Jira token. The TimeTracker login is valid, and a new one does not help. This answer has no `WWW-Authenticate` header

`/mcp` and `/oauth/authorize` have answers of their own ([ADR-030](adr/ADR-030-oauth-server-for-mcp-clients.md)).

### Protected Endpoints
Access control (`config/packages/security.yaml`) grants `PUBLIC_ACCESS` to:
- `GET /login` / `POST /login` - Login form and authentication
- `GET /logout` - Logout (CSRF-protected)
- `GET /status/check` - Health check (returns login status)
- `GET /status/page` - Status page
- `GET /scripts/timeSummaryForJira` and `GET /scripts/timeSummaryForJira.user.js` - Userscript for Jira Cloud
- Static assets under `/css`, `/js`, `/images`

Paths under `/admin` require `ROLE_ADMIN`; every other path requires `IS_AUTHENTICATED_FULLY`.

### Interactive API Documentation
A static OpenAPI 3.0 specification ships at `public/api.yml` (title "Time Tracker API"), with a bundled Swagger UI under `public/docs/swagger/`. The spec is not auto-generated from the controllers, so treat this document and the route attributes in `src/Controller/**` as the source of truth if the two diverge.

---

## Entry Tracking APIs

### POST /tracking/save
**Purpose**: Create or update time entries

**Authentication**: Required

**Request Body** (EntrySaveDto):
```json
{
  "id": null,                    // Entry ID for updates (null for new)
  "date": "2024-09-14",         // Date in Y-m-d format (required)
  "start": "09:00:00",          // Start time in H:i:s format (required)
  "end": "17:30:00",            // End time in H:i:s format (required)
  "ticket": "PROJ-456",         // Ticket reference (max 50 chars)
  "description": "Work done",    // Description (max 1000 chars)
  "project_id": 10,             // Project ID (required)
  "customer_id": 5,             // Customer ID (required)
  "activity_id": 2,             // Activity ID (required)
  "extTicket": "EXT-789"        // External ticket reference
}
```

**Validation Rules**:
- `date`, `start`, `end` are required
- Start time must be before end time
- Ticket format: alphanumeric with hyphens/underscores
- All referenced entities must exist and be active
- The project must be global or belong to the given customer, otherwise `422` with a message naming both. An existing entry that keeps its stored customer and project is not checked, so it stays editable
- A user of type `DEV` must give a ticket when the activity has *needs ticket* set, otherwise `422`. An existing entry without a ticket that keeps its activity is not checked

**Agent work while the booking rule is on** ([ADR-031](adr/ADR-031-booking-rule-for-agent-work.md)). A human entry that the rule wrote and the agent entries that point to it form a unit. A save of one of them can change the others, in the same transaction:
- A changed agent entry: the human entry is calculated again, if the rule still owns it. An agent entry whose new day, window, project, customer or ticket does not fit any more gets the human entry that a new booking would get
- A changed ticket, project or customer of the human entry: its agent entries take the same values
- A token cannot change the source, estimate, day, start or end of an entry of a unit, and cannot write an estimated human entry outside `log_time`: `422`. It can write the description of the human entry; the rule keeps the entry then
- A session can change everything; the human entry then belongs to the person, and the rule leaves it alone

**Response (200 OK)**:
```json
{
  "result": {
    "date": "14/09/2024",
    "start": "09:00",
    "end": "17:30",
    "user": 123,
    "customer": 5,
    "project": 10,
    "activity": 2,
    "duration": 510,              // Duration in minutes
    "durationString": "08:30",
    "class": "DAYBREAK",
    "ticket": "PROJ-456",
    "description": "Work done"
  }
}
```

**A worklog that was not booked.** The ticket system never makes a save fail: it answers `200` with the stored entry also when the worklog of the entry could not be booked. One part of the request can be left out: a removed ticket stays, with its project and customer, until its worklog is deleted (`ticket_kept`), so compare `result`. Two keys beside `result` then say so; each is absent when there is nothing to tell:
- `jiraAuthorization`: Jira refused the user's token. One item per ticket system, `{ticketSystemId, ticketSystemName, url}`; `url` starts the authorization
- `worklogNotBooked`: any other cause. One item per entry and ticket system:

```json
"worklogNotBooked": [
  { "entryId": 42, "reason": "ticket_not_found", "ticket": "PROJ-999", "ticketSystemId": 3, "ticketSystemName": "Acme Jira" }
]
```

  - `reason` `ticket_not_found`: the ticket system answered that it has no such ticket. It answers the same for a ticket the user may not see
  - `reason` `failed`: the ticket system refused a request, did not answer in time, or gave an answer that cannot be read. It can hold the worklog all the same; the next save of the entry looks for it. All requests of a save together get 20 s
  - `reason` `parked`: the save wrote nothing, because the worklog is not as TimeTracker left it: it was changed or removed in the ticket system, or it is still on the ticket before while the ticket system has no ticket with the new number. Each save says so until the ticket number is corrected, or a sync run or a person settles which version holds ([what gets parked](worklog-sync.md#what-gets-parked-and-where-to-see-it)). When one save changed the ticket and the time and the old worklog could not be deleted, a corrected ticket books a new worklog, and the old one has to be deleted in the ticket system by hand. An entry whose worklog was never compared with the ticket system is not listed there
  - `reason` `ticket_kept`: the save removed the ticket, but the ticket system did not delete its worklog. The entry has its ticket, project and customer back, as `result` shows; the other changes are saved. A later save that removes the ticket tries again. With a refused token, `jiraAuthorization` is there too. An entry with agent entries, or one that the booking rule wrote, does not keep its ticket; it gets `worklog_left`
  - `reason` `worklog_left`: the save removed the ticket, but TimeTracker cannot delete the worklog, because the ticket system books no time, the user denied the connection, the project does not book on that ticket system any more, or the worklog is on another ticket there. Or the ticket system refused the deletion, and the entry could not keep its ticket: it has agent entries, or somebody else changed it meanwhile. The worklog stays there, and no later save names it. `ticket` is the one that has the worklog, as far as TimeTracker knows. `ticketSystemId` is `null` and `ticketSystemName` empty when nothing names the ticket system
  - `entryId` is the entry whose worklog it is. For an agent entry of a unit that is its human entry

Nothing is told when no worklog is due: an entry that has no ticket and had none before, a ticket system without time booking, or an entry that has no worklog yet and whose user denied the connection.

`PATCH /api/v2/entries/{id}` and the MCP tools `log_time` and `update_entry` answer the same keys. For agent work, `log_time` has them at the top level, beside `agent` and `human`.

**Errors**:
- `400 Bad Request`: Invalid data, missing required fields, time validation errors
- `401 Unauthorized`: Not authenticated
- `422 Unprocessable Entity`: The project belongs to another customer and is not global, the activity needs a ticket, the booking rule does not allow a token this change, or a setting of the rule is wrong
- `500 Internal Server Error`: Database operation failed, or another booking of the same person did not end within 10 seconds

---

### POST /tracking/delete
**Purpose**: Delete a time entry. Entries that `log_time` wrote for agent work (ADR-025, ADR-031) are linked, and the deletion follows the links:
- A human entry takes all agent entries along that point to it
- An agent entry goes alone while others point to the same human entry. That one stays and is calculated again, if the booking rule still owns it, its day is not before yesterday and its worklog is not parked
- The last agent entry takes its human entry along, except one of the booking rule that somebody changed: it stays and loses its link

**Authentication**: Required (own entries; admins and project leads may delete any)

**Request Body** (form or JSON):
```json
{
  "id": 123
}
```

**Response (200 OK)** — `deleted` lists every removed id, the requested one first. `recalculated` is there only when a human entry stays with a new calculation:
```json
{
  "success": true,
  "deleted": [123],
  "recalculated": { "id": 124, "human_minutes": 7 }
}
```

**Errors**:
- `400 Bad Request`: No entry id provided
- `401 Unauthorized`: Not authenticated
- `403 Forbidden`: Not allowed to delete this entry, or it is paired with an entry the caller may not delete (nothing is deleted then)
- `404 Not Found`: No entry for that id
- `409 Conflict`: Another booking of the same person did not end within 10 seconds, or other changes were faster; nothing is deleted
- `422 Unprocessable Entity`: The human entry cannot be calculated again because a setting of the booking rule is wrong; nothing is deleted

---

### POST /tracking/bulkentry
**Purpose**: Create multiple time entries from a preset template

**Authentication**: Required

**Request Body** (BulkEntryDto):
```json
{
  "preset": 5,                  // Preset template ID (required)
  "startdate": "2024-09-01",   // Start date for bulk creation
  "enddate": "2024-09-30",     // End date for bulk creation
  "starttime": "08:00:00",     // Default start time
  "endtime": "16:30:00",       // Default end time
  "usecontract": 1,            // Use contract hours (0/1)
  "skipweekend": 1,            // Skip weekends (0/1)
  "skipholidays": 1            // Skip the days of the holidays table (0/1)
}
```

**Response (200 OK)**:
```html
25 entries have been added
```

**Errors**:
- `422 Unprocessable Entity`: Validation errors, missing preset, no contract found, or a preset whose project is neither global nor owned by its customer. The project/customer check runs before any entry is created; a later error, such as a day whose duration is not above 0, can come after the entries of earlier days were saved.
- `401 Unauthorized`: Not authenticated

---

### GET /tracking/entry/{id}
**Purpose**: Fetch a single time entry by ID

**Authentication**: Required (`IS_AUTHENTICATED_FULLY`)

**Parameters**:
- `id`: Entry ID (numeric, `requirements: ['id' => '\d+']`)

**Authorization**: Users may fetch their own entries; leads (`ROLE_ADMIN`, which `PL` carries) may fetch any entry, otherwise a `403 Forbidden` is returned.

**Response (200 OK)**: `{"data": {...}}` with the row of the tracking grid: `date` as `DD/MM/YYYY`, `duration` as text (`"00:50"`), `durationMinutes`, and `user`, `customer`, `project`, `activity`, `worklog` without `_id`. For ISO dates, minutes as a number and `*_id` names use [`GET /api/v2/entries/{id}`](#get-apiv2entriesid).

---

## Administrative APIs

*Note: All administrative endpoints are guarded with `#[IsGranted('ROLE_ADMIN')]`. Both `PL` and `ADMIN` user types carry `ROLE_ADMIN` (see [Authorization Levels](#authorization-levels)).*

### Saving a record another admin changed (#1134)

Activities, contracts, customers, holidays, Personio configurations, presets, projects, teams, ticket systems and users carry a `version`. The admin lists and every save answer include it. A save may send the `version` its edit started from:

- The version matches: the save goes through and answers the next version.
- Another save changed the record since: `409 Conflict` with a message. The record keeps what the other save stored.
- No `version` sent: the save is not compared with one. It is still refused with 409 when another save of the same record commits while it runs.
- The API v2 activate/deactivate endpoints, the MCP admin tools, a user's own settings and password change name no version and are not refused: they are applied to the record as stored when they write, on top of an admin save that committed meanwhile.

A delete (`/activity/delete`, `/contract/delete`, `/customer/delete`, `/holiday/delete`, `/personio-config/delete`, `/preset/delete`, `/project/delete`, `/team/delete`, `/ticketsystem/delete`, `/user/delete`) may send the `id` and the `version` the list showed (#1159):

- The version matches: the record is deleted.
- Another save changed the record since: `409 Conflict`; the record stays as the other save stored it.
- The record is gone (for a holiday also one deleted and stored again on its day, which has another id): `404 Not Found`.
- No `version` sent: the delete is not compared and answers as before (a record that is gone answers `422`). A holiday delete that names only its `day` deletes the holiday stored on that day.

The version moves only when a field of the entity's admin form changes, so logins, settings, subticket sync, Personio import or export and token refreshes leave it alone. A user's own locale change moves it, because the admin form edits the locale too. A password change does not move it, whether the user or an admin sets the password.

The positional save answers (`/activity/save`, `/contract/save`, `/customer/save`, `/project/save`, `/team/save`, `/user/save`) are JSON objects now: the fields keep their keys `"0"`, `"1"`, … and `version` is added.

### Customer Management

#### GET /getAllCustomers
**Purpose**: Retrieve all customers

**Authentication**: Required

**Response (200 OK)**:
```json
[
  {
    "id": 1,
    "name": "Customer Name",
    "active": true,
    "global": false,
    "teams": [1, 2, 3]
  }
]
```

#### POST /customer/save
**Purpose**: Create or update customer

**Authentication**: Required (`ROLE_ADMIN`)

**Request Body** (CustomerSaveDto):
```json
{
  "id": 0,                     // 0 for new customer
  "name": "New Customer",      // Required, max 100 chars
  "active": true,              // Required
  "global": false,             // Required
  "teams": [1, 2, 3]          // Team IDs (required if not global)
}
```

**Validation Rules**:
- Non-global customers must belong to at least one team
- Team IDs must exist in database
- Name is required and unique

**Response (200 OK)**:
```json
{"0": 1, "1": "New Customer", "2": true, "3": false, "4": [1, 2, 3], "version": 2}
```

**Errors**:
- `403 Forbidden`: Not a project leader
- `404 Not Found`: Customer not found (for updates)
- `406 Not Acceptable`: Validation errors, missing teams
- `409 Conflict`: The record changed since the `version` the request named

#### POST /customer/delete
**Purpose**: Delete customer

**Request Body** (AdminDeleteDto):
```json
{
  "id": 123,
  "version": 3          // Optional: the version the list showed
}
```

**Response (200 OK)**:
```json
{
  "message": "Customer deleted successfully"
}
```

### Project Management

#### POST /project/save
**Purpose**: Create or update project

**Request Body** (ProjectSaveDto):
```json
{
  "id": 0,
  "name": "New Project",       // Required, max 100 chars
  "active": true,              // Required
  "global": false,             // Required
  "customer_id": 5,            // Required, must exist
  "jira_id": "PROJ",           // Optional, Jira project key
  "jira_login": "user@example.com", // Optional
  "jira_password": "secret",   // Optional
  "teams": [1, 2]              // Required if not global
}
```

**Response (200 OK)**:
```json
[1, "New Project", true, false, 5, "PROJ", [1, 2]]
```

#### POST /project/delete
**Purpose**: Delete project

**Request Body** (AdminDeleteDto)

### Team Management

#### GET /getAllTeams
**Purpose**: Retrieve all teams

**Response (200 OK)**:
```json
[
  {
    "id": 1,
    "name": "Development Team",
    "active": true
  }
]
```

#### POST /team/save
**Purpose**: Create or update team

**Request Body** (TeamSaveDto):
```json
{
  "id": 0,
  "name": "New Team",          // Required, max 100 chars
  "active": true               // Required
}
```

#### POST /team/delete
**Purpose**: Delete team

### Activity Management

#### POST /activity/save
**Purpose**: Create or update activity

**Request Body** (ActivitySaveDto):
```json
{
  "id": 0,
  "name": "Development",       // Required, max 100 chars
  "factor": 1.0,              // Billing factor
  "active": true,             // Required
  "teams": [1, 2]             // Team assignments
}
```

#### POST /activity/delete
**Purpose**: Delete activity

### User Management

#### GET /getAllUsers
**Purpose**: Retrieve all users

**Response (200 OK)**:
```json
[
  {
    "id": 1,
    "username": "john.doe",
    "type": "DEV",              // UserType value: USER, DEV, PL, ADMIN
    "abbr": "JDO",
    "abbr_duplicate": false,
    "locale": "en",
    "teams": [1, 2],
    "active": true,
    "last_activity": "2026-07-01 09:12:00"
  }
]
```

#### POST /user/save
**Purpose**: Create or update user

**Request Body** (UserSaveDto):
```json
{
  "id": 0,
  "username": "new.user",      // Required, min 3 chars, unique (UniqueUsername)
  "abbr": "NUS",               // 3-letter abbreviation (ValidUserAbbr, UniqueUserAbbr)
  "type": "DEV",               // One of: USER, DEV, PL, ADMIN
  "locale": "en",              // Locale preference
  "active": true,              // Active flag (default true)
  "teams": [1, 2]              // Team assignments (at least one required)
}
```

#### POST /user/delete
**Purpose**: Delete user

### Preset Management

#### GET /getAllPresets
**Purpose**: Retrieve all presets for current user

**Response (200 OK)**:
```json
[
  {
    "id": 1,
    "name": "Daily Standup",
    "customer_id": 5,
    "project_id": 10,
    "activity_id": 2,
    "description": "Daily standup meeting"
  }
]
```

#### POST /preset/save
**Purpose**: Create or update preset template

**Request Body** (PresetSaveDto):
```json
{
  "id": 0,
  "name": "Meeting Template",  // Required
  "customer": 5,              // Required
  "project": 10,              // Required
  "activity": 2,              // Required
  "description": "Template for meetings"
}
```

The project must be global or belong to the customer, otherwise `422` with a message naming both. A stored preset that keeps its customer and project is not checked.

#### POST /preset/delete
**Purpose**: Delete preset

### Contract Management

#### GET /getContracts
**Purpose**: Retrieve user contracts

**Response (200 OK)**:
```json
[
  {
    "id": 1,
    "user_id": 123,
    "start": "2024-01-01",
    "end": "2024-12-31",
    "hours0": 0.0,              // Sunday hours
    "hours1": 8.0,              // Monday hours
    "hours2": 8.0,              // Tuesday hours
    "hours3": 8.0,              // Wednesday hours
    "hours4": 8.0,              // Thursday hours
    "hours5": 8.0,              // Friday hours
    "hours6": 0.0               // Saturday hours
  }
]
```

#### POST /contract/save
**Purpose**: Create or update contract

**Request Body** (ContractSaveDto):
```json
{
  "id": 0,
  "user_id": 123,             // Required
  "start": "2024-01-01",      // Required, date format
  "end": "2024-12-31",        // Optional, date format
  "hours0": 0.0,              // Hours for each day of week
  "hours1": 8.0,
  "hours2": 8.0,
  "hours3": 8.0,
  "hours4": 8.0,
  "hours5": 8.0,
  "hours6": 0.0
}
```

#### POST /contract/delete
**Purpose**: Delete contract

### Ticket System Management

#### GET /getTicketSystems
**Purpose**: Retrieve configured ticket systems

**Response (200 OK)**:
```json
[
  {
    "id": 1,
    "name": "Jira Production",
    "type": "jira",
    "url": "https://company.atlassian.net",
    "active": true
  }
]
```

#### POST /ticketsystem/save
**Purpose**: Create or update ticket system

**Request Body** (TicketSystemSaveDto):
```json
{
  "id": 0,
  "name": "New Jira Instance", // Required
  "type": "jira",              // Required
  "url": "https://jira.company.com", // Required, valid URL
  "active": true               // Required
}
```

#### POST /ticketsystem/delete
**Purpose**: Delete ticket system

### Holiday Management

#### GET /getAllHolidays
**Purpose**: Retrieve all configured holidays

**Authentication**: Required (`ROLE_ADMIN`)

#### POST /holiday/save
**Purpose**: Create or update a holiday

**Request Body** (HolidaySaveDto):
```json
{
  "id": 7,               // Edit: the id the list answered (omit for a new holiday)
  "day": "2026-01-01",   // Required, valid date
  "name": "New Year",    // Required
  "originalDay": "2026-01-01", // Edit without id: the day the holiday is stored on
  "version": 1           // Edit: the version the edit started from
}
```

An edit names the holiday by its `id`, which stays the same when the holiday moves to another day; `originalDay` is not read then. A holiday deleted and stored again on its day is another record with another id, so a save of the deleted one answers 404 instead of overwriting the new one. An edit without an `id` is found by `originalDay`, and cannot tell those two records apart.

#### POST /holiday/delete
**Purpose**: Delete a holiday

**Request Body** (HolidayDeleteDto):
```json
{
  "id": 7,               // The id the list answered
  "version": 1,          // Optional: the version the list showed
  "day": "2026-01-01"    // Without id: the day of the holiday to delete
}
```

### Synchronization Operations

#### POST /projects/syncsubtickets
**Purpose**: Sync the subtickets of all active projects that have a ticket number and a ticket system of type Jira

The answer is 200 also when projects failed; `success` is then `false`. The request spends at most 20 seconds on Jira. `not_tried` names the projects that this time was not enough for; sync them one by one with the next route:
```json
{
  "success": false,
  "synced": 3,
  "failed": [
    {"project_id": 42, "project": "Website relaunch", "customer": "Acme", "reason": "The project has no project lead. …"}
  ],
  "not_tried": [
    {"project_id": 43, "project": "Shop", "customer": "Acme", "ticket_system_id": 1}
  ]
}
```

#### POST /projects/{project}/syncsubtickets
**Purpose**: Sync the subtickets of one project, also of an inactive one

A failure answers 400 (the project or the Jira connection of its lead is not set up), 404 (no such project), 502 (Jira gave no usable answer, or 20 seconds are not enough for the project), 504 (Jira gave no answer in time or took no connection) or 500, with a `message` in the language of the user. See [Subticket sync](subticket-sync.md#troubleshooting).

**Parameters**:
- `project`: Project ID

**Query Parameters** (AdminSyncDto):
- `project`: Project ID to sync

---

## Data Retrieval APIs

### GET|POST /getData
**Purpose**: Retrieve user's time entries for recent days or filtered data

**Authentication**: Required (`IS_AUTHENTICATED_FULLY`)

**Methods**: `GET` and `POST` (route `_getData_attr` allows both)

**Query Parameters**:
- `days`: Number of recent days (default: 3)
- `year`: Filter by year (triggers summary mode)
- `month`: Filter by month (requires year)
- `user`: User ID, in summary mode only, for project leads and admins (default: 0 = all). Everybody else gets their own sum
- `customer`: Customer ID filter
- `project`: Project ID filter

**Response (200 OK)** - Recent entries:
```json
[
  {
    "id": 123,
    "date": "2024-09-14",
    "start": "09:00:00",
    "end": "17:30:00",
    "duration": 510,
    "customer": "Customer Name",
    "project": "Project Name",
    "activity": "Development",
    "description": "Work description",
    "ticket": "PROJ-456"
  }
]
```

**Response (200 OK)** - Filtered summary:
```json
{
  "totalWorkTime": 12600        // Booked human time in minutes
}
```

### GET /getData/days/{days}
**Purpose**: Retrieve entries for specific number of days

**Parameters**:
- `days`: Number of days to retrieve

Each entry has the key `ruleOwned` ([ADR-031](adr/ADR-031-booking-rule-for-agent-work.md)): `true` while the booking rule for agent work owns the human entry, `false` when the rule wrote it and somebody changed it, `null` when the rule never wrote it. `true` says nothing about the age of the day or a parked worklog, which also stop the rule.

### GET /getCustomers
**Purpose**: Retrieve customers accessible to current user

**Response (200 OK)**:
```json
[
  {
    "id": 1,
    "name": "Customer Name",
    "projects": [
      {
        "id": 10,
        "name": "Project Name",
        "active": true
      }
    ]
  }
]
```

### GET /getCustomer
**Purpose**: Retrieve single customer with projects

**Query Parameters**:
- `id`: Customer ID

### GET /getProjects
**Purpose**: Retrieve projects accessible to current user

**Response (200 OK)**:
```json
[
  {
    "id": 10,
    "name": "Project Name",
    "customer_id": 1,
    "customer_name": "Customer Name",
    "active": true,
    "jira_id": "PROJ"
  }
]
```

### GET /getAllProjects
**Purpose**: Retrieve all projects (admin view)

### GET /getActivities
**Purpose**: Retrieve activities accessible to current user

**Response (200 OK)**:
```json
[
  {
    "id": 1,
    "name": "Development",
    "factor": 1.0,
    "active": true
  }
]
```

### GET /getUsers
**Purpose**: Retrieve the users that the caller may see: `PL` and `ADMIN` get all users (username-sorted, current user moved to the top), everybody else gets only their own account

**Response (200 OK)**:
```json
[
  {
    "id": 1,
    "username": "john.doe",
    "type": "DEV",
    "abbr": "JDO",
    "locale": "en"
  }
]
```

### GET /getHolidays
**Purpose**: Retrieve holiday calendar

**Response (200 OK)**:
```json
{
  "2024": [
    {
      "date": "2024-01-01",
      "name": "New Year's Day",
      "type": "public"
    }
  ]
}
```

### GET /getContractHours
**Purpose**: Retrieve the current user's contract hours (used by the bulk entry "use contract hours" option)

**Authentication**: Required (`IS_AUTHENTICATED_FULLY`)

### POST /getSummary — deprecated
**Deprecated** (ADR-022): superseded by [`GET /api/v2/entries/{id}/summary`](#get-apiv2entriesidsummary); removal in v9. Responses carry a `Deprecation: true` header.

**Purpose**: Per-scope booking totals (customer/project/activity/ticket) for one of the caller's own time entries — the tracking UI's "Info" popup

**Method**: `POST` only (route `_getSummary_attr`, `methods: ['POST']`), form-encoded `id`

**Authentication**: Required (`IS_AUTHENTICATED_FULLY`); scoped to the caller's own entries — a foreign or unknown entry id answers `404`

**Response (200 OK)**: `customer` / `project` / `activity` / `ticket` objects, each `{scope, name, entries, total, own, estimation}` (minutes); `project.quota` is a formatted percentage string when the project has an estimate

### GET /getTimeSummary — deprecated
**Deprecated** (ADR-022): superseded by [`GET /api/v2/time-balance`](#get-apiv2time-balance); removal in v9. Responses carry a `Deprecation: true` header.

**Purpose**: Get worked minutes and target for today/week/month

**Response (200 OK)**:
```json
{
  "today": { "duration": 450, "count": 3, "target": 480 },
  "week": { "duration": 1935, "count": 12, "target": 2400 },
  "month": { "duration": 5760, "count": 40, "target": 9600 }
}
```

### GET /api/v2/time-balance
**Purpose**: The authenticated user's worked-vs-target balance for today, this week and this month (ADR-022; same numbers as the header display and the `get_time_balance` MCP tool)

**Authentication**: Session, or Bearer PAT with `reporting:read`

**Response (200 OK)**:
```json
{
  "today": { "ist": 450, "soll_total": 480, "soll_so_far": 480, "diff": -30, "status": "behind" },
  "week": { "ist": 1935, "soll_total": 2400, "soll_so_far": 960, "diff": 975, "status": "ok" },
  "month": { "ist": 5760, "soll_total": 9600, "soll_so_far": 1440, "diff": 4320, "status": "ok" },
  "warnings": ["today: behind target by 0h 30m (worked 7h 30m, expected 8h 00m so far)."]
}
```

`status` per period: `behind` (IST below the SOLL accrued so far), `over` (IST above the whole period's SOLL), else `ok`.

### GET /api/v2/day
**Purpose**: The caller's own time entries and booked total for one day (default: today) — the tracking grid's day view as data (ADR-022 Phase 2; also returned by `log_time` as `day` and by the `get_day` MCP tool)

**Authentication**: Session, or Bearer PAT with `entries:read`

**Parameters**: `date` (query, optional): `YYYY-MM-DD`; invalid dates answer `422`

**Response (200 OK)**:
```json
{
  "date": "2026-07-06",
  "entries": [ { "id": 4711, "date": "06/07/2026", "start": "09:00", "end": "10:00", "duration": "01:00", "durationMinutes": 60, "ticket": "SA-11", "...": "..." } ],
  "count": 1,
  "total_minutes": 60
}
```

### Admin onboarding (ADR-022 Phase 3)

**Endpoints**: `POST /api/v2/projects`, `POST /api/v2/customers`, `POST /api/v2/users` (onboard, created active), plus `POST /api/v2/{projects|customers|users}/{id}/activate` and `.../deactivate` (offboard — the record stays, it just stops being bookable / able to log in)

**Authentication**: Admin session, or Bearer PAT of an admin with the matching write scope (`projects:write` / `customers:write` / `users:write`) — both gates apply; a write scope on a non-admin token stays forbidden

**Bodies** (JSON): projects `{name, customer_id, jira_id?, global?, ticket_system_id?}` (without one of its own, a project's entries reach a worklog only through the internal-Jira path, `EntryEventSubscriber::bookableTicketSystems()`); customers `{name, global?, team_ids?}` (a non-global customer needs at least one team); users `{username, abbr (≤3 chars), type?, locale?, team_ids}` (at least one team; the account authenticates against the directory — no local password)

**Responses**: `201` with `{project: {...}}` / `{customer: {...}}` / `{user: {...}}`; toggles answer `200` with the same shape; `422 {message}` on validation failure, `404` on unknown id. MCP mirrors: `onboard_project`, `onboard_customer`, `onboard_user`, `set_project_active`, `set_customer_active`, `set_user_active`. The project responses also carry `ticket_system_id` and `ticket_system_books_time`. The second is necessary but not sufficient: `false` means the entries stay unsynced through this path, while `true` still requires the system to be of type JIRA (`EntryEventSubscriber::canBookOn()`), which `list_ticketsystems` reports. `update_project` (MCP only) changes an existing project — name, customer, ticket prefix, ticket system, active/global — and every field it does not receive is left as it is; it is the way to assign a ticket system to a project that was onboarded without one (#688).

### GET /api/v2/entries/{id}

**Purpose**: One time entry (ADR-022)

**Authentication**: Session, or Bearer PAT with `entries:read`. The owner reads the entry, admins and project leads read every entry. A foreign entry answers `404` to anybody else, like an unknown one.

**Response (200 OK)**:
```json
{
  "id": 4711,
  "date": "2026-07-06",
  "start": "09:00",
  "end": "10:05",
  "duration_minutes": 65,
  "description": "Work done",
  "ticket": "SA-11",
  "ext_ticket": null,
  "user_id": 6,
  "customer_id": 5,
  "project_id": 10,
  "activity_id": 2,
  "worklog_id": null,
  "source": "human",
  "estimated": false,
  "paired_entry_id": null,
  "rule_owned": null,
  "version": 1
}
```

**Coming from `GET /tracking/entry/{id}` of version 4**: `id`, `date`, `start`, `end`, `description`, `ticket`, `user_id`, `customer_id`, `project_id`, `activity_id` and `worklog_id` have the name and the format of version 4. These parts differ:

| Version 4 | `GET /api/v2/entries/{id}` |
|-----------|----------------------------|
| the entry is in `data` | the entry is the answer itself |
| `duration` (minutes) | `duration_minutes` |
| `durationString` (`"01:05"`) | not there, calculate it from `duration_minutes` |
| `extTicket`, `""` when there is none | `ext_ticket`, `null` when there is none |

**Other forms of an entry**: only this endpoint answers in this form. [`GET /api/v2/day`](#get-apiv2day), [`GET /tracking/entry/{id}`](#get-trackingentryid) and the answers of a save, `PATCH /api/v2/entries/{id}` included, hold the row of the tracking grid: `date` as `DD/MM/YYYY`, `user`, `customer`, `project` and `activity` without `_id`.

### PATCH /api/v2/entries/{id}

**Purpose**: Partial edit of one of the caller's own entries (ADR-022 Phase 4; MCP mirror: `update_entry`). Omitted fields keep their value, a time with its seconds; a `start` or `end` that is sent alone and repeats the stored hours and minutes is no change, and one that leaves less than a minute to the kept time answers `422`. A duration re-derives the end from the start; a new `project_id` also sets the entry's customer to that project's customer, except for a global project (offered under every customer), which keeps the entry's current customer. An entry without a customer takes the customer of its new project, or of its current one when the edit keeps the project.

**Authentication**: Session, or Bearer PAT with `entries:write`. Owner-scoped — foreign/unknown ids answer `404`; invalid times `422 {message}`. While the booking rule is on, the rules for agent work of [POST /tracking/save](#post-trackingsave) apply, and a refusal answers `422 {message}`.

**Body** (JSON): `{project_id?, activity_id?, ticket?, description?, date?, start?, end?, duration_minutes?}`. `durationMinutes` is the older name of `duration_minutes`; two different values answer `422`. PATCH reads no other field. It ignores the rest of the `GET` answer without an error, for example `customer_id` (the customer follows from the project) and `version` (it is not compared, so the last save wins).

**Send only the fields that change.** The object that `GET` answered can go back as a whole, for example with another `description`. These rules hold then:

- `start`, `end` and `duration_minutes` that all equal the answer of `GET` count as not sent: the times keep their seconds, and the duration stays.
- When one of the three differs, all three must fit, otherwise the answer is `422`. The same holds for `end` and `duration_minutes` without `start`: they must fit the stored start. Only full minutes count: from `09:00:59` to `11:00:00` it is 119. Leave out `duration_minutes` to set the times, or `end` to set the duration.
- `start` and `end` without `duration_minutes` are stored as sent, so an entry loses the seconds that an imported worklog can have, and its duration is counted again. `durationMinutes` has no effect beside them.
- `project_id` sets the customer of the project (not for a global project), also when it is the project that the entry already has.

An admin or project lead can read a foreign entry with `GET`, but not change it here: `PATCH` answers `404` for it.

### POST /api/v2/bulk-entries

**Purpose**: Bulk-fill a date range from a preset — the UI's "Massen-Eintragung" (ADR-022 Phase 4; MCP mirror: `bulk_log_time`). Body: `{preset_id, start_date, end_date, use_contract?, skip_weekend?, skip_holidays?, start_time?, end_time?}`; answers `201 {success, message}` or `422 {message}`. A preset whose project is neither global nor owned by its customer answers `422` and creates no entry.

**Authentication**: Session, or Bearer PAT with `entries:write`

### GET /api/v2/entries/{id}/summary
**Purpose**: Per-scope booking totals and estimate verdict for one of the caller's own entries (ADR-022; the tracking UI's "Info" popup and the `get_ticket_info` MCP tool)

**Authentication**: Session, or Bearer PAT with `reporting:read`. Owner-scoped: a foreign or unknown entry id answers `404` (no existence disclosure).

**Response (200 OK)**:
```json
{
  "customer": { "scope": "customer", "name": "ACME", "entries": 5, "total": 300, "own": 120, "estimation": 0 },
  "project": { "scope": "project", "name": "Site", "entries": 3, "total": 180, "own": 90, "estimation": 600 },
  "activity": { "scope": "activity", "name": "Dev", "entries": 2, "total": 120, "own": 60, "estimation": 0 },
  "ticket": { "scope": "ticket", "name": "ABC-1", "entries": 1, "total": 60, "own": 60, "estimation": 0 },
  "estimate": { "estimation": 600, "booked_total": 180, "percent": 30, "status": "ok" },
  "warnings": []
}
```

`estimate.status`: `none` (no estimate), `ok`, `near` (≥ 90 %), `over` (at/above the estimate). `total` spans all users; `own` is the caller's share.

### GET /getTicketTimeSummary/{ticket}
**Purpose**: Get the booked human time of a ticket, by activity and by person. The [userscript for Jira](features.md#jira-cloud-time-display-userscript) shows it.

**Authentication**: Any login, or Bearer PAT with `reporting:read`. The answer names all people on the ticket, whatever the type of the caller

**Parameters**:
- `ticket`: Ticket identifier

**Response (200 OK)**:
```json
{
  "total_time": { "time": "1h 30m", "seconds": 5400 },
  "activities": {
    "Development": { "seconds": 5400, "time": "1h 30m" }
  },
  "users": {
    "a.example": { "seconds": 5400, "time": "1h 30m" }
  }
}
```

`time` is a text for people with weeks, days, hours and minutes, where a day has 8 hours and a week 5 days. Calculate with `seconds`.

**Response (404 Not Found)**: no times are booked on the ticket.

The answer carries no CORS header, so a page of another origin cannot read it.

### GET /scripts/timeSummaryForJira
**Purpose**: Returns the [userscript for Jira Cloud](features.md#jira-cloud-time-display-userscript)
(`public/scripts/timeSummaryForJira.js`) with the address of this installation.
`GET /scripts/timeSummaryForJira.user.js` returns the same; script managers
recognise a script by that ending.

**Authentication**: None. A script manager downloads the script without a session.

**Response (200 OK)**: `text/javascript`. The address is the entry of
`WEBAUTHN_ALLOWED_ORIGINS` with the host and port that the request was sent to (an
https entry before an http one), otherwise the first entry that is not a local one
such as `http://localhost`. Only scheme, host and port of an entry count, as for the
passkeys. A host that is not in the list never gets into the script.

**Response (500)**: `WEBAUTHN_ALLOWED_ORIGINS` names no usable address or one that
cannot be read, such as a wildcard, or `public/` holds the script of another
version. The log names the cause.

---

## Interpretation & Reporting APIs

*Note: Interpretation endpoints require authentication; only `/interpretation/allEntries` requires a role. The group-by actions use `#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]`. Visibility is scoped in code: in the group-by actions (`BaseInterpretationController::getEntries`) only `PL` and `ADMIN` users see the entries of others, everybody else gets only their own, and `allEntries` answers `403` to everybody else.*

### GET /interpretation/allEntries
**Purpose**: Retrieve the entries of all people, page by page

**Authentication**: Session, or Bearer PAT with `reporting:read`. Only for admins and project leads, everybody else gets `403`

**Query Parameters** (one that is missing or empty does not filter, and neither does the ID `0`):
- `datestart`, `dateend`: First and last day, only as YYYY-MM-DD. Another form (`30.09.2024`, `30.09.24`, `0`) is not refused, and the result is then undefined: the filter can match nothing, everything or another day
- `user`: User ID
- `customer_id` (or `customer`): Customer ID
- `project_id` (or `project`): Project ID
- `activity_id` (or `activity`): Activity ID
- `maxResults`: Entries on a page (default: 50, no upper limit)
- `page`: Number of the page, the first one is `0` (default)

Other parameters do not filter. `team` and `start` must be integers when they are sent.

**Order**: Newest first, by day, start and ID. The order is unique, so the pages hold each entry exactly once as long as nobody adds, moves or deletes an entry of the selection between two requests. For a report, choose a closed period with `datestart` and `dateend`, or read the period in one request with a `maxResults` that is large enough.

**Response (200 OK)**:
```json
{
  "links": {
    "self": "https://timetracker.example.com/interpretation/allEntries?project_id=12&page=1",
    "last": "https://timetracker.example.com/interpretation/allEntries?project_id=12&page=9",
    "prev": "https://timetracker.example.com/interpretation/allEntries?project_id=12&page=0",
    "next": "https://timetracker.example.com/interpretation/allEntries?project_id=12&page=2"
  },
  "data": [
    {
      "id": 123,
      "date": "2024-09-14",
      "start": "08:00",
      "end": "16:00",
      "description": "Work description",
      "ticket": "PROJ-456",
      "duration": 480,
      "durationMinutes": 480,
      "durationString": "08:00",
      "extTicket": null,
      "source": "human",
      "estimated": false,
      "pairedEntry": null,
      "version": 1,
      "ruleOwned": null,
      "user_id": 6,
      "project_id": 12,
      "customer_id": 5,
      "activity_id": 2,
      "worklog_id": null
    }
  ]
}
```

`prev` is `null` on the first page, `next` on the last one, and `last` when no entry matches.

**Errors**:
- `400 Bad Request`: A value has the wrong type (`project_id=abc`), or `page` is negative or too large
- `403 Forbidden`: Not an admin or project lead (`message` says so), or a token without `reporting:read` (the body is `{"error": "Forbidden"}`)

### POST /interpretation/allEntries — deprecated
**Deprecated** (ADR-022): alias of `GET` with the same answer; removal in v9. A successful response carries a `Deprecation: true` header.

The filters are read from the query string only. A filter in the request body has no effect, and the answer then holds the entries of everybody.

### GET /interpretation/entries
**Purpose**: Get the newest entries that match, at most 50

**Authentication**: Required (`IS_AUTHENTICATED_REMEMBERED`)

**Query Parameters**: `customer`, `project`, `team`, `user`, `activity`, `ticket`, `description` (at least one of these, else `406`), `datestart`, `dateend`, `year`, `month`

**Response (200 OK)**:
```json
[
  {
    "entry": {
      "id": 123,
      "date": "14/09/2024",
      "start": "09:00",
      "end": "17:00",
      "user": 6,
      "customer": 5,
      "project": 12,
      "activity": 2,
      "description": "Recent work",
      "ticket": "PROJ-456",
      "duration": "08:00",
      "durationMinutes": 480,
      "class": 2,
      "worklog": null,
      "extTicket": null,
      "source": "human",
      "estimated": false,
      "pairedEntry": null,
      "version": 1,
      "ruleOwned": null,
      "quota": "100.00%"
    }
  }
]
```

`duration` is text here and `durationMinutes` the number, unlike in `/interpretation/allEntries`. `quota` is the share of the listed entries.

### GET /interpretation/user
**Purpose**: Group entries by user

**Authentication**: Required (`IS_AUTHENTICATED_REMEMBERED`)

**Query Parameters**: `customer`, `project`, `team`, `user`, `activity`, `ticket`, `description` (at least one of these), `datestart`, `dateend`, `year`, `month`

**Response (200 OK)**:
```json
[
  {
    "id": 6,
    "name": "john.doe",
    "hours": 160,
    "agentHours": 12.5,
    "quota": "100.00%"
  }
]
```

`hours` counts the entries of people and `agentHours` those of agents. `quota` is the share of all `hours` in the answer.

The other group-by addresses take the same parameters and, except for `/interpretation/time`, answer the same fields, with the ID and the name of the group.

### GET /interpretation/customer
**Purpose**: Group entries by customer

### GET /interpretation/project
**Purpose**: Group entries by project

### GET /interpretation/activity
**Purpose**: Group entries by activity

### GET /interpretation/ticket
**Purpose**: Group entries by ticket (`name` is the ticket, `id` the ID of one of its entries)

### GET /interpretation/time
**Purpose**: Group entries by day

**Response (200 OK)**:
```json
[
  {
    "id": null,
    "name": "24-09-16",
    "day": "16.09.",
    "hours": 7.5,
    "agentHours": 0,
    "quota": "100.00%",
    "expected": 8
  }
]
```

`expected` is the working time of that day by contract. It is `0` on a public holiday, and for `PL` and `ADMIN` when the request does not name one `user`.

---

## System Status APIs

### GET /status/check
**Purpose**: Health check and login status

**Authentication**: Not required

**Response (200 OK)**:
```json
{
  "loginStatus": true
}
```

### GET /status/page
**Purpose**: Status page with system information

**Authentication**: Not required

**Response (200 OK)**: HTML status page

### GET /admin/status
**Purpose**: Administrative system/health status

**Authentication**: Required (`ROLE_ADMIN`)

### GET /admin/status/update
**Purpose**: Update check of the status page. The server asks the GitHub API how many commits the running build is behind `main`. It keeps an answer for one hour and a failed check for five minutes

**Authentication**: Required (`ROLE_ADMIN`)

**Response (200 OK)**:
```json
{"state": "behind", "behind": 3}
```

`state` is `current`, `behind`, `unknown` (a build without a commit that GitHub knows) or `unavailable` (GitHub gave no usable answer within five seconds). `behind` is `null` for every state except `behind`.

---

## Configuration APIs

User preferences are read and written via `GET /api/v2/settings` and `PATCH /api/v2/settings` (partial update: only the supplied keys change). Authentication: session cookie or a personal access token with the `settings:read` / `settings:write` scope. The legacy `POST /settings/save` endpoint has been removed (replaced by `PATCH /api/v2/settings`).

---

## Export APIs

### GET /export/{days}
**Purpose**: Export time entries as CSV

**Authentication**: Required

**Parameters**:
- `days`: Number of days to export (default: 10000)

**Response (200 OK)**: CSV file
```csv
Date,Start,End,Duration,Customer,Project,Activity,Description,Ticket
2024-09-14,09:00:00,17:30:00,08:30,Customer Name,Project Name,Development,Work done,PROJ-456
```

### GET /controlling/export
**Purpose**: Administrative export with advanced filtering

**Authentication**: Required (`ROLE_ADMIN`)

**Query Parameters** (ExportQueryDto):
- `userid`: User ID filter (0 = all users)
- `year`: Year from 1900 to 2100, or 0 for all years. Required on this route
- `month`: Month from 1 to 12, or 0 (the default) for all months. Has no effect with `year=0`
- `project`: Project ID filter
- `customer`: Customer ID filter
- `billable`: Only billable entries (0/1), needs `APP_SHOW_BILLABLE_FIELD_IN_EXPORT`. Leaves out every entry that is known to be not billable: its ticket has no `billable` label, or it has no ticket in a Jira ticket system that books time. An entry whose ticket Jira does not return (deleted, moved, not visible to you) stays, with an empty billable column
- `tickettitles`: Include ticket titles (0/1)

With `APP_SHOW_BILLABLE_FIELD_IN_EXPORT` the file has a billable column: 1, 0, or empty where Jira did not say. Labels and titles are read from Jira with the authorization of the calling user, in one search per 500 tickets, each read page by page. Without `billable` a search that fails leaves only its own tickets without label and title, and after a missing authorization or a search without an answer the ticket system is not asked again; on Jira Server, ticket keys that do not exist in Jira are ignored (not measured on Jira Cloud). All searches of one export together get 15 seconds and each request at most 10, because PHP ends the export after 30; what is not read by then counts as a failed search

**Response (200 OK)**: XLSX file. With `tickettitles=1`, the header `X-Tickets-Without-Title` gives the number of tickets that have no title in the file because Jira did not answer in time or could not be reached (`502`, `503` or `504` of a gateway in front of it included). It is missing when there is none. A ticket that Jira does not know, a search that Jira refused and a missing authorization do not count

**Errors**:
- `401` with `redirect_url`: `billable=1`, and the calling user has not authorized TimeTracker in Jira. Open `redirect_url` to do so
- `422`: no `year`, or `year` or `month` is no number or out of range; `billable=1` while `APP_SHOW_BILLABLE_FIELD_IN_EXPORT` is off; or an export over all months or all years has more entries than fit into its memory, see [the size of a billing export](configuration.md#size-of-a-billing-export)
- `502`: `billable=1`, and a search in Jira failed or was not answered in time. There is no file, because billable entries could be missing in it

The file name says what the file holds: `2025_12_jane.doe.xlsx`, `2025_00_jane.doe.xlsx` for a whole year, `all-years_jane.doe.xlsx` for all years, and `all` in place of the user name for all users.

*A positional legacy route also exists: `GET /controlling/export/{userid}/{year}/{month}/{project}/{customer}/{billable}`. A part left out at its end is 0, so without a year it exports all years.*

---

## Authentication Endpoints

### GET /login
**Purpose**: Display login form

**Response (200 OK)**: HTML login page

### POST /login
**Purpose**: Authenticate user (handled by `App\Security\LoginFormAuthenticator`)

**Form Data**:
- `_username`: Username
- `_password`: Password
- `_csrf_token`: The value of the field in the login form, always `csrf-token`
- `_remember_me` (optional): `on` keeps the login for 30 days

**Header**: `Origin` with the address of the TimeTracker. The [CSRF check](security.md#stateless-csrf-implementation) compares scheme, host and port with the address as the application sees it. Behind a proxy that ends TLS, the application sees `https` only when `TRUSTED_PROXY_LIST` or `TRUSTED_PROXY_ALL` is set, see [Reverse proxy and TLS](DEPLOYMENT_GUIDE.md#reverse-proxy-and-tls). A browser sends the header by itself; a program that sends neither a matching `Origin` nor a matching `Referer` is refused with `Invalid CSRF token.`, also with the right password.

```bash
curl -c cookies.txt -H 'Accept: application/json' -H 'Origin: https://timetracker.example.com' \
  -d '_csrf_token=csrf-token' --data-urlencode '_username=john.doe' --data-urlencode "_password=$PASSWORD" \
  https://timetracker.example.com/login
```

For a script, a personal access token is the simpler way: it needs neither cookie nor second factor.

**Response**: the [rules for a page and a program](#requests-without-a-valid-login) decide the form. A form post of the browser is redirected, a program that sends `Accept: application/json` gets JSON; the session cookie comes with both. `curl` without options is answered like the form.

| Result | Program | Form post |
|--------|---------|-----------|
| signed in | `200` `{"ok": true, "redirect": "/"}` | `302` to the start page, or to the page that was asked for |
| password right, second factor missing | `401` `{"ok": false, "twoFactorRequired": true}` | `302` to `/2fa` |
| refused | `401` `{"ok": false, "error": "…"}` | `302` to `/login`, which shows the error |

`error` is an English text. Refused credentials get `Authentication failed. Please check your credentials.` for every name. One more field can come with `error`, each in its own case only:
- `retryAfterMinutes`: too many failed logins; the number of minutes to wait, or `null` when it is not known
- `passkeyRequired: true`: the password is right, but the account has to sign in with its passkey
- `passwordLoginUnavailable: true`: the LDAP directory cannot be asked, so the password was not checked. Each attempt counts as a failed login ([login limit](TROUBLESHOOTING.md#login-limit-while-the-directory-is-down)); the log names the cause

*The `_login`/`_logout` routes are defined in `config/routes.yaml` (no `#[Route]` attribute on `SecurityController`).*

### POST /2fa_check
**Purpose**: Second step of the login, with the session cookie of the first one

**Form Data**:
- `_auth_code`: Code of the authenticator app, or a backup code

**Response**: as for `POST /login`; a wrong code sends a form post back to `/2fa` and answers a program with `401` and a fixed key in `error`: `{"ok": false, "error": "code_invalid"}`, or `code_reused` for a code that was used before. After too many wrong codes `error` is an English text, with `retryAfterMinutes`.

### GET /logout
**Purpose**: Logout current user (intercepted by the firewall's logout handler; CSRF-protected via the `logout` token id, session invalidated)

**Response (302 Found)**: Redirect to `/login`

### GET /jiraoauthcallback
**Purpose**: Handle Jira OAuth callback

**Query Parameters**:
- `oauth_token`: OAuth token
- `oauth_verifier`: OAuth verifier

---

## Error Handling

### HTTP Status Codes

#### Success Codes
- `200 OK`: Request successful, data returned
- `201 Created`: Resource created successfully
- `204 No Content`: Request successful, no data returned

#### Client Error Codes
- `400 Bad Request`: Invalid request data, validation errors
- `401 Unauthorized`: Authentication required
- `403 Forbidden`: Access denied, insufficient permissions
- `404 Not Found`: Resource not found
- `406 Not Acceptable`: Request cannot be processed
- `422 Unprocessable Entity`: Validation errors in request payload

#### Server Error Codes
- `500 Internal Server Error`: Unexpected server error

### Error Response Format

```json
{
  "error": "Error message",
  "code": 400,
  "details": {
    "field": "Specific field error",
    "validation": ["List of validation errors"]
  }
}
```

### Common Error Scenarios

1. **Authentication Errors** ([which request gets which answer](#requests-without-a-valid-login)):
   - Missing or expired session, program: `401 Unauthorized`
   - Missing or expired session, page in the browser: redirect to `/login`

2. **Authorization Errors**:
   - PL permission required: `403 Forbidden`
   - Resource ownership: `403 Forbidden`

3. **Validation Errors**:
   - Required field missing: `400 Bad Request`
   - Invalid format: `422 Unprocessable Entity`
   - Business rule violation: `406 Not Acceptable`

4. **Resource Errors**:
   - Entity not found: `404 Not Found`
   - Inactive resource: `400 Bad Request`
   - Constraint violation: `409 Conflict`

---

## Response Formats

### Standard JSON Response
```json
{
  "data": {},                   // Response payload
  "message": "Success",         // Optional message
  "timestamp": "2024-09-14T10:30:00Z"
}
```

### Paginated Response
```json
{
  "data": [],                   // Array of items
  "total": 245,                 // Total count
  "page": 2,                    // Current page
  "limit": 25,                  // Items per page
  "first": "/endpoint?page=1",  // First page URL
  "last": "/endpoint?page=10",  // Last page URL
  "next": "/endpoint?page=3",   // Next page URL
  "prev": "/endpoint?page=1"    // Previous page URL
}
```

### Collection Response
```json
[
  {
    "id": 1,
    "name": "Item 1"
  },
  {
    "id": 2,
    "name": "Item 2"
  }
]
```

### Empty Response
For successful operations without data:
```json
{
  "message": "Operation completed successfully"
}
```

---

## Rate Limiting

Currently, the TimeTracker API does not implement rate limiting. However, consider the following recommendations for high-volume usage:

- **Bulk Operations**: Use `/tracking/bulkentry` for creating multiple entries
- **Batch Requests**: Group related operations when possible
- **Pagination**: Use appropriate `limit` values for large datasets
- **Caching**: Implement client-side caching for relatively static data

---

## Integration Examples

### Creating a Time Entry
```javascript
const response = await fetch('/tracking/save', {
  method: 'POST',
  headers: {
    'Content-Type': 'application/json',
  },
  body: JSON.stringify({
    date: '2024-09-14',
    start: '09:00:00',
    end: '17:30:00',
    project_id: 10,
    customer_id: 5,
    activity_id: 2,
    description: 'API integration work',
    ticket: 'PROJ-456'
  })
});

const data = await response.json();
```

### Fetching User Data
```javascript
const response = await fetch('/getData?days=7');
const entries = await response.json();
```

### Administrative Operations (PL users)
```javascript
// Create customer
const customer = await fetch('/customer/save', {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({
    id: 0,
    name: 'New Customer',
    active: true,
    global: false,
    teams: [1, 2]
  })
});

// Get interpretation report
const report = await fetch('/interpretation/allEntries?datestart=2024-09-01&dateend=2024-09-30');
const reportData = await report.json();
```

---

This API reference provides comprehensive coverage of all TimeTracker endpoints. For specific implementation details, validation rules, and entity relationships, refer to the [DTO Documentation](./DTO_DOCUMENTATION.md).