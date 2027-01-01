# ADR-031: One Booking Rule for the Human Share of Agent Work

**Status:** Accepted — 2026-12-30
**Relates to:** [ADR-025](ADR-025-agent-vs-human-time.md) (this record changes its §3 while the rule is on, and its pair link), [ADR-023](ADR-023-jira-worklog-bidirectional-sync.md) (worklog sync), [ADR-024](ADR-024-personio-attendance-absence-sync.md) (attendance)

## Context

An agent books its own running time and an estimate of the time that its person spent (ADR-025). Each agent makes that estimate alone. Two agents give two different answers for the same work, and no agent sees what another one booked. Many short bookings also add up: ten bookings on one ticket within an hour, each with a minimum of five minutes, become 50 minutes.

ADR-025 refused a flat share as a number that an *agent* invents. A flat share that the *operator* sets is something else: a commercial rule, the same for everybody, written down and visible. The server is the only place that sees every booking, so the server applies it.

## Decision

**1. Four settings for the whole installation.** The default keeps today's behaviour. A value outside its range refuses each agent booking with a message that names the variable.

| Variable | Default | Meaning |
|---|---|---|
| `AGENT_BOOKING_RULE` | `off` | `on`: the server calculates the human minutes and joins bookings |
| `AGENT_BOOKING_PERCENT` | `10` | Human share of the agent time |
| `AGENT_BOOKING_MINIMUM` | `5` | Smallest human entry, in minutes |
| `AGENT_BOOKING_WINDOW` | `60` | Length of a window in minutes, counted from midnight |

**2. The unit is person, customer, project, ticket and window.** A booking belongs to the window in which its agent time starts, so `start` is required while the rule is on. The window of a unit is that of its first agent entry, because a human entry that would pass midnight starts earlier than its agent did. A session over several windows is not divided. Nothing limits the sum of several tickets in one window.

Amendment (2027-01-01): `end` can take the place of `start`. The server then calculates the start as the end minus the agent minutes, and refuses a start before 00:00. The end is the local time of the person and comes from the caller, because the clock of the server can run in another time zone.


**3. One human entry, several agent entries.** Each call of `log_time` keeps its own agent entry with its time, text and activity: these are facts. All agent entries of a unit point to one human entry. Its minutes are the larger of the minimum and the percentage of the agent minutes that point to *it*, rounded down. It starts with the earliest of them, and takes the activity with the most agent minutes. The touchpoints are added up on the human entry only; no agent entry keeps its own, so they do not shrink when an agent entry is deleted or leaves the unit. They move only with the last agent entry of a human entry. The human entry keeps pointing to its first agent entry, as in a pair today; every agent entry points to the human one. So the unique index on `paired_entry_id` becomes a plain one, and a pair looks the same as before.

**4. The rule changes only what the rule wrote.** The human entry stores the content version that the rule wrote last. `EntryVersionListener` counts the version up for every other writer already: web UI, API, a pull from the ticket system, a changed ticket. When the two numbers differ, somebody else changed the entry, and the rule never touches it again. The mark `estimated` is not enough for this, because a pull leaves it set. The rule also leaves an entry alone when its day is before yesterday, or when its worklog is parked (`conflict`, `orphaned`), or when one of its other agent entries is on another ticket. TimeTracker stores no state "billed" or "locked", so the age is the only safeguard for these.

**5. Text.** The human entry joins its text with the new one, each only once. Above 255 characters both are shortened at a word, and the answer asks the agent to write one text. `update_entry` accepts a new text for such an entry and keeps it with the rule. The agent entries keep the full texts.

**6. What an agent sees while the rule is on.** `humanMinutes` is optional, and a sent value is ignored; the answer says so. The answer of `log_time` names the result, for example "joined with entry 12, human share 5 minutes, rule: 10 percent, at least 5 minutes, per ticket and 60 minutes". The instructions of the MCP server hold the same values. A token cannot change `source`, `estimated`, day or times of an entry that belongs to a unit; the web UI can. A plain human booking by token, without agent time, stays outside the rule.

## Data flow of one booking

