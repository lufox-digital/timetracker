# ADR-020: Jira Subticket Sync and Ticket→Project Resolution

**Status:** Accepted — subtickets are synced from the ticket system (manual admin
action, CLI, or cron) and participate in ticket→project resolution, with an exact
subticket match taking precedence over the `jira_id` prefix rule.
**Date:** 2026-07-04
**Relates to:** [ADR-016](ADR-016-solidjs-frontend-rewrite.md) (the SolidJS rewrite that
dropped the legacy in-app refresh timer), [ADR-017](ADR-017-jira-cloud-oauth2.md) (the
OAuth flow whose per-user token the sync uses), [ADR-005](ADR-005-caching-strategy.md)
(node-local caching — why a scheduled refresh, not a shared push).

## Context

A TimeTracker project binds to Jira through two independent axes:

- **`jira_id`** — a comma/space-separated list of Jira **project prefixes** (e.g.
  `SA, ACMESUP`). When a user types a ticket, its prefix is matched against this list to
  auto-assign the project ([#453](https://github.com/netresearch/timetracker/pull/453)),
  and the same rule validates the ticket on save
  ([`SaveEntryAction::validateTicketPrefix`](../../src/Controller/Tracking/SaveEntryAction.php)).
- **`subtickets`** — a comma-separated list of concrete **ticket keys** synced from Jira:
  the sub-issues of the project's main ticket(s)/epic(s) in `jira_ticket`
  ([`SubticketSyncService`](../../src/Service/SubticketSyncService.php), which walks
  subtasks and epic-linked issues via the project lead's OAuth token).

The gap this ADR closes: the subtickets were **synced and displayed but never used**.
A ticket that belongs to a project only by being one of its synced subtickets — for
example an epic-linked issue that lives in a *different* Jira project, so its prefix is not
in `jira_id` — could not be auto-assigned and was rejected on save. The legacy ExtJS admin
had the sync buttons and a 15-minute in-app timer that reloaded project data "to make
subtickets available"; the SolidJS rewrite carried over neither until
[#546](https://github.com/netresearch/timetracker/pull/546) (the sync UI) and this change
(the resolution wiring).

## Decision

1. **Subtickets participate in ticket→project resolution, and an exact subticket key match
   wins over a prefix match.** A synced subtickets list enumerates specific keys, so it is
   more precise than the project-wide prefix rule; when a typed key is an exact subticket of
   one project and a prefix match of another, the subticket owner is chosen. The frontend
   auto-assign ([`Tracking.tsx`](../../frontend/src/pages/Tracking.tsx)) checks subtickets
   first, then falls back to the `jira_id` prefix. The backend accepts the same on save
   (`SaveEntryAction::isKnownSubticket`), so the client maps no ticket that the server would
   reject, as long as its project list is current (see decision 2).

2. **The subtickets column is refreshed by an explicit sync, not an in-app poller.** Three
   triggers, all calling the one service:
   - the admin **"Sync subtickets"** (per project) and **"Sync all subtickets"** (toolbar)
     actions (`POST /projects/{id}/syncsubtickets`, `POST /projects/syncsubtickets`);
   - the CLI `tt:sync-subtickets [project]`, intended for **cron** (see
     [subticket-sync.md](../subticket-sync.md));
   - an implicit sync when a project is saved
     ([`SaveProjectAction`](../../src/Controller/Admin/SaveProjectAction.php)).
   The legacy 15-minute in-app timer is **not** restored. It read customers and projects from
   TimeTracker again and never asked Jira, so it was no sync. How fresh the server's list is
   remains a scheduling concern, handled by cron. How fresh the list of an open page is
   follows from its use (amendment of 2026-12-30, #1249):
   - The worklog reads the projects and customers again when somebody **opens the ticket
     field**, unless they are less than a minute old. Without this, a page that stays visible
     keeps its list: TanStack Query reads it again only when the page is mounted, its tab
     becomes visible or the network connection returns, and the refresh button reads the
     entries alone. A timer would leave the wrong list in use between two reads and send
     requests from tabs that nobody uses.
   - Committing the ticket does not wait for the answer, because Tab and Enter need the derived
     project at once to find the next field. The commit takes the newest list that has arrived.
   - **Remaining gap:** a ticket that is pasted and committed before the answer arrives, or whose
     read fails, gets the project of the old list. The save checks only the project that it is
     sent. It stores a subticket that the old list lacks on the project of its prefix, without
     a message. It refuses a subticket that a sync has taken away from the project, unless the
     prefix fits. Correcting the row afterwards was tried and rejected: a late
     correction and a save that waits for the list compete with what the person types, picks or
     prolongs in the meantime, and need their own state for each row.

3. **A `projects.subtickets_synced_at` timestamp records the last sync.** Null = never
   synced. It is stamped on every successful sync and surfaced (read-only) in the projects
   admin, so an operator — and the cron documentation — can spot projects whose subtickets
   have gone stale.

4. **Which projects a sync touches, and what a failure does** (amendment of 2026-12-30, #1222,
   #1245, #1250). The toolbar action and the CLI without an argument are one full run: the
   same selection (`ProjectRepository::findForSubticketSync`) and the same loop
   (`SubticketSyncService::syncProjects`).
   - A full run reads the **active** projects on a ticket system of **type Jira** that have a
     **ticket number**. Active projects without a ticket number have no subtickets: their list
     is cleared by one statement, without a request. An inactive project keeps its last list;
     its own button and `tt:sync-subtickets <id or name>` still sync it.
   - A project that fails does not stop the run. The page and the CLI name each failed project
     with the reason; the CLI ends with exit code 1. Every request has a time limit (10 seconds
     to connect, 60 seconds in total). The run skips the other projects of a ticket system when
     no connection is made, or when two projects in a row end with a missing answer: a time limit
     that passed, or the 504 of a proxy before Jira. Each of the others could wait as long again.
     One such project alone skips nothing, because a single large epic can be slow. A project in
     between that ends with an answer of Jira starts the count again. On the page a refused
     connection does not, because it has the same status as a missing setting.
   - PHP ends a web request after 30 seconds. A web request (the toolbar action, the button of a
     project, the save of a project) therefore gives all its requests to Jira together 20 seconds
     (`JiraRequestDeadline`), and each at most 10. They end 25 seconds after the begin of the web
     request in any case, because a second request of the same login first waits for the session.
     The toolbar action stops at the project that
     this time cuts off and names it and the rest as not tried. The page syncs those through the
     route for one project, one after the other, so each gets a web request of its own; it shows
     the progress and can be stopped. A longer limit for PHP was rejected, because every
     installation and every proxy before it would have to set it. A background job was rejected,
     because the application runs no worker. The CLI has no such total.
   - A Jira connection that is missing or refused is reported with the name of the **project
     lead** and of the ticket system, because only the lead can renew it. The message holds the
     address in TimeTracker that starts the connection, because the list in the settings leaves
     out a Jira that books no worklogs. Both cases have one text: a rejected token refresh
     empties the stored tokens, so the first refusal is a missing connection from then on. The
     authorize URL of Jira stays out of the message; it works only for the lead.
   - No status of Jira becomes a status of TimeTracker. In particular the browser reads a 401
     as a lost session, so a refused connection of the lead answers 400. The texts of Jira and
     of the database go to the server log only.

## Consequences

- A ticket from another Jira project can be tracked against a project once it appears in
  that project's synced subtickets — the motivating n-Jira-tickets→1-project case — without
  widening the `jira_id` prefix list (which would also admit unrelated tickets).
- The subtickets list is only as fresh as the last sync. Without a cron job it drifts as
  epics gain sub-issues; the timestamp column makes that visible rather than silent.
- Resolution is a two-pass find (subtickets, then prefix) over the in-memory project list —
  negligible for the project counts here. The backend validation applies the same two rules to
  the chosen project alone. It does not notice that another project lists the key.
- The sync needs the project's lead user to hold a valid Jira OAuth token; a project without
  a ticket system, lead, or valid token returns a 400, and a Jira that gives no usable answer a
  502 (both surfaced inline in the admin).
- Subtickets that an inactive project gains after its last sync are unknown to the worklog
  import, which resolves tickets to inactive projects as well.
