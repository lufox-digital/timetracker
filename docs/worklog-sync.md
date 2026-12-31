# Jira Worklog Sync

TimeTracker keeps entries and Jira worklogs **bidirectionally in sync**: local edits are pushed to Jira with a lease check (saving an entry no longer silently overwrites a Jira-side edit), and worklogs added, edited, deleted, or moved directly in Jira flow back into TimeTracker. Sync is **opt-in and per-user**: every Jira operation runs under an accountable person's own token. See [ADR-023](adr/ADR-023-jira-worklog-bidirectional-sync.md) (and its 2026-07-10 amendment) for the design.

## Who gets synced, under whose token

There is no central "sync user" and no anonymous background account. For each worklog, the token that reads and writes it is chosen by three rules, in order:

1. **Author opted in** — the author enabled *Sync my Jira worklogs* for this ticket system (`users_ticket_systems.sync_enabled` on their own row) → synced under the **author's** token; the author is responsible.
2. **A PO opted into sync-all** — a project owner (ROLE_PL or ROLE_ADMIN) enabled *Sync all worklogs I can access* (`sync_all` on the PO's row) and their Jira token can see the worklog → synced under the **PO's** token; the PO is responsible.
3. **Otherwise** → not synced.

Writes are full bidirectional and **Jira-permission-gated**: what a token may do in Jira, TimeTracker lets it do — there is no extra permission gate beyond the opt-in. A lease failure still parks a conflict; a Jira-permission denial surfaces as an `error` item.

## What the cron does

`tt:sync-worklogs <ticket-system-id>` runs both opt-in passes for one ticket system:

1. **Self-sync** — for every user who opted their own worklogs in (`sync_enabled`, connected, non-empty token), sync that user's worklogs under their own token.
2. **PO sync-all** — for every project owner who opted into sync-all, read the PO-visible worklogs for the window, skip authors already covered by pass 1, map each remaining author to a TimeTracker or shadow user, and sync each under the **PO's** token.

Each synced target user becomes one `sync_run` (type `sync`, triggered by the token owner). For each target the ADR-023 reconciliation matrix runs over the window:

- entry changed, Jira unchanged → push (lease-checked),
- entry unchanged, Jira changed → pull the changed fields into the entry,
- both changed, different fields → merge (pull remote fields, push the result; the push's lease compares the worklog the run read, so only a change in Jira after that read parks the merge as a conflict; a push Jira refuses records no sync, so the state keeps its status and last sync time),
- both changed, same field → parked as **conflict**, no writes,
- deleted in Jira → the worklog is first read once from the issue its entry names, which the windowed search does not cover: a worklog re-dated outside the window still exists, and its new date is pulled into the entry instead of the entry being deleted. Only when Jira no longer has it there does it count as gone — then move detection first (a matching new worklog re-links the entry, under the same version check as a pull, which also compares the link, so a pull of another run cannot write a replaced worklog's values into the relinked entry; when it sits on another issue, the link is stored only together with the entry's move to that issue; a relink that is refused because the entry changed meanwhile is an error item that leaves the old link and sync base for the next run; a worklog moved to an issue of no project cannot take the entry along, so the entry is linked to it on its own ticket under the same check and the failed move is an error item naming the issue and the worklog, after which the next run finds that worklog missing on the entry's issue and parks the entry as **orphaned**); otherwise a clean entry is deleted, a locally modified entry is parked as **orphaned**. A deletion or move is only concluded where the read could see the worklog: when an issue's worklogs could not be fetched or the issue search was capped (reported as `error`/`truncated` items), a missing worklog may sit on any unread issue — whatever issue key its entry still stores — so no entry of that run is deleted, parked or relinked; a worklog Jira returned but that could not be read blocks only the entry that holds it, and blocks the whole run where no local entry holds it at all — such a worklog is of unknown issue, start and duration, so it may be the one Jira created when a missing worklog was moved. Such entries count as `absence_unverified` and stay linked until a run reads them without that gap (a gap that persists, such as a worklog stored without a start, keeps its entry unverified). When the gap spans the run (a failed issue fetch or a capped search), a remote worklog that may be their move (same start and duration) is held back from the import rather than imported as a duplicate, and reported as a `remote_only` item naming every such entry, with the counter `lookalike_held`. A lookalike of a worklog that merely could not be read is imported as usual: that worklog still exists, so it has not moved,
- worklog with no matching entry → auto-imported when the ticket system has a default import activity, otherwise reported as `remote_only`; a worklog that already belongs to an entry outside this run counts as `already_linked` and is left alone. Right before it creates the entries, the import reads the worklogs that passed every other check once more, in one request per issue (`worklog/list` by id): one deleted since the run's read (the entry it belonged to was deleted, or moved to another ticket, meanwhile) is not imported and counts in `gone_before_import`; Jira failing that read (a 4xx answer such as 403, 429, 5xx, no answer) makes each of the issue's worklogs an `error` item with Jira's own words, the run goes on with the next issue, and the next run imports them; a refused token ends the run, as on a write, after the run has saved the entries it changed until then and recalculated their days' classes. The standalone import does the same.

Entries without a ticket — an empty ticket or `0`, which the app treats as no ticket — are not sync candidates: they are neither pushed nor verified, and do not count as errors.

A pull or merge changes an entry only when nobody changed it in TimeTracker since the run read it: the check and the write run under a lock on the entry's row, and the pulled values are stored at once. An entry changed meanwhile keeps that change and is reported as an `error` item, counted in `errors`; the next run compares it with Jira again. The same holds for an entry whose row another write holds past the lock wait. The worklog id Jira returns for a push is stored on its own, outside the run's other writes, so a write of the run that fails later cannot lose it. It is stored only when the push changed it, and only while the entry's row still holds the link this request last read or stored: a link another request stored meanwhile stays, the entry takes it, and a worklog the push booked is deleted again, so Jira does not hold the time twice. Such an entry is reported as an `error` item; when that delete fails, the item names the worklog to remove in Jira.

Agent walltime entries (ADR-025 §7) are never pushed or reconciled — a Jira worklog is the human labour line. A worklog still linked to an agent entry (booked before that rule) counts as `agent_worklogs` (and in `errors`) and is reported as an `error` item naming the entry, so it can be removed in Jira. Re-attributing a synced entry to the agent removes its worklog on save and drops the entry's sync state. Resolving a parked state of an agent entry, with either winner, only drops the state (action `dropped_agent_state`): nothing is pushed and the entry is not deleted.

While the booking rule is on, several agent entries can share one human entry and so one worklog ([ADR-031](adr/ADR-031-booking-rule-for-agent-work.md)). The human entry is the one that is pushed and reconciled, like any other. A pull that changes it takes it from the rule: later bookings of the same ticket and window start a second entry with its own worklog. A pull that moves it to another issue does not move its agent entries. When a run deletes it, because its worklog is gone in Jira, the agent entries stay without a link and count for no later booking. An entry that is parked as a conflict or as orphaned is not calculated again. Only one request at a time sends the worklog of an entry that the rule wrote, and it sends again until Jira has the stored version. When the process ends during a send, the worklog can keep the old values. The next `tt:sync-worklogs` run pushes the entry then, if its person opted in and its day is in the window of the run. Without a sync run, the next save of the entry or the next booking that joins it sends the values, and so does `tt:recalculate-agent-bookings --apply` for the day.

There is **no cursor**. Each run rescans a bounded date window; identity matching by worklog id makes re-runs idempotent, so overlapping windows are free and a failed run simply re-reads the same window.

## Opt in — via Settings

Activation is self-service; no admin has to configure a sync user.

- **Each user** opts in under **Settings → Jira worklog sync**: a *Sync my Jira worklogs* toggle per connected Jira ticket system. Their own worklogs are then read and written under their own Jira OAuth token ([ADR-017](adr/ADR-017-jira-cloud-oauth2.md)) on the next cron run.
- **A project owner** (ROLE_PL / ROLE_ADMIN) additionally sees *Sync all worklogs I can access in Jira*. Enabling it covers colleagues who don't use TimeTracker or haven't opted in — under the PO's token, limited to what the PO's Jira permissions expose. Shadow users are created for authors with no TimeTracker account so their imported time is booked to the right person.

A user must have a **connected Jira token** for a ticket system before the toggle does anything; a disconnected or token-less connection is skipped.

## Configure the ticket system

The only per-`ticket_systems` setting left is:

- **Default import activity** (`sync_default_activity_id`) — the activity assigned to auto-imported Jira-born worklogs. Optional: without it, unmatched worklogs surface as `remote_only` items and are never imported unattended.

Set it under **Administration → Ticket systems** (the admin save endpoint accepts `syncDefaultActivityId`; `null` clears it), or directly:

```sql
UPDATE ticket_systems SET sync_default_activity_id = 7 WHERE id = 1;
```

The former `sync_user_id` and `worklog_sync_cursor` columns are dropped — the sync-user admin field and the `--since` cursor are gone.

### Internal Jira mirror

A project can mirror its tickets into a second, internal Jira (`internal_jira_project_key` plus `internal_jira_ticket_system` on the project). Saving an entry on such a project rewrites it to the mirror issue, keeps the external key in `internal_jira_ticket_original_key`, and books the worklog in the **internal** Jira — while the project itself still points at the external ticket system. The rewrite runs after the save is stored and after the Jira lookup, so it is written only if nobody changed the entry in between (checked under a lock on its row, #1118); otherwise the entry keeps that change and its external ticket, no worklog is booked, and a warning is logged.

Such an entry, like one whose remap failed in Jira, waits for its remap: it carries an external ticket without an original key, and its worklog belongs to the internal Jira (when that ticket system books worklogs). Nothing books it on the project's own Jira (#1118). The sync queries of the own ticket system leave it out, and the next push attempt runs the remap instead: its next save, the pending push after a Jira authorization (one entry, like the push), and a sync run of the own or the internal ticket system, which counts `remapped` (`would_remap` in a dry run) and reports a remap the internal Jira refuses, or one the version check leaves because the entry was changed or held by another write meanwhile, as an error item of that entry (the entry stays pending, and the next run tries again). The remap is stored before the worklog is booked under the entry user's token. A booking the internal Jira refuses is a push error item, and the mirrored entry, now without a worklog id, is a candidate of the internal ticket system's next sync run, which books it; this also covers a save whose remap succeeded and whose booking failed. A waiting entry that holds a worklog id is not remapped by a run: only its save knows the ticket that worklog was booked on. The id names a worklog of the own Jira when the entry was booked there while the internal Jira booked no worklogs; the sync run of the own ticket system compares such an entry there and pushes an edit made since. The id can also name a worklog of the internal Jira, when a change from an internal ticket left the remap (#941); the own Jira does not hold it, so the run parks the entry as `orphaned` without a write, and the pending push, which would post a new worklog when it finds none, leaves every waiting entry out. Conflict resolution refuses "local wins" for a waiting entry without a worklog id or with a worklog the own Jira does not hold, and refuses "remote wins" when that worklog is gone (it would delete the entry while the internal Jira may still hold the time); both refusals ask the user to save the entry so the remap runs. The verify report compares a waiting entry that holds a worklog id like the run; one whose worklog the own Jira does not hold is reported as `local_only` (remote missing). Known limit: such an entry is remapped only by its save (#1118).

Sync knows about those entries only in one direction. They are excluded from sync candidates, so nothing is ever pushed or reconciled against the wrong Jira. The same exclusion covers a ticket of the internal project that carries no original key, for example one typed by hand: it is booked in the internal Jira only, never in the project's own one. But the lookup that recognises a remote worklog as already belonging to an entry is scoped by the project's ticket system as well, so a run against the **internal** ticket system does not find their entries: their worklogs are reported as `remote_only` import candidates, and a configured default import activity would import them as new entries — duplicating time that TimeTracker already holds.

Until a worklog records which ticket system it belongs to (a schema change, see [ADR-023 §7](adr/ADR-023-jira-worklog-bidirectional-sync.md)), the rule is: **leave `sync_default_activity_id` unset on a ticket system that serves as an internal mirror**, and treat `remote_only` items from such a run as already-booked time rather than as imports.

## Running it

Preview a window with `--dry-run` first — counters and parked items are reported, nothing is written:

```bash
docker compose exec app php bin/console tt:sync-worklogs 1 --from=2026-07-01 --to=2026-07-31 --dry-run
```

Without `--from`/`--to` the window is a **rolling 30 days** (`--from` = 30 days ago, `--to` = today). When the preview looks right, run it without `--dry-run`:

```bash
docker compose exec app php bin/console tt:sync-worklogs 1
```

Options: `--from=Y-m-d`, `--to=Y-m-d`, `--dry-run`. There is no `--since` and no `--user` — the cron always runs the opt-in users plus PO coverage. The command exits non-zero when any run FAILED (a `completed_with_errors` run, one with item errors, does not fail it), and prints a note (and exits 0) when nobody opted in and no PO opted into sync-all for this ticket system.

## Keep it fresh with cron

There is **no in-app polling** — schedule the CLI command per ticket system.

**Host crontab** (runs the command inside the running `app` container every 15 minutes for ticket system 1):

```cron
*/15 * * * * cd /srv/timetracker && docker compose exec -T app php bin/console tt:sync-worklogs 1 >> /var/log/tt-worklog-sync.log 2>&1
```

**systemd timer** (alternative): a `tt-worklog-sync.service` running the same `docker compose exec -T app php bin/console tt:sync-worklogs 1`, plus a `tt-worklog-sync.timer` with `OnCalendar=*:0/15`.

Each target's issue-key search reads pages of up to 500 issues and stops after 100 pages (at most 50,000 issues, `JiraOAuthApiService::MAX_SEARCH_PAGES`); when more match, a `truncated` item is reported and the next run's rescanned window picks up the remainder (idempotency makes that free), so short cadences are safe.

## What gets parked, and where to see it

True conflicts are never auto-resolved — they are parked for a human. Every run is persisted as a `sync_run` row with counters, and noteworthy outcomes become `sync_run_item` rows; the command prints both at the end of each run.

Each run ends in one status: `completed` (every item went through), `completed_with_errors` (the run went to its end, but `counters.errors` > 0: some items failed and are listed as `error` items, each with its day where one is known, its issue and the reason), or `failed` (the run itself aborted, e.g. on a token error; nothing after the abort was processed). Jira refusing a single write (a 4xx answer such as 400 for a closed issue, 403, or 404 for a ticket Jira does not have or the user may not see) is an item error with Jira's own message, and the run goes on with the next entry; the entry is listed again by each run until its ticket is corrected; a missing or rejected authorization (401), rate limiting (429), Jira failing on its side (5xx), or a write that gets no HTTP answer at all (connection refused, timeout) fails the run, because every further call would fail the same way. A run that failed on the authorization records `payload.jira_authorization_required: true` and the reason `Jira: 401 - Unauthorized.` in its error item, without the authorize URL (for Jira Cloud that is Atlassian's page with an OAuth state signed for the user); an item error caused by a refused authorization (an issue whose worklogs could not be read, the remap or booking of an entry waiting for its internal ticket) stores the same reason instead of the message; the UI links the user whose token the run used (`triggered_by`) to TimeTracker's connect page of the run's ticket system (`/jira/connect/{id}`) and names that user to everyone else. `running` is only seen while a run is in progress; `partial` is reserved for chunked execution (ADR-023 §4) and is not set today. Runs stored before `completed_with_errors` existed keep the status `completed`. The UI shows a `completed_with_errors` run as a warning with its error count, lists the failed items and tells the user to fix the cause and start the run again; the console commands print the same after the item lines and exit 0. A second run does not duplicate what the first one already transferred or created: a pushed entry keeps its worklog id, which is saved right after the write, and an imported worklog counts as `already_linked`. When Jira booked a worklog but its answer never arrived (a timeout, a reset connection), the entry has no worklog id and that run failed (#1110). So every worklog create is first written to the table `worklog_create_attempts` and committed before the request goes out, with the ticket system, the issue key and id, the user whose token sends it, the entry's author and the link the entry's row held. A create Jira answers, or refuses with a 4xx other than 408, is done once its link is stored; any other outcome leaves the row open, and nothing books that entry again until the row is decided. A save or delete of the entry, the push after a Jira authorization and every sync run decide open rows: under the sender's token while that connection is usable, else the entry author's (the author's too when Jira refuses the sender's token; without a usable author's connection the row stays open; Jira refusing the token of anyone but the user whose push decides leaves the row open for want of a token instead of failing that user's push as their own authorization), they read the issue's worklogs (a save reads one page of 1000 and leaves a longer list to the sync run) and look for worklogs whose comment starts with the entry's marker `#<entry id>: `, that no entry is linked to (the entries of projects mirroring into an internal Jira count on that Jira), and that the sender wrote. The sender is told by the Jira id stored for them only (the account id, on Jira Server the user name); without a stored id by the TimeTracker username, unless another user's connection has that name stored; on Jira Cloud without a stored id the sender's own token asks Jira who it is. A worklog whose author cannot be compared with the sender (no account id, user name or email known on both sides) counts as unknown, not as somebody else's. One such worklog not edited in Jira since it was created (its `updated` stamp at most a second after `created`, or values matching what an earlier decision of the row sent) is taken over: updated with the entry's current values and linked, and an existing sync state of the entry takes that worklog as its base, in the transaction that stores the link. It is deleted instead when the entry was deleted, no longer books on that ticket system (agent walltime, no duration, another issue or ticket system, booking switched off), or was linked to another worklog meanwhile. No such worklog means Jira booked nothing: the row is removed and the entry is booked as usual; so does a 404 for the issue under the sender's token when the sender is the entry's author (one who cannot see the issue cannot book there either; if that user regains access while the issue still holds the first worklog, a later save books the time a second time); for another sender only when the entry author's token gets a 404 too (Jira answers 404 also to a user who may not see the issue). An update or delete without an answer that tells (a timeout, a 5xx, a 408) may still land: the row stays pending (`put_failed`, `delete_failed`) and no decision takes it for 150 s. A row that cannot be decided stays open with its reason (two marked worklogs, one edited in Jira, one another entry is linked to, an author that cannot be told, an issue answering 404 that no second token confirms gone, no usable connection, a refused update or delete, a failed lookup): a push of the entry is refused with that reason (a sync run lists it as an `error` item), a save does not ask Jira again until the entry, its project's ticket system or the usable token changes, and the sync decides up to 50 open rows of a ticket system, the least recently tried first: the cron once for the ticket system before its user runs (a failure deciding one row leaves that row open and the pass goes on; a 429 ends the pass), a single run only the rows of its own user's entries. A row that stays open is an `error` item, counted in `errors`, in the run of the user whose entry it is and in no other run (not one another request works on at that moment, a create or a decision in flight, whose entry the run's push leaves to that request and counts in `push_in_flight`; and one the run's own push was refused for only once, with that refusal); `lost_push_open` counts all open rows of the ticket system. A create's request and the requests that decide a row are limited to 10 s to connect and 60 s in all, well inside a row's lease of 150 s, and so is every request of the deletion of an entry; the requests of a save share 20 s ([why this books nothing twice](worklog-create-outbox.md#time-limits-of-a-save)); so is the remap of an entry waiting for its internal ticket; the other requests of a run keep no time limit. Deleting the entry never waits for this: the delete goes through, and a sync run withdraws the worklog later. While a row is open, a worklog carrying its marker is held back from import and from move detection (`remote_only`, counter `lost_push_held`; an import for some users holds back only those of its target authors, and verify reports such a worklog the same way instead of as an import candidate); a run that pushed an entry leaves out of its import only the worklogs a decision took over or deleted. How a row changes on each event, and who holds its lease, is tabled in [worklog-create-outbox.md](worklog-create-outbox.md). The MCP tool `log_time` writes its entry pair in one transaction and pushes the entries only after it committed; a Jira that refused the token then is named in the tool's answer under `jiraAuthorization`, as in a save response.

Parked kinds:

| Item kind | Meaning |
|---|---|
| `conflict` | Same field edited on both sides. No writes; the remote version is snapshotted on the entry's `worklog_sync_state` row (status `conflict`). |
| `local_only` | Remote worklog deleted: a clean entry was removed, a locally modified entry was parked (sync state status `orphaned`). |
| `remote_only` | Jira-born worklog not imported because no default import activity is configured — or held back because it may be the move of an entry whose own worklog could not be verified in this run (counter `lookalike_held`; `payload.entries` names the entries; look for the `error`/`truncated` item of the same run) — or held back because it carries the marker of an entry whose worklog create may have booked it without an answer and is not decided yet (counter `lost_push_held`). |
| `diverged` | Linked pair differs but has no sync base to diff against; resolve it via the UI or the conflicts API. |
| `unresolved_project` / `probable_duplicate` | Import parked the worklog for a human (see ADR-023 §2). |
| `shadow_user_created` | A PO sync-all run created a placeholder user for a Jira author with no TimeTracker account. |
| `error` | Item-level failure (e.g. unresolvable issue id, or a Jira-permission denial on a write), a Jira worklog still booked for an agent walltime entry, or a worklog create whose answer may have been lost and that could not be decided (counter `lost_push_unresolved`, the reason in the item); the run continues. |
| `truncated` | Issue-search cap hit; remaining changes come with the next run. |

Inspect parked items via the command output, the [UI](#ui), the [API & MCP surfaces](#api--mcp) below, or the `sync_run` / `sync_run_item` and `worklog_sync_state` tables.

## Merging a shadow user into the real user

A shadow user holds the Jira account id of its author on its ticket-system row. When that person later gets a TimeTracker account and connects Jira, the id is not stored for them, because another row already holds it (#1130); the import keeps booking their worklogs to the shadow user. An administrator merges the two with the console command, which previews by default:

```bash
docker compose exec app php bin/console tt:merge-shadow-user <shadow username> <username>
docker compose exec app php bin/console tt:merge-shadow-user <shadow username> <username> --apply
```

The preview lists the Jira account ids that move and the number of entries. `--apply` then, in one transaction, moves each account id to the user's row on that ticket system (a user without a row there takes over the shadow user's row), assigns the shadow user's entries to the user (also where it is named as `logged by` or responsible, and in `worklog_create_attempts`), and removes the shadow user. The entries are reassigned in the database only: nothing is written to Jira. The owner is content of an entry, so their version moves on as on a save, and the pause and overlap marks of the user's days that received entries are recalculated. From the next run on, the import maps the person's worklogs to the user.

The command refuses, and changes nothing, when the source does not look like a shadow user the import created (it is active, has a password, a Jira token, no account id, a user type other than `USER`, an abbreviation, a TOTP secret, a passkey user handle or a Personio employee id, owns an entry not linked to a Jira worklog or not synced to the ticket system, or has contracts, teams, API tokens, lead roles, sync runs or Personio records), when the user holds another account id on that ticket system, when a third user holds the same account id, or when both users hold entries linked to the same Jira worklog.

## UI

The same engine is driven from the SolidJS UI:

- **Settings → Jira worklog sync** (self-service): the opt-in toggles above — *Sync my Jira worklogs* per connected ticket system, plus *Sync all worklogs I can access* for project owners.
- **Settings → Jira-Zeiten importieren** (self-service): any user imports their own Jira worklogs for a date range with an optional default activity — a dry-run **Preview** first, then **Execute**. Scoped to the signed-in user. A preview or import that finished with item errors shows a warning naming their count and the failed items; the preview still offers **Execute**, so one unreadable issue does not block the rest.
- **Administration → Worklog sync** (`/ui/admin/worklog-sync`, ROLE_ADMIN): trigger `verify` / `import` / `sync` runs (for a single named target on `sync`), browse the run history with per-run counters and items, and resolve parked conflicts side by side (keep local or keep remote).
- **Administration → Ticket systems**: set the per-ticket-system **default import activity** that auto-import uses.

## API & MCP

The engine is also exposed over the v2 REST API and as MCP tools (ADR-023 §6). PAT tokens ([ADR-021](adr/ADR-021-api-token-authentication.md)) need the `sync:read` / `sync:write` scopes; session-authenticated users bypass scopes but not the role/ownership checks. Runs execute inline — the response carries the finished run with its counters and noteworthy items.

### v2 REST endpoints

| Endpoint | Scope | Purpose |
|---|---|---|
| `POST /api/v2/worklog-sync/runs` | `sync:write` | Start a run. Body: `{"type": "verify"\|"import"\|"sync", "ticket_system_id": N, "from"?, "to"?, "users"?: [...], "default_activity_id"?, "dry_run"?}`. Date range defaults to the current month. `verify` compares only; `import` needs `default_activity_id`; `sync` syncs a **single target** — yourself by default, or the user named in `users[0]` (a PL/admin caller only, acting under their own token). Non-admins may `verify` themselves, `import` only their own username, and `sync` only themselves. Answers `201` with the run body. |
| `GET /api/v2/worklog-sync/runs/{id}` | `sync:read` | One run with status, counters, and per-worklog findings. Non-admins see only runs they triggered. |
| `GET /api/v2/worklog-sync/preferences` | `sync:read` | The caller's own opt-in flags per connected Jira ticket system: `{"preferences": [{"ticket_system_id": N, "ticket_system_name": "...", "sync_enabled": bool, "sync_all": bool}], "can_sync_all": bool}`. `can_sync_all` tells the UI whether to offer the PO sync-all toggle. |
| `PUT /api/v2/worklog-sync/preferences` | `sync:write` | Set the caller's **own** flags for one ticket system. Body: `{"ticket_system_id": N, "sync_enabled": bool, "sync_all"?: bool}`. `sync_all` is accepted only from a PL/admin caller (else `403`); self only. Answers the updated preference. |
| `GET /api/v2/worklog-sync/conflicts` | `sync:read` | Parked conflicts/orphans awaiting resolution: `{"conflicts": [...], "count": N}`. Non-admins see only their own entries; admins see all and may filter with `?user=<username>`. |
| `POST /api/v2/worklog-sync/conflicts/{id}/resolve` | `sync:write` | Body `{"winner": "local"\|"remote"}` — local force-pushes the entry to Jira (recreating the worklog for orphans), remote pulls the live Jira worklog (or, for orphans, accepts the deletion by removing the entry). For an agent walltime entry either winner only drops the parked state (`dropped_agent_state`). Owner or admin only; answers `{"resolved": true, "action": ..., "conflict_id": N}`, or `422` with the reason when the resolution could not be applied. |

### MCP tools

The same operations for agents, guarded by the same scopes and authorization matrix:

| Tool | Scope | Purpose |
|---|---|---|
| `sync_jira_worklogs(type, ticketSystemId, from?, to?, users?, defaultActivityId?, dryRun?)` | `sync:write` | Trigger a verify / import / sync run; returns the finished run. `sync` targets a single user — yourself by default, or `users[0]` (PL/admin only). |
| `get_sync_run(runId)` | `sync:read` | Inspect a run's status, counters and findings; each finding carries `day` (Y-m-d, or null for a finding about a whole issue). |
| `list_sync_conflicts(user?)` | `sync:read` | List parked conflicts/orphans (`user` filter is admin-only). |
| `resolve_sync_conflict(conflictId, winner)` | `sync:write` | Resolve one parked conflict; failures raise a tool error with the reason. |

### Examples

Opt yourself into the nightly sync for ticket system 1:

```bash
curl -s -X PUT https://timetracker.example.org/api/v2/worklog-sync/preferences \
  -H "Authorization: Bearer tt_pat_..." \
  -H "Content-Type: application/json" \
  -d '{"ticket_system_id": 1, "sync_enabled": true}'
```

Start a verify run for July (read-only comparison, nothing is written):

```bash
curl -s -X POST https://timetracker.example.org/api/v2/worklog-sync/runs \
  -H "Authorization: Bearer tt_pat_..." \
  -H "Content-Type: application/json" \
  -d '{"type": "verify", "ticket_system_id": 1, "from": "2026-07-01", "to": "2026-07-31"}'
```

List parked conflicts, then resolve one in favor of the Jira side:

```bash
curl -s https://timetracker.example.org/api/v2/worklog-sync/conflicts \
  -H "Authorization: Bearer tt_pat_..."

curl -s -X POST https://timetracker.example.org/api/v2/worklog-sync/conflicts/42/resolve \
  -H "Authorization: Bearer tt_pat_..." \
  -H "Content-Type: application/json" \
  -d '{"winner": "remote"}'
```

## Rollback / disable

The sync is dormant until someone opts in, so it changes nothing until activated. To stop it:

- **A single user** turns off *Sync my Jira worklogs* (and a PO turns off *Sync all worklogs I can access*) in Settings — the next cron run skips them.
- **Everything** stops when you remove the cron entry / timer; the last run leaves the data as-is.

This only affects the cron pull/reconcile; lease-checked pushes on the normal entry save path are independent of it.

## Troubleshooting

| Symptom | Cause |
|---|---|
| `Nothing to sync: no user opted in …` | Nobody enabled *Sync my Jira worklogs* and no PO enabled *Sync all worklogs I can access* for this ticket system. |
| A user's worklogs are not synced | They haven't opted in, and no sync-all PO can see them; or their Jira connection has no token / is disconnected. |
| Worklogs added in Jira show up as `remote_only` instead of entries | No `sync_default_activity_id` configured on the ticket system — or, with counter `lookalike_held`, the worklog was held back because an `error`/`truncated` item in the same run left an entry's own worklog unverified (`payload.entries` names it); it is imported by the first run without that gap. |
| Entries whose worklog was deleted in Jira are neither removed nor parked (counter `absence_lost_push`) | The entry has a worklog create whose answer may have been lost; the worklog it booked may be the entry's new worklog. A run after that create is decided removes or parks the entry as usual. |
| Entries whose worklog was deleted in Jira are neither removed nor parked (counter `absence_unverified`) | The run has an `error` or `truncated` item, so the deletion could not be verified; it clears on the first run without that gap. A per-worklog `error` (e.g. a worklog stored without a start) keeps that one entry unverified until the worklog is fixed in Jira — and keeps the whole run unverified while no local entry is linked to that worklog id, because it could then be a moved worklog. |
| A run against an internal mirror Jira reports known time as `remote_only` (or imports it twice) | The entries behind those worklogs belong to projects pointing at the external ticket system, so the run cannot match them — see [Internal Jira mirror](#internal-jira-mirror). Clear `sync_default_activity_id` on that ticket system and delete the duplicate entries. |
| An entry disappeared after its worklog was moved to another month in Jira | Fixed: the run now reads such a worklog from its own issue and pulls the new date. On a version before that fix the entry was deleted as if the worklog were gone — restore it from the `sync_run_item` payload of the run that reports `deleted_local`. |
| A PO's *Sync all* toggle is missing | The account lacks ROLE_PL / ROLE_ADMIN (`can_sync_all` is false). |
| `truncated` items keep appearing | More than 100 search pages (up to 50,000 matching issues) in the window — the next run picks up the remainder; shorten the window or the cadence. |
| A run fails with a token error | The responsible user's OAuth token expired — they re-authorize via the OAuth flow. |
| A run reports an `error` item `Jira: Entry N is not booked: an earlier worklog create on … may have reached Jira without an answer and is not resolved: …` or `worklog create of entry N may have reached Jira without an answer and is not resolved: …` | Jira may hold the entry's worklog from a create whose answer was lost, and TimeTracker could not tell which worklog it is (see the reason). Fix what the reason names in Jira — e.g. delete the duplicate of two marked worklogs, or reconnect Jira — then save the entry or run the sync again. A save checks a create left open for a reason in Jira (several, edited, linked elsewhere, unattributable, not visible, a refused update or delete) again once a minute has passed since it was last checked; a save within that minute gets the same answer without asking Jira. The reason `the issue's worklogs could not be read` also covers a list that ends before Jira's total, as when the issue holds worklogs the connected user may not see: the create stays open while the sender's or the author's connection, whichever decides it, cannot see them all. On Jira Server, `unattributable` also covers a marked worklog whose author name is neither the sender's TimeTracker username nor stored for another user. |