1. `log_time` takes a named database lock for the person first, then opens a transaction in READ COMMITTED, and releases the lock after the commit or the rollback. A second booking of the same person waits here for up to 10 seconds; after that nothing is booked and the answer says so. Every other write that recalculates a unit takes the same lock first. It is no lock on the row of the person: an insert that names the person locks that row through the foreign key, so every other write for the person would wait too.
2. It writes the agent entry.
3. It reads the human entry of the unit fresh from the database. For a mirrored ticket it compares the original key.
4. It creates that entry, or gives it the new minutes and text, and stores the version. An entry that would pass midnight moves back to end at 23:59. When another writer was faster, the version check refuses the write, and the whole step runs again.
5. After the commit it sends the one worklog. Agent entries never become worklogs. Only one request at a time sends a given entry, under a lock outside the transaction. It reads the entry again after each send and repeats until the stored version is the one that it sent. An entry that is gone ends this. Without this step two requests park a false conflict, or the worklog keeps old values.

## Cases

| Case | Result |
|---|---|
| Same ticket again in the window | Joined: same entry, same worklog |
| Another ticket in the window | Its own entry; no other entry changes |
| No ticket | "No ticket" counts as one ticket: bookings of the same customer and project in the window are joined |
| Two bookings at the same moment | The lock orders them; one entry with both, one worklog |
| Somebody changed the human entry, here or in the ticket system | It stays. The next booking starts a second one, with its own agent minutes and at least the minimum |
| Somebody changed or deleted an agent entry | The share is calculated again. With the last agent entry the human entry goes too, if the rule still owns it |
| An agent entry moves to another unit, and the ticket system keeps the worklog of the human entry that has none left | That human entry stays with its worklog, so that a person can delete both |
| A token gives an entry of a unit another source, which it can only while the rule is off | The entry leaves the unit; nothing is calculated again |
| The human entry is deleted | All its agent entries go, as with a pair today |
| A sync removes the human entry, because its worklog was deleted | The agent entries stay without a link and count for no later booking |
| The ticket, project or customer of the human entry changes here | Its agent entries move with it; it is not joined with an entry that the new ticket already has. A change pulled from the ticket system moves only the human entry |
| Booking for a day before yesterday | An old entry stays; a new one starts, and the answer says why |
| The ticket system refuses the worklog | The entry is saved, and the known message to reconnect or the next sync run follows |
| The rule is switched off again | Entries stay as they are, and deletion follows the links that exist |
| An agent entry got another ticket while the rule was off | With the rule on again, the human entry stays as it is and no booking joins it. The next change of that agent entry takes it out of the unit |

## Command for one day

`tt:recalculate-agent-bookings --user=<name> --date=<day>` lists each unit with its old human entries (id, times, minutes, text, worklog) and the new one. It changes nothing without `--apply`. With it, the oldest entry of a unit stays and takes the agent entries of the others. For each of the others it deletes the worklog first, and the entry only after the ticket system confirmed that; a refusal keeps both and is listed. It asks for a file for the old values and writes them before the first change. For entries from before this rule, version 1 together with `estimated` counts as unchanged. It skips changed entries and parked worklogs, but not old days, because a person chose the day. A second run finds nothing to do, or names what the first one left.

## Consequences

- One hour can hold more than 60 human minutes. Balance and evaluations count them all.
- Attendance stays the union of the human entries, as today. The rule adds no hours to it by itself, but tickets that start at different minutes count one after the other, and a large share can end after the agent did. The human share is an agreed value now and no measured time. So before an installation switches the attendance export on, it has to decide whether estimated entries belong into it. This record does not change the export.
- An evaluation by activity counts the human minutes of a unit under one activity.
- The share no longer follows from the touchpoints. They stay as information.
- The database no longer guarantees pairs. Deletion, the grouped worklog and the texts of the tools have to handle several agent entries, also while the rule is off.

## Alternatives considered

- **Join the agent entries too.** Rejected: their texts rarely fit into 255 characters, and the sum of parallel sessions can be longer than the window or the day.
- **Divide a session over its windows.** Rejected: every hour of a long session gets its own minimum, so there are as many bookings as before.
- **One minimum for all tickets of a window.** Rejected: each new booking would change the entries of other tickets.
- **Leave the rule to the instructions of each agent.** Rejected: agents that run at the same time do not see each other.
