# Worklog create outbox: states and transitions

A worklog create is recorded in `worklog_create_attempts` before it is sent (#1110, see [worklog-sync.md](worklog-sync.md)). This page lists how a row changes on each event, who holds its lease afterwards, and where a process may still change Jira or the entry's link for it.

## Invariant

**No process can decide a row while another process may still change Jira or the link for it.**

A process decides a row only after `claim()`, which succeeds only when the lease has run out (`lease_until` is NULL or in the past), whether a lease token is set or not: a cooling row has no token, but its running lease keeps it from being claimed. So every event after which a request may still reach Jira (a POST, PUT or DELETE whose answer was not read) or after which a link may still be stored, keeps `lease_until` at least `LEASE_SECONDS` (150 s) in the future. Jira requests of the create and of a decision time out after at most 60 s (10 s of it to connect), so the lease outlives them.

## States

| State | Columns | Meaning |
|---|---|---|
| none | no row | No create of the entry is open. |
| sending | `pending`, no answer, token of the creator, lease running | The create is in flight. |
| answered | `pending`, `answered_worklog_id` set, token of the creator, lease running | Jira answered with worklog W; the link is not stored yet. |
| cooling | `pending` or `unresolved`, no token, lease running | A request whose answer was not read may still land (a lost POST, PUT or DELETE). |
| deciding | any, token of a decider, lease running | A save, delete, push or sync run decides the row. |
| open | `pending` or `unresolved`, no token, lease NULL or run out | Waiting for the next decision; `reason` says why. |

"Lease running" means `lease_until` lies in the future. A lease that ran out in sending, answered or cooling makes the row open: its holder died, or its request has long timed out.

## Transitions

Events that need the lease token (the answer of a POST, PUT or DELETE, a stored link, a renew) can only happen to the process holding it. For every other state they cannot occur.

| Event | From | To | Lease after | Jira or link may still change? | Before this round |
|---|---|---|---|---|---|
| open (create about to be sent) | none | sending | creator, 150 s | yes: the POST | same |
| open | any other state | refused 409, nothing sent | unchanged | - | same |
| POST answered (2xx with an id) | sending | answered | creator, unchanged | yes: the link is stored next | **lease released** (finding 2) |
| POST lost: timeout, connection reset, 5xx, 408, an unreadable body, a 2xx without an id, any other exception | sending | cooling (`pending`) | nobody, 150 s from now | yes: the POST may still land | **lease NULL**, re-claimable at once (finding 1) |
| POST refused (4xx other than 408) | sending | none | - | no | same |
| link stored (the push's `storeLink()`, the batch push's flush) | answered | none (row deleted in the link's transaction) | - | no | same |
| link not stored: the entry was linked elsewhere; W deleted again | answered | none | - | no | same |
| link not stored, and the delete of W fails, or the process dies or its flush fails | answered | stays answered until the lease runs out, then open | creator until it runs out | no after the lease | lease released at the answer (finding 2) |
| claim | open | deciding | decider, 150 s | - | same |
| save of an `unresolved` row whose inputs (`decided_for`) did not change, its reason depending on Jira only (`several`, `edited`, `linked_elsewhere`, `unattributable`, `not_visible`, `put_refused`, `delete_refused`), last tried 60 s ago or longer | open | claim, then decided as any claim | decider, 150 s | - | **left to the sync**: the documented recovery (fix it in Jira, then save) got the same 409 until a sync run (round 4, finding 4) |
| the same save within 60 s of the last try, or with any other reason (`no_token` among them) | open | unchanged; the save is refused with the stored reason, Jira is not asked | unchanged | - | same |
| claim | sending, answered, cooling, deciding | unchanged; the decision reports `busy` | unchanged | yes | **cooling did not exist**: a lost POST was claimable (finding 1) |
| issue read 404 under the token of a sender who is the entry's author | deciding | none (taken as gone: a sender who cannot see the issue cannot book there either) | - | no | same (kept by decision; see Known limits) |
| issue read 404 under the token of a sender who is not the author, and the author's usable token also gets 404 | deciding | none (the issue is gone, its worklogs with it) | - | no | resolved on the sender's 404 alone (finding 5) |
| issue read 404 under the token of a sender who is not the author, and the author has no usable token, or the author's token sees the issue or fails | deciding | open, `unresolved`, `not_visible` | released | no | resolved (finding 5) |
| issue read 404 under the author's token | deciding | open, `unresolved`, `not_visible` | released | no | same |
| issue read fails otherwise (5xx, timeout, unreadable) | deciding | open, `pending`, `lookup_failed` | released | no (nothing was written) | same |
| issue lists fewer worklogs than its total (Jira's list ends before it; worklogs the token may not see may be counted) | deciding | open, `pending`, `lookup_failed` | released | no | **a shorter list counted as complete**: the create's worklog, if hidden, was missed, the row closed as "booked nothing" and the entry booked twice (round 6, finding 2; round 5 had failed every reader of the issue instead) |
| Jira Server, the sender has no stored Jira id, a marked worklog's author is not the sender's username and not stored for another user | deciding | open, `unresolved`, `unattributable` | released | no | **taken for someone else's**: the sender's own worklog under a Jira name that differs from the username was missed, and the entry booked twice (round 6, finding 1) |
| Jira Cloud, a worklog found by its marker (one the create's answer named needs no author check), the sender's account cannot be told: the author's token decides, `/myself` under the sender's token fails, or it names another account than the stored id | deciding | open, `unresolved`, `unattributable` | released | no | **taken for someone else's**: after a reconnect under another Atlassian account, the sender's worklog compared with the stale stored id looked like someone else's, and the entry booked twice (CodeRabbit on #1130) |
| 401 under the sender's token, author differs and is usable | deciding | deciding under the author's token | decider | - | same |
| 401 under the sender's token, no usable author | deciding | open, `no_token` | released | no | same |
| 401 under the token of the user whose push, save or run decides | deciding | open, state unchanged; the caller gets the 401 and asks for a reconnect | released | no | same |
| 401 under another user's token during a push or save | deciding | open, `no_token`; the push is refused with 409 | released | no | **the 401 failed the caller's run as their own authorization** (finding 4) |
| marked worklogs: one linked to the entry, one free of the sender's (in any order) | deciding | the free one is deleted, never taken over (it is a duplicate of the linked one); then none | - | no | **the first marked worklog linked to the entry ended the decision**: the row was deleted and the free duplicate stayed in Jira, the time booked twice (round 4, finding 1) |
| marked worklogs: one linked to the entry, several free of the sender's | deciding | open, `unresolved`, `several` | released | no | the row was deleted, the duplicates stayed (round 4, finding 1) |
| several, edited, linked elsewhere, unattributable | deciding | open, `unresolved` with that reason | released | no | same, except that our own PUT counted as an edit (finding 3) and an author that cannot be compared counted as not the sender's (finding 7) |
| PUT sent | deciding | deciding; the row records the fingerprint of the values sent (`own_write`) first | decider | yes: the PUT | not recorded (finding 3) |
| PUT ok, link and sync state stored | deciding | none (link, sync state and row deletion in one transaction) | - | no | **sync state changed in the unit of work only**, lost without a later flush (finding 8) |
| PUT ok, link not stored (linked elsewhere meanwhile, lease lost, or the entry's ticket or version changed meanwhile) | deciding | open, state unchanged, `busy`; the next decision sees W as our own write by `own_write` | released | no | **W then counted as edited in Jira for ever** (finding 3) |
| PUT refused (4xx other than 408) | deciding | open, `unresolved`, `put_refused` | released | no | same |
| PUT lost (timeout, 5xx, 408, an unreadable body, or an answer that does not name the worklog) | deciding | cooling, `pending`, `put_failed` | nobody, 150 s from now | yes: the PUT may still land | **`unresolved`, `put_refused`, lease released** (finding 3) |
| DELETE ok, or 404 (gone already) | deciding | none | - | no | same |
| DELETE ok, but a save moved the entry back to the row's issue meanwhile (it names the issue with a version other than the one the decision read) | deciding | open, state unchanged, `busy`; the next decision finds no worklog and closes the row, and the next push books the entry on the issue | released | no | **the row was closed as decided**, and the save that moved the entry back had been refused with 409 while the row was busy (CodeRabbit on #1130) |
| a run's push took W over or deleted it for a create (worklog decided on its ticket system) | - | the run leaves W of that ticket system out of its import; the next run reads it anew and forgets the decision | - | - | **keyed by the worklog id alone and never forgotten**: a worklog with the same id on another Jira (an internal mirror) was left out of that system's import (round 4, finding 2) |
| DELETE refused (4xx other than 404, 408) | deciding | open, `unresolved`, `delete_refused` | released | no | same |
| DELETE lost (timeout, 5xx, 408, an unreadable body) | deciding | cooling, `pending`, `delete_failed` | nobody, 150 s from now | yes: the DELETE may still land | **`unresolved`, `delete_refused`, lease released** (finding 3) |
| database exception or any other exception before a PUT or DELETE was sent | deciding | open, state unchanged | released | no | same |
| database exception or any other exception while a PUT or DELETE is unanswered | deciding | cooling, state unchanged | nobody, 150 s from now | yes | **lease released** (found with finding 3) |
| the release after an exception fails too (the database is gone) | deciding | stays deciding until the claim's lease runs out, then open | decider until it runs out | no after the lease | the second exception replaced the first (found with finding 6) |
| exception in the cron's pass while deciding a row | - | the row stays as above and is reported `lookup_failed`; the pass goes on with the next row and the user runs follow | - | - | **the cron's whole pass, and the user runs after it, aborted on anything but a Jira or JSON error** (finding 6) |
| 429 in the cron's pass | - | the rows decided so far are reported; the pass ends, the user runs follow | - | - | the rows decided so far went unreported |
| "local wins" on a parked conflict (`ConflictResolutionService`): each open row of the entry is first decided afresh, reading the issue's worklogs whole, as any claim (it may take the worklog over or delete it) | open, left open by that decision and not leased | held: claimed and set aside (`setAside()`: `openFor()` leaves it out, `open()` books the entry beside it) while the forced push runs | the holder, 150 s | yes: the forced push | **refused with 409 while any row was open**, also when the entry was linked to a worklog that exists (CodeRabbit on #1130; decided by the maintainer) |
| the forced push wrote, and the sync base is refreshed | held | none (each held row `resolve()`d); the answer names why each was open | - | yes: the entry's new worklog; a worklog of the closed create stays in Jira (see Known limits) | the row was closed before the push, and a failed push lost it and its warning (own review on #1130) |
| the forced push fails (an exception, the entry linked elsewhere meanwhile, nothing to push, the base not refreshed) | held | open again, state and reason unchanged (`release()`) | released | as the push left it | as above |
| "local wins" | sending, answered, cooling, deciding, or left `busy` by the fresh decision; also when another row of the entry is | unchanged; "local wins" is refused (422, translated: try again in a few minutes), and the rows it held so far are released | unchanged | yes | a row before the busy one was closed already (own review on #1130) |

## Lock order

Every transaction that locks rows of both `entries` and `worklog_create_attempts` locks the entry first (round 4, finding 3: `linkAndResolve()` locked the outbox row first, while `open()` and `storeLink()` lock the entry first, so two of them could wait for each other). Statements on these tables in the outbox code, in the order they run:

| Where | Statements, in order | Transaction |
|---|---|---|
| `WorklogCreateAttempts::open()` | `SELECT … FROM entries … FOR UPDATE`; `SELECT` of an open row (no lock); `INSERT INTO worklog_create_attempts` | one |
| `WorklogWriteService::storeLink()` | `UPDATE entries SET worklog_id …`; `DELETE FROM worklog_create_attempts` (`deleteAnswered()`) | one |
| `WorklogCreateAttempts::linkAndResolve()` | `SELECT … FROM entries … FOR UPDATE`; `SELECT … FROM worklog_create_attempts … FOR UPDATE`; `UPDATE entries`; `UPDATE` or `DELETE` of `worklog_sync_state` (the take-over's rebase); `DELETE FROM worklog_create_attempts` | one |
| `WorklogCreateAttempts::resolveUnlessEntryReturned()` (after a decision's DELETE) | `SELECT … FROM entries … FOR UPDATE`; `DELETE FROM worklog_create_attempts` | one |
| `SyncWorklogsService::deleteLocalEntry()` (through `EntryVersionGuard`) | `SELECT … FROM entries … FOR UPDATE`; `SELECT … FROM worklog_create_attempts … LOCK IN SHARE MODE` (`hasOpenLocked()`); the flush: `DELETE` of `worklog_sync_state` and `entries` | one |
| `WorklogCreateAttempts::forgetLinked()` | `SELECT worklog_id FROM entries` (no lock); `DELETE FROM worklog_create_attempts` | none (each statement on its own) |
| `WorklogWriteService`, `holdsLinkResolvingItsCreate()` | `SELECT … FROM entries` (no lock); `DELETE FROM worklog_create_attempts` | none |
| `answered()`, `answerLost()`, `deleteAnswered()`, `claim()`, `renew()`, `resolve()`, `recordOwnWrite()`, `holdAfterUnknownWrite()`, `release()` | one `UPDATE` or `DELETE` of one outbox row | none |

`WorklogCreateAttemptsDeadlockTest` runs `linkAndResolve()` against MariaDB while another process holds the entry and then deletes the outbox row, as `storeLink()` does: in this order the two wait for each other in turn and both finish; with the outbox row locked first, MariaDB ends one of them with 1213 (deadlock).

The ORM's flush writes `entries` (and `worklog_sync_state`) but no outbox row. `worklog_sync_state` is written after `entries` wherever both are written.

## Time limits of a save

The answer of a save waits for the ticket system, but not without end: PHP ends a request after 30 s (`max_execution_time`; the thread-safe PHP of the image counts the time it waits, too), and nginx gives up on an answer after 60 s. The page would then show an error although the entry is stored. So all Jira requests of a save together get 20 s, counted from its start, and each one at most 10 s (`JiraRequestDeadline`; `tests/Docker/SaveTimeLimitTest.php` compares it with `docker/php/production.ini` and `docker/nginx/default.conf`). They end 25 s after the begin of the web request in any case: a second request of the same login waits for the session until the first one is answered, and PHP counts that time. A save that has waited longer stores the entry, asks Jira nothing and names the worklog as not booked. They share the time whichever client sends them: the remap, the booking, the clean-up on the other ticket system, the decision about a lost create, the token refresh of Jira Cloud, and the other entries that the save sends. With less than 3 s left no request is sent, and a create opens no row. A proxy in front of the installation needs a read timeout of 30 s or more. Any other web request that waits for Jira can use the same deadline: its action starts it with a number of seconds, and its clients call `boundRequests()`. A console command and a sync run start none and keep the plain limits.

A deletion of an entry has no such total: its requests are limited as a create is, 10 s to connect and 60 s in all, because the worklog of a deleted entry is not asked for again. When PHP ends the deletion after 30 s, the entry stays and can be deleted again.

After the first request without an answer the push stops, the entry stays saved, and the answer names the worklog (`worklogNotBooked`, reason `failed`). A save that parks the entry names it too (reason `parked`). The other requests of a sync run keep no limit, as a search or a page of worklogs may take long; its remap of an entry waiting for its internal ticket has the 10 s and 60 s.

A request that TimeTracker gave up can still reach Jira. None of them books time twice, except after a change of ticket and time in one save (the DELETE):

| Request given up | When Jira carries it out later | What the next save does |
|---|---|---|
| Any read (the issue, a worklog, `worklog/list`, `myself`, the search for a mirror issue) | nothing changes | starts afresh |
| The read of a worklog after its write: always after a create, whose answer can differ from what Jira stores, and after an update only when the answer does not say when the worklog started and changed | nothing changes | no base is stored, and one from before the write is dropped, so the worklog is written again and not taken for one edited in Jira |
| POST of the worklog | the worklog exists | the outbox: the row stays leased for 150 s, then a decision finds the worklog. |
| PUT of the entry's worklog | the worklog has the values of that save | finds `updated` other than its base, parks the entry as a conflict, as for any edit in Jira, and says so (`parked`); an entry without a base is written again |
| DELETE of the worklog on the ticket before | the worklog is gone; a new one is booked only after an answered DELETE, and has another id | the row still names the worklog. If it is still there with the start and the duration of the entry, it is moved to the entry's ticket (#941). If not, the entry is parked as orphaned, and the save says so (`parked`). That includes a save that changed the ticket and the time: the old worklog stays on the ticket before, a corrected ticket books a second one, and the first has to be deleted in Jira by hand. While the lookup by id (`worklog/list`) fails, nothing is parked, and the save answers `failed` |
| POST of a mirror issue | the issue exists in the internal Jira | finds the issue by its summary. If the search does not list it yet, a second mirror issue is created, and the oldest one is used from then on; the entry has one worklog |

The limits do not weaken the lease either: a save only shortens a request. The requests between `open()` and the stored link are the POST, and the DELETE of a worklog booked for an entry linked elsewhere meanwhile: 60 s each, inside the 150 s of the lease.

## What a run reports

A row left open is an `error` item of the run of the user whose entry it is, and counts in `errors`. So is a row the run found cooling, with the reason `busy`: the entry cannot be booked while it is, and the next run decides it. A row another request works on right now (sending, answered or deciding: its lease is held under a token) is no error of the run (#1144): the entry is left to that request, and to the next run, which reports a row it leaves open or books an entry it leaves unbooked. The run's push of such an entry books nothing and counts in `push_in_flight`, as does a push refused because another request linked the entry, or opened a create of it that is still in flight, after the push decided its open creates. Whether another request works on the row is read when the run handles the refusal: a row whose lease has run out by then, or that waits out a lost answer, is an error of the run (#1154). A run's booking of a remapped entry in the internal Jira is treated the same way, and decides the entry's open creates like any push of a run, also where a save would leave them as they are. A push refused for several open creates of the entry names one that is open for another reason first, then one nobody works on (one waiting out a lost answer, or whose lease ran out), and one another request works on last, so the run still reports a create that needs a person or that nobody works on. A row the run's own push was refused for is reported once, with that refusal.

## Known limits

- A 404 under the token of a sender who is also the entry's author (the common case) has no second token to confirm it and is taken for the issue being gone (decided for #1110). The accepted risk: if that user only lost access, and regains it while the issue still holds the first worklog, a later save of the entry books it again, and Jira holds the time twice.
- A PUT that never reached Jira and a PUT that landed look the same to `own_write` only when the worklog already held those values; both are then taken over, which is what the PUT would have done.
- `own_write` compares comment, start instant and duration. An edit in Jira that sets exactly the values TimeTracker sent is taken for TimeTracker's own update.
- A process that stops for longer than the lease after `open()` committed and before its POST left (paused or swapped out; only the local payload is built in that gap) is not covered: a decision may read the issue, find no worklog and close the row, and the late POST then books the entry a second time. Closing it would need Jira to recognise a create that arrives twice; the POST TimeTracker sends carries nothing that would let it.
- A takeover whose first PUT lost its answer and whose second PUT, sent with changed entry values, Jira refuses leaves the row `unresolved`, `edited` instead of `put_refused`: the worklog holds the first values, `own_write` the second. Nothing is booked twice; the row takes the recovery documented for `edited`.
- "Local wins" on a parked conflict closes every open create row of the entry that a fresh decision leaves open and no lease holds, once the forced push has written, and books the entry (decided by the maintainer on #1130). If Jira holds a worklog of such a create that the decision could not tell as the create's (an author that cannot be told, a worklog the token cannot see or list, an issue whose worklogs cannot be read), the entry is then booked twice; the maintainer accepted this risk. The answer names why each row was open and asks to delete that worklog in Jira. It is also the way out for a row that no decision closes, such as one left `lookup_failed` because Jira counts more worklogs than it lists. A row whose lease runs (a create, PUT or DELETE in flight, or a decider) still refuses "local wins"; the conflict list shows the refusal in the user's language (422) and asks to try again in a few minutes, and a row of the entry opened by another request during the resolution, or a create of another request that linked the entry meanwhile, refuses it the same way, and the entry is read back so the refused push writes no link over the one the other request stored (#1142); trying again holds such a row, or pushes to that link, once its request is done.
- A decision whose lease ran out during its DELETE, and whose row another decider claimed meanwhile, reports the create as decided although the row stays open under the other decider (`resolveUnlessEntryReturned()` does not tell a row deleted from a row it no longer owns). Accepted: nothing is booked twice or lost; the entry cannot be booked until the other decider has decided the row (CodeRabbit on #1130).
- On Cloud, a `/myself` read answered with 429 leaves the create `unresolved`, `unattributable`, and the cron's pass goes on with the next create instead of ending as on other 429s. Accepted: the next save (after a minute) or sync run decides it again (CodeRabbit on #1130).
- When the cron's pass fails before it decides anything (reading the open rows fails), its user runs report no create as left open and do not decide their own; only `lost_push_open` counts them. Accepted: the error is logged, and the next run decides the rows (CodeRabbit on #1130).
- A project whose internal Jira has no internal project key does not mirror into it, but the lookup of linked entries on that Jira (`findByWorklogIdsBookedOn()`) still counts an entry linked to the same worklog id on the project's own Jira. A lost create whose worklog id collides that way stays `unresolved`, `linked_elsewhere`. Accepted: it fails closed, nothing is booked twice, and a person resolves it (CodeRabbit on #1130).
- A sync run relinks an entry to a lookalike worklog after its unlocked check for an open create; a forced push that opens a create between that check and the relink is decided after the relink, as if it had started after the run. Accepted: the outcome is the one of that serial order (CodeRabbit on #1130).
- The cooling lease assumes Jira requests end within 60 s. A request held longer than the client's timeout (by a proxy, say) is not covered; production timings were not measured.
