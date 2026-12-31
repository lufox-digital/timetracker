# Jira Subticket Sync

TimeTracker can pull the **sub-issues** of a project's Jira epic(s)/main ticket(s) into
the project and use them to resolve tracked tickets to that project — even when a ticket
lives in a different Jira project. See
[ADR-020](adr/ADR-020-subticket-ticket-resolution.md) for the design rationale.

## What it does

For a project that has a ticket system, a **main ticket** (`jira_ticket`, e.g. an epic key
or a comma-separated list), and a **project lead** with a valid Jira OAuth token, the sync
walks each main ticket's subtasks and epic-linked issues via the Jira API and stores the
resulting ticket keys in the project's `subtickets` field (comma-separated). It also stamps
`subtickets_synced_at`.

Those keys then drive ticket→project resolution when a user types a ticket in the work-log:

- An **exact subticket match wins** — a ticket listed in a project's subtickets is assigned
  to that project even if its prefix is not in the project's `jira_id`.
- Otherwise the usual **`jira_id` prefix** rule applies.

The backend validates saves the same way, so it accepts every ticket that the UI auto-assigns from
a current project list.

## Configure a project

In **Administration → Projects**, a project must have:

1. a **Ticket system** (the Jira instance);
2. a **Jira ticket** (`jira_ticket`) — the epic/main issue whose sub-issues to collect;
3. a **Project lead** who has authorized Jira via OAuth ([ADR-017](adr/ADR-017-jira-cloud-oauth2.md)),
   because the sync uses that user's token.

Without a ticket system, a project lead or a valid Jira connection of the lead, the sync returns
`400` (shown inline in the admin). A project without a Jira ticket has no subtickets: its list is
cleared, and Jira is not asked.

## Trigger a sync

- **Admin UI** — the Projects grid has a per-row **Sync subtickets** button and a
  **Sync all subtickets** toolbar button. The toolbar button lists the projects that failed
  under each reason. The **Subtickets synced** column shows when each
  project was last refreshed (`—` = never).
- **On project save** — saving a project re-syncs it implicitly.
- **CLI** — for scheduled refreshes:

  ```bash
  # All active Jira projects with a ticket number
  docker compose exec app php bin/console tt:sync-subtickets

  # A single project by ID or by name, also an inactive one
  docker compose exec app php bin/console tt:sync-subtickets 42
  docker compose exec app php bin/console tt:sync-subtickets "Website relaunch"
  ```

  A name is unique only within a customer. When several projects have the name, the command
  lists their IDs and customers and syncs none of them. Add `-v` to see each project and the
  number of its subtickets, `-vv` to see the ticket keys.

  (Use the service/container name for your environment, e.g. `app-dev` in the dev profile.)

### Which projects a full run covers

**Sync all subtickets** and the command without an argument do the same: they sync every
**active** project that has a ticket number and a ticket system of type **Jira**. Inactive
projects keep their last subtickets.

A project that fails keeps its last subtickets too, and the run goes on with the next one. The run
skips the other projects of a Jira and reports them with the same reason when that Jira takes no
connection, or when two projects in a row end with an answer that does not come in time (a `504` of a
proxy before Jira counts as well). A request of the command has 60 seconds, one of a web request 10 seconds.

The command prints one line for each failed project (ID, name, customer and reason) and ends with
exit code **1** if at least one failed or the run ended early, otherwise with **0** and without
output. In production, the log entries of a failure appear on the error output as well.

PHP ends a web request after 30 seconds, and waiting for Jira counts. A web request therefore spends
at most 20 seconds on Jira. After **Sync all subtickets**, the page syncs the projects that this time
was not enough for one by one, each in a web request of its own. It shows the progress and a button to
stop. Keep the page open until then: leaving it ends the run, and what is synced stays stored. A
project that needs more than 20 seconds in total, or more than 10 seconds for one request, can only be
synced by the command. It has no total, and each of its requests has 60 seconds.

Requests of the same login wait for each other. The time that a web request has waited counts, so
fewer than 20 seconds can be left for Jira.

## Keep it fresh with cron

There is **no in-app polling** — the subtickets list is only as current as the last sync.
Schedule the CLI command to keep it fresh. The `subtickets_synced_at` column makes staleness
visible in the admin.

An open worklog page needs no reload after a sync: it reads the project list again when somebody
opens a ticket field, unless the list is less than a minute old. A ticket that is entered before the
answer arrives, or while the server cannot be reached, still gets the project of the old list. Check
the project of the row in that case.

**Host crontab** (runs the command inside the running `app` container nightly at 03:17):

```cron
17 3 * * * cd /srv/timetracker && docker compose exec -T app php bin/console tt:sync-subtickets >> /var/log/tt-subticket-sync.log 2>&1
```

**systemd timer** (alternative): a `tt-subticket-sync.service` running the same
`docker compose exec -T app php bin/console tt:sync-subtickets`, plus a
`tt-subticket-sync.timer` with `OnCalendar=*-*-* 03:17:00`.

The reason of a failure can contain the user name of a project lead, so the log file holds user
names. The exit code is 1 when at least one project failed: a systemd service then shows as
failed, although the other projects are up to date.

Pick a cadence that matches how often your epics gain sub-issues — nightly is usually
enough. Run it more often, for example hourly, where people book on new sub-issues on the day
they are created: until the next sync, the ticket prefix alone decides the project. The command
is idempotent: it overwrites each project's subtickets with the current Jira state, so
re-running it is safe.

## Troubleshooting

| Symptom | Cause |
|---|---|
| `400` No ticket system configured for project | The project has no ticket system. |
| `400` Subtickets can only be read from Jira … | The ticket system of the project is of another type, for example OTRS. |
| `400` The project has no project lead … | Set a project lead. |
| `400` The Jira connection of … (project lead) to … is missing or no longer valid … | The named user has to log in to TimeTracker, open the address in the message (`/jira/connect/<ID of the ticket system>`) and allow the access. Nobody else can do it for them: the address always connects the account that is logged in. |
| `502` Jira could not be reached or did not give a usable answer … | Jira is down, answers with an error, or is not set up correctly. The server log has the answer. |
| `502` The time of one web request is not enough … | The project has too many or too slow Jira tickets for the page. Use `tt:sync-subtickets <ID>`. |
| `504` Jira was reached, but gave no answer within 10 seconds … | Jira is slow for this project. Use `tt:sync-subtickets <ID>`, which gives each request 60 seconds. |
| `504` Jira could not be reached or did not give a usable answer … | Jira took no connection, or a proxy before Jira got no answer from it. |
| `500` An internal error occurred … | The server log has the details. |
| Subtickets empty after sync | The project's `jira_ticket` is unset, or the epic has no sub-issues. |
| A ticket still isn't auto-assigned | It is neither in a project's subtickets nor matches a `jira_id` prefix — sync the owning project, or add the prefix. |
| A new subticket was booked on the project of its prefix | The project list of the page did not have it yet: no sync had found it, or the ticket was entered before the page had read the list again. Correct the project of the entry. |
