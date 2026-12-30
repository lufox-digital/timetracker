# User Guide

TimeTracker is a web application for logging work time against customers,
projects and activities, with optional Jira worklog synchronization. This
guide covers everything you see and do in the app as an end user. For a short
feature list see [features.md](features.md); for quick answers see the
[FAQ](FAQ.md).

The UI is fully available in **English and German** — switch under
[Settings](#settings).

## Contents

- [Signing in](#signing-in)
- [The application at a glance](#the-application-at-a-glance)
- [User roles](#user-roles)
- [Worklog — tracking your time](#worklog--tracking-your-time)
- [Bulk entry (vacation, sickness, …)](#bulk-entry-vacation-sickness-)
- [Overview — monthly calendar and balance](#overview--monthly-calendar-and-balance)
- [Evaluation — charts and analysis](#evaluation--charts-and-analysis)
- [Billing — monthly statement (XLSX)](#billing--monthly-statement-xlsx)
- [Administration](#administration)
- [Settings](#settings)
- [Theme, density and layout](#theme-density-and-layout)
- [Keyboard shortcuts](#keyboard-shortcuts)
- [Command palette](#command-palette)
- [Jira integration](#jira-integration)
- [Help](#help)

## Signing in

![Login page with username, password and a "Stay signed in" checkbox](images/login.png)

Sign in with your **organization (LDAP / Active Directory) username and
password**. There is no separate registration: if your instance has automatic
user creation enabled, your TimeTracker account is created on your first
successful login; otherwise an administrator must create it first.

- **Stay signed in** keeps you logged in for 30 days on that browser.
- Deactivated accounts are refused at login — contact an administrator if you
  believe yours was deactivated by mistake.
- After a failed attempt your username stays pre-filled; only the password
  needs re-typing.

**Session expiry:** if your session expires while the app is open, the page
dims and an in-place *"Session expired"* dialog asks you to sign in again.
Your unsaved work on the page is kept — after re-login the app simply
continues where you were.

**Logging out:** use the logout icon at the far right of the header (or in the
mobile menu).

## The application at a glance

The navigation (top bar by default, switchable to a sidebar in
[Settings](#settings)) contains:

| Item | Who sees it | What it is |
|---|---|---|
| **Worklog** | everyone | The time-entry grid — your day-to-day workspace |
| **Overview** | everyone | Monthly calendar with worked vs. contract time |
| **Evaluation** | everyone | Filterable effort charts and entry lists |
| **Billing** | PL, ADMIN | Monthly-statement XLSX export |
| **Administration** | PL, ADMIN | Customers, projects, users, teams, … |
| ⚙ Settings | everyone | Your personal settings — a full page with five sections |
| ? Help | everyone | Opens as a dialog over the current page |

The header also shows three **working-time badges** — *Today*, *Week*,
*Month* — comparing your booked time against your contract target. They update
automatically after every save, edit or delete, and clicking one jumps to the
Overview pre-scoped to that period.

## User roles

Every account has a *user type* (set by an administrator under Administration
→ Users):

| Type | Description | Access |
|---|---|---|
| **USER** / **DEV** | Regular user / developer | Worklog, Overview, Evaluation, bulk entry, own CSV export, Settings |
| **PL** | Project lead | Everything above **plus** Billing and Administration |
| **ADMIN** | Administrator | Everything above **plus** Billing and Administration |

> Note: PL currently carries full administrative rights (a compatibility
> carry-over from TimeTracker v4), so PL and ADMIN unlock the same pages
> (see [`src/Enum/UserType.php`](../src/Enum/UserType.php)).

Regardless of role, worklog entries are personal: you can only create, edit
and delete **your own** entries.

## Worklog — tracking your time

![Worklog grid with color-coded rows, per-row action icons and the toolbar](images/tracking.png)

The Worklog is a spreadsheet-like grid. Each row is one block of time with
**date, start, end, ticket, customer, project, activity** and **description**.

It offers two presentations of the same rows, switched from the toolbar:

- **Grouped** (the default) — rows sit in cards. Ordered by time a card is a
  **day**; ordered by customer a card is a **customer and project**. Inside a
  card, rows that share the same context form a **block** whose shared values
  are printed once, on the block's first row, and the block closes with an
  accent line. Several fields share a cell: customer · project · activity in
  one, `09:00–10:30` in one, the description with its ticket beneath it, and the
  duration with a bar beside the figure. The bar is scaled against the longest
  entry on screen, with one hour as its floor.
- **Flat** — one row per entry with every column, as before.

Your choice of presentation, of order and of day range is remembered in this
browser.

### Adding and editing entries

![Editing a cell inline — the project cell opens a type-to-search dropdown](images/entry-edit.png)

- **Add** an entry with the **+** button or <kbd>Alt</kbd>+<kbd>A</kbd>.
- **Edit** any cell in place: double-click it, or focus it with the arrow keys
  and press <kbd>Enter</kbd> / <kbd>F2</kbd> — or simply start typing.
  Dropdown cells (customer, project, activity) offer type-to-search.
- **Times can be typed tersely**: `930` becomes `09:30`, `9` becomes `09:00`;
  `9.30`, `9h30`, `9:30am` and similar forms work too.
- A row **saves automatically** once its date, times, customer, project and
  activity are valid. While a row has unsaved edits, a **disk icon** appears
  to force-save it and a **reset icon** discards the changes (a never-saved
  new row is removed).
- **Reloading or closing the tab** while a row has unsaved edits or is
  being saved, or while an open cell holds typed text, makes the browser ask
  first whether to leave the page. **Going to another page** of
  TimeTracker saves the row; an edit made while a save of the row was still
  running is sent once that save is done, and until then a reload asks first
  too. If a save fails, the next page shows which
  entry was not saved and why, until you dismiss the message. A new row that
  still lacks required fields is not sent; the message lists what is missing.
- **Delete** a row with its trash icon — a confirmation dialog guards against
  accidents.

### Smart assistance while typing

- **Ticket → project → customer:** type a ticket number (e.g. `WEB-142`) and
  the matching project and its customer are filled in automatically, based on
  the ticket prefixes configured on each project. A global project found this
  way keeps the customer you chose, as it does when you pick it.
- **Customer ↔ project consistency:** changing the customer clears a project
  that doesn't belong to it; picking a project sets its customer. A global
  project is listed under every customer and keeps the customer you chose; it
  stays when you change or clear the customer, and it sets its own customer
  only when you pick it while none is chosen. The server refuses an entry or a
  preset whose project belongs to another customer; a global project fits
  every customer. A stored entry or preset that keeps its customer and project
  still saves, but a [bulk entry](#bulk-entry-vacation-sickness-) from a preset
  whose project belongs to another customer is refused.
- **Suggested times:** with *Suggest time* enabled (Settings), a new entry's
  start continues from your last end time of the day (the first entry of a day
  starts at the current time), and its end pre-fills to the current time — but
  no earlier than start + your *minimum entry duration*. A time taken from the
  clock is rounded to the nearest 5 minutes: 11:19 and 11:22 become 11:20,
  11:23 becomes 11:25. 23:58 and 23:59 round down to 23:55.
- Inactive customers/projects are hidden from the pickers; existing entries
  keep their values.

### Row actions

Each row has action icons (also reachable with <kbd>Tab</kbd> inside the row):

| Action | Shortcut | Effect |
|---|---|---|
| **Continue** | <kbd>Alt</kbd>+<kbd>C</kbd> | Start a new entry with the same customer, project, activity and ticket |
| **Prolong** | <kbd>Alt</kbd>+<kbd>P</kbd> | Set the **latest** entry's end time to now, rounded to the nearest 5 minutes (the exact minute when the rounded time is not after the entry's start) |
| **Info** | <kbd>Alt</kbd>+<kbd>I</kbd> | Show booked-time totals for this entry's customer, project, activity and ticket (own vs. total, plus the project estimate) |
| **Delete** | — | Remove the entry (with confirmation) |

### Time of AI agents

An AI agent can book for you through the MCP server. It writes two kinds of
entries: the time the **agent** was running, and **your share** of the work.
Only your share counts as your working time, and only your share becomes a Jira
worklog.

- **Grouped view:** your share and the agent time are one row. The agent time
  has a hatched bar of its own. When several agent sessions belong to your
  entry, the row shows their sum, and **2 agent sessions** opens the list with
  the time and text of each one. Sum and list hold the sessions of the days
  that the worklog shows.
- **Flat view:** every entry has its own row, marked *Agent* or *estimated*.
- ***estimated*** says that nobody has checked your share yet. Saving the entry
  here removes the mark.
- **Booking rule:** an administrator can let the server calculate your share
  ([booking rule](configuration.md#booking-rule-for-agent-work)). Once you
  change such an entry, the server leaves it alone, and later sessions on the
  same ticket get an entry of their own.
- **Delete:** your entry takes its agent sessions along. When you delete one of
  several sessions, your entry stays, and the server calculates your share
  again. It does not when you changed your entry, when the day is before
  yesterday, when the Jira worklog of your entry waits for a decision, or when
  the other sessions are not all on the ticket of your entry.

### Row colors

Rows are color-coded by how they relate to the entry above them (the legend is
also on the in-app Help page):

- **Day break** — the first entry of a day; marks the start of a new working day.
- **Break** — starts after the previous entry ended, so there is an unbooked gap.
- **Time overlap** — starts before the previous entry ended; the two ranges overlap.

In the grouped view these lines stop at the customer/project column, so a cue
never cuts a block in two, and the accent line means something else there: it
closes a **block**, because a day break cannot happen inside a day card. Ordered
by customer the cues are left out altogether — they are statements about what
happened immediately before, and in that order the row above is no longer the
minute before.

### Toolbar

- **Bulk entry** — see [below](#bulk-entry-vacation-sickness-).
- **Refresh** (<kbd>Alt</kbd>+<kbd>R</kbd>) reloads the entries and the header
  working-time badges.
- **Export CSV** (<kbd>Alt</kbd>+<kbd>X</kbd> or the download icon) downloads
  your entries for the currently shown day range as a CSV file.
- **Range** is one field: type any number of days up to 366, or press the field
  to pick a preset (1, 3, 7 or 35 days). Your choice is remembered on this
  device.
- **View** switches between the grouped and the flat presentation.
- **Order** (grouped view only) switches between **time** — newest first, cards
  are days — and **customer · project**, where cards are customers and projects
  and a day's work on one thing stands together however scattered it was.

In the sidebar layout these controls move into the sidebar; on the collapsed
rail they are icons with their labels hidden.

Ticket numbers in the grid link directly to the ticket in the configured
ticket system.

## Bulk entry (vacation, sickness, …)

![Bulk entry dialog with preset, date range, contract-time checkbox and skip options](images/bulk-entry.png)

**Bulk entry** (button in the Worklog toolbar, available to every user)
creates one entry per day over a date range from a **preset** — presets such
as "Vacation" or "Sick leave" bundle a customer, project, activity and
description and are maintained by administrators.

1. Choose a preset and the start/end date.
2. Either keep **Use time from contract** (each day gets your contractual
   hours for that weekday) or disable it and enter explicit start/end times.
3. **Skip weekends** and **Skip holidays** exclude those days (both on by
   default). Holidays are the days maintained under Administration → Holidays,
   the same ones the calendar shows. For a year without any, the result says
   that none was skipped.
4. **Create entries** writes the whole range at once.

A preset whose project belongs to another customer creates no entries; the
server answers with a message naming both. A global project fits every
customer.

## Overview — monthly calendar and balance

![Overview calendar for a month with per-day worked time, deltas and a summary panel with a progress ring](images/month.png)

The Overview shows a monthly calendar (Monday–Sunday weeks with ISO week
numbers). Each past working day shows the time you worked, the difference to
your contract target for that weekday, and a small progress bar. Weekends and
public holidays count as non-working days; holidays are labelled by name.

The **summary panel** shows for the current scope:

- **Expected** time (with the number of working days),
- **Worked** time,
- **Expected / balance until today** and the projected **balance until end of
  month**, plus a progress ring of worked vs. expected-until-today.

Navigate with the **month chips** and year arrows; **Today** returns to the
current month. Click the **year** button to aggregate all twelve months.
Click **individual days** (or a week's number for the whole week) to build a
custom selection — the summary then covers exactly those days. The selection
and scope are part of the URL, so views can be bookmarked and shared, and the
header's Today/Week/Month badges deep-link here pre-scoped.

The expected times come from your **work contract** (hours per weekday,
maintained by an administrator under Administration → Contracts). Without a
valid contract the expected time is 0 — ask an administrator to add one if
your targets look wrong.

## Evaluation — charts and analysis

![Evaluation page with quick date-range presets and filter fields](images/evaluation.png)

The Evaluation page analyses booked time. PL and ADMIN users see the entries of
everybody, all other users see their own. The filter bar offers:

- **Quick date ranges** (Today, Yesterday, This/Last week, This/Last month,
  This/Last year, Last 7/30 days, Last 12 months) plus free **From/To** dates,
- **Customer, Project, User, Activity** dropdowns, plus **Team** for PL and
  ADMIN users (the team list is not open to other users),
- **Ticket** and **Description** text filters.

At least one criterion besides the date range (customer, project, team, user,
activity, ticket or description) is required before results load. **Refresh**
applies the filters; **Reset** returns to the defaults (current month,
yourself).

![Evaluation results: effort tables by activity, user and day plus the sortable "Last entries" table](images/evaluation-details.png)

Results are grouped into effort breakdowns **by customer, project, ticket,
activity, user and day** — each a sortable table with hours and percentage
share; the by-day view also shows your expected (target) time. Below them,
**Last entries** lists the matching entries (date, ticket, description,
hours), sortable by clicking a column header (ascending → descending → off).

## Billing — monthly statement (XLSX)

![Billing form: user/project/customer filters, year and month, billable-only and ticket-title options](images/billing.png)

*Visible to PL and ADMIN users only.*

The Billing page (titled *Monthly statement*) exports booked times as an XLSX
workbook for controlling/invoicing:

1. Filter by **user**, **project** and **customer** (or *All* for each).
2. Pick **year** (the last five or *All years*) and **month** (or *All
   months*) — the previous month is preselected. *All years* always exports
   whole years, so the month cannot be chosen then. An export over all months or
   all years can have too many entries; the page then says how many are possible.
   Choose a shorter period, a project, a customer or a user.
3. Optionally **limit the export to billable entries** (only offered when the
   instance enables the billable field via `APP_SHOW_BILLABLE_FIELD_IN_EXPORT`)
   and/or **insert ticket titles** fetched from the ticket system. The titles
   and billable labels are read from Jira in searches of up to 500 tickets
   each. On Jira Server, a ticket that does not exist in Jira does not make its
   search fail; it only gets no title. How Jira Cloud answers a search with such
   a ticket is not measured. All searches together get 15 seconds.
   In an export that is not limited to billable entries, a failed search leaves
   cells empty:
   - Jira refuses a search: its tickets have no title and label, the others keep
     theirs.
   - Jira does not answer in time or cannot be reached: the remaining tickets of
     this ticket system stay empty, too. If you asked for ticket titles, the page
     says how many tickets have no title in the file. Try again later, or limit
     the export to one user, project or customer. Instead of all months or all
     years you can also choose a shorter period.
   - You have not connected Jira: all tickets of this ticket system stay empty.
     The page does not say so.
4. **Export** downloads the file. If the server cannot create it, the page shows
   the reason.

When the instance enables the billable field, the workbook has a *billable*
column: `1` for a ticket with the `billable` label, `0` for a ticket without it
and for an entry without a Jira ticket. It is also `0` for every ticket of a
ticket system that is not a Jira with *Time booking* on, whatever label the ticket
has. The cell is empty when Jira did not say, for example because the ticket was
deleted or you may not see it.

The export limited to billable entries leaves out the entries with `0`. Entries
with an empty cell stay in the file: check them before you send an invoice. If one
of the searches fails, there is no file but an error message, because billable
entries could be missing. If you have not connected Jira yet, the
message says so; connect it under *Settings*.

The workbook is based on a template and includes a per-user statistics sheet
(holidays, sickness).

## Administration

*Visible to PL and ADMIN users only.*

Administration bundles the master-data panels. All panels share one shell:
a **search filter**, sortable columns, **Add**/**Edit** dialogs, **Delete**,
a **Show inactive** toggle, pagination, **CSV export** of the (filtered) list,
and **bulk actions** (activate / deactivate / delete selected rows).
In the sidebar layout each panel also gets a quick-add "+" button.

![Administration → Customers with the shared list shell](images/admin-customers.png)

| Panel | Manages |
|---|---|
| **Customers** | Customer records: name, active flag, *global* flag (available to all teams) and team assignment |
| **Projects** | Projects per customer: ticket system, ticket prefix(es), project/technical lead, billing type (time & material / fixed price / none), offer / cost-center / invoice references, estimated duration, subticket list, optional internal-Jira mapping |
| **Users** | Accounts: username, abbreviation, language, user type, teams. Inactive users cannot log in; their entries are kept |
| **Teams** | Team names and team leads; teams group users and customers |
| **Holidays** | Public holidays (date + name) counted as non-working days; add, delete, or bulk-import from an iCal feed URL or `.ics` file (existing dates updated, new ones added) |
| **Presets** | Templates for bulk entry: name + customer + project + activity + description. Picking a project sets its customer; changing the customer clears a project that belongs to another one. A global project keeps the chosen customer and stays when the customer is changed or cleared |
| **Ticket systems** | Ticket-system connections (Jira), see [Jira integration](#jira-integration): URLs, *time booking* flag, OAuth credentials (write-only — leave blank to keep the stored value) |
| **Activities** | Activity types with a *needs ticket* flag (users of type Developer can book the activity only with a ticket; bulk entries and imported absences are exempt) and a factor, which is stored but has no effect on evaluations |
| **Contracts** | Per-user work contracts: validity period and target hours for each weekday (drive the Overview targets and contract-based bulk entry) |
| **Relationships** | Read-only overview: what each record needs, what a change affects, what a delete blocks or removes, and the order to set up a new installation. The *Relationships* button on each panel shows the part for that panel |
| **Status** | Read-only diagnostics: app/PHP/Symfony versions, build info, database platform, package versions, and an update check against GitHub |

How these records depend on each other, what decides which customers a user
sees, and what blocks a delete is described in the
[Domain Ontology](ontology.md#administration-pages).

![Administration → Relationships with the map of the master-data records](images/admin-relations.png)

Number fields (an activity's factor, a contract's hours) read the number
notation of your browser's language: under German `1.000` is a thousand and
`7,5` is seven and a half, under English `1,000` is a thousand. A point or
comma that cannot be a thousands separator counts as the decimal separator, so
`7.5` and `7,5` mean the same in every language. Contract hours also take a
duration such as `7:30`, `7h 30m`, `7,5 h` or `90m` and are stored as
decimal hours (7.5). While you type, the line under the field shows what was
recognized
(`= 07:30 h`, `= 1,5`) or why the input is refused. The lists show the
values the same way: the factor in your browser's notation, contract hours as
`07:30`. Hours that are no whole minute keep their decimal beside the
duration (`= 08:00 h (7,999)`, `08:00 (7,999)`). The CSV export keeps the
stored values (`1.125`, `7.5`).

![Administration → Projects with ticket system, leads and billing columns](images/admin-projects.png)

![Administration → Ticket systems with type, time-booking flag and OAuth fields](images/admin-ticketsystems.png)

## Settings

![Settings page: a section list (Account & tracking, Appearance, Security, API tokens, Synchronization) next to the Account form with language, behavior toggles, minimum entry duration and Save](images/settings.png)

The ⚙ icon opens your personal settings as a full page with five sections.
Each section has its own address (`/ui/settings/account` …
`/ui/settings/sync`), so a section can be bookmarked or linked to directly,
and small **?** buttons next to individual settings open a short explanation
in place.

**Account & tracking** — saved to your account and applied on every device;
press *Save*:

- **Language** — English, German, Spanish, French or Russian (reloads the page).
- **Always show an empty line** — keep a blank entry row ready in the Worklog.
- **Suggest time** — pre-fill new entries' start/end times.
- **Show future** — include future-dated entries in the Worklog.
- **Minimum entry duration (minutes)** — a new entry's end pre-fills to the
  current time, but no earlier than start + this many minutes (0 disables the
  minimum).

**Appearance** — stored only in this browser; changes apply instantly, no
*Save* needed:

- **When editing a table cell, Enter…** stays / moves down / moves right.
- **Date format** — ISO 8601 (default), automatic by language, or a custom
  pattern (`DD.MM.YYYY`-style tokens) with a live preview. Display only —
  editing always uses ISO.
- **Font** — Hyperlegible (default), system font, or OpenDyslexic; plus
  **text size** (normal / large / larger).
- **Navigation layout** — top bar, left sidebar, or right sidebar.

The remaining sections save per action (no shared *Save* button):

- **Security** — change your password (local accounts only), enable
  two-factor authentication with an authenticator app, and register passkeys
  for password-less sign-in.
- **API tokens** — create scoped tokens (per resource, read/write, or full
  access, with an optional expiry) so scripts, CI or agents can use the API
  on your behalf. The secret is shown once at creation; existing tokens list
  their last use and can be revoked.
- **Synchronization** — import your Jira worklogs (with a preview before
  anything is written), choose per connected ticket system whether the
  nightly sync mirrors your Jira worklogs (project leads and administrators
  additionally see a *sync all* toggle that pushes every worklog their Jira
  account can access), and opt in to sending your working hours to Personio
  (available once an administrator has configured the connection).
  When an import finishes with errors on single worklogs, the result names
  each one (day, ticket, the reason Jira gave) and what was imported anyway;
  fix the cause and import again — worklogs already imported are not
  imported twice.

## Theme, density and layout

Header buttons (explained on the in-app Help page too):

- **Theme** cycles System → Light → Dark.

  ![The Worklog in the dark theme](images/dark-mode.png)

- **Density** cycles Comfortable → Compact → Ultra-compact (ultra-compact
  also hides hint texts and the Worklog legend). Compact fits noticeably more
  rows and columns on screen:

  ![The Worklog in compact density — more rows and all columns visible](images/density-compact.png)

- **Navigation layout** (set in [Settings](#settings)) moves the menu from the
  top bar into a **left or right sidebar**; the sidebar can be collapsed to an
  icon rail and resized by dragging.

  ![The app with the navigation in a left sidebar](images/nav-sidebar-left.png)

  ![The app with the navigation in a right sidebar](images/nav-sidebar-right.png)

  Collapsed, the sidebar keeps every control as an icon — navigation, the add
  button, the tools, the day range and the view and order switches — and gives
  the width back to the grid. The labels stay in the markup, so a screen reader
  still reads them.

  ![The left sidebar collapsed to an icon rail, the worklog using the full width](images/nav-sidebar-collapsed.png)

All of these are remembered per device.

## Keyboard shortcuts

![The keyboard-shortcut overlay opened with "?"](images/shortcuts.png)

Press <kbd>?</kbd> anywhere for the cheat sheet; the full tables are on the
Help page. Holding <kbd>Alt</kbd> reveals shortcut badges directly on the
buttons and navigation items:

![Holding Alt shows shortcut badges on the tabs and toolbar buttons](images/alt-badges.png)

The tables below mirror
[`frontend/src/lib/shortcuts.ts`](../frontend/src/lib/shortcuts.ts).

**Global**

| Keys | Action |
|---|---|
| <kbd>Ctrl</kbd>/<kbd>⌘</kbd>+<kbd>K</kbd> | Open the command palette |
| <kbd>Alt</kbd>+<kbd>1</kbd>…<kbd>7</kbd> | Switch to tab 1–7 |
| <kbd>Alt</kbd>+<kbd>A</kbd> | Add a new entry |
| <kbd>↑</kbd> <kbd>↓</kbd> <kbd>←</kbd> <kbd>→</kbd> | Move between the menu, sub-menu, search and table |
| <kbd>/</kbd> | Jump to the search / filter field |
| <kbd>?</kbd> | Open the shortcut help |

**Data tables**

| Keys | Action |
|---|---|
| <kbd>↑</kbd> <kbd>↓</kbd> <kbd>←</kbd> <kbd>→</kbd> | Move between cells |
| <kbd>Home</kbd> / <kbd>End</kbd> | First / last cell in the row |
| <kbd>Ctrl</kbd>+<kbd>Home</kbd> / <kbd>End</kbd> | First / last cell in the table |
| <kbd>Page ↑</kbd> / <kbd>Page ↓</kbd> | Move up / down a page of rows |
| <kbd>Enter</kbd> / <kbd>F2</kbd> | Edit the cell in place, or use its control |
| <kbd>A</kbd>–<kbd>Z</kbd> <kbd>0</kbd>–<kbd>9</kbd> | Start editing the focused cell by typing |
| <kbd>Enter</kbd> / <kbd>Tab</kbd> / <kbd>Esc</kbd> | While editing: save and move, or cancel |
| <kbd>Ctrl</kbd>+<kbd>C</kbd> / <kbd>Ctrl</kbd>+<kbd>V</kbd> | Copy / paste the focused cell's value |

**Worklog**

| Keys | Action |
|---|---|
| <kbd>Alt</kbd>+<kbd>A</kbd> | Add a new entry |
| <kbd>Alt</kbd>+<kbd>C</kbd> | Continue the selected/last entry |
| <kbd>Alt</kbd>+<kbd>I</kbd> | Show info for the selected/last entry |
| <kbd>Alt</kbd>+<kbd>P</kbd> | Prolong the last entry to the current time |
| <kbd>Alt</kbd>+<kbd>R</kbd> | Refresh the view |
| <kbd>Alt</kbd>+<kbd>X</kbd> | Export entries (CSV) |

## Command palette

![Command palette listing navigation and worklog actions](images/command-palette.png)

<kbd>Ctrl</kbd>/<kbd>⌘</kbd>+<kbd>K</kbd> opens a searchable palette with
every available action — navigation (respecting your role), app actions
(toggle theme/density, show shortcuts, log out) and page actions: on the
Worklog that includes add/continue/prolong/info/refresh/export, bulk entry
and day-range presets. Navigate with the arrow keys, run with
<kbd>Enter</kbd>. If you forget a shortcut, the palette is the fastest way
to rediscover it.

## Jira integration

When an administrator connects a ticket system of type **Jira** with *time
booking* enabled (Administration → Ticket systems) and assigns it to your
projects:

- **Worklog sync is automatic.** Saving, editing or deleting an entry with a
  ticket mirrors the change as a Jira worklog on that ticket — there is no
  per-entry sync checkbox. If you change an entry's ticket, the worklog on the
  old ticket is cleaned up. If you remove the ticket, its worklog is deleted;
  when Jira does not do that now, the entry keeps its ticket, project and
  customer, and a notice says so: remove the ticket again later. The ticket is
  removed all the same when TimeTracker cannot delete the worklog at all, for
  example because you denied the connection to Jira, and when Jira does not
  delete the worklog of an entry that belongs to agent work. A notice then says
  once that the worklog stays: delete it in Jira. The worklog is sent right
  after the entry is stored, while the save is still answering: your entry is
  saved in TimeTracker even if Jira is unreachable, but a slow Jira makes the
  answer slow. After 20 seconds TimeTracker stops asking Jira.
- **A worklog that was not booked is shown.** The entry is saved, and the
  Worklog shows a notice that stays until you dismiss it, or until a later save
  of the entry books its worklog. Besides the two cases of a removed ticket, it
  says one of two things. Jira has no ticket
  with this number, or your account may not see it: check the ticket number.
  Or the worklog is not confirmed, because the request to Jira failed, or
  because somebody changed or removed the worklog in Jira: check it there. A
  worklog changed or removed in Jira stays unconfirmed at every save until this
  is settled. If your worklogs are synced, the next run does it: it takes over
  what changed in Jira where you did not change the same field, and it deletes
  an entry whose worklog was removed in Jira when you have not changed the entry
  since it was sent. For the rest, an administrator decides under
  *Administration → Worklog sync* which version holds.
- **Authorization is per user and per ticket system.** TimeTracker acts on
  your behalf via OAuth. Connect under *Settings → Synchronization → Jira
  connection* (**Connect Jira**, or **Reconnect Jira** once a token is stored).
  If Jira refuses your token when you save an entry, the entry is still saved
  and the Worklog shows a notice with a link to authorize TimeTracker in that
  Jira. Either way you approve on the Jira *authorize* page, Jira sends you
  back to TimeTracker, the token is stored (encrypted), and your oldest entry
  from the last 30 days that is not yet in Jira, or was changed since it was
  sent, is transferred. The others are sent when you next save them. On Jira
  Server/Data Center your previous token stays in place until you approve;
  denying the request in Jira leaves it as it is, and denying without a token
  stored switches the sync to that ticket system off until you connect. On Jira Cloud, a token refresh that Atlassian rejects
  (HTTP 400, 401 or 403) removes the stored tokens; reconnect from the
  settings then.
- **Ticket links:** ticket numbers in the Worklog link straight into the
  ticket system.
- Administrators can additionally re-push pending worklogs and sync a
  project's **subtickets** from Jira, and map external tickets to an internal
  Jira project (per-project settings).

There is also an optional **userscript** for showing TimeTracker times inside
Jira — see [features.md](features.md#jira-integration).

## Help

![In-app Help page with usage notes, worklog legend and shortcut tables](images/help.png)

The **?** icon in the header opens the in-app Help page: a short description
of every page, usage basics, the Worklog color/icon legend, all
keyboard-shortcut tables, an explanation of the display controls, and links to
this user guide, the
[project page](https://github.com/lufox-digital/timetracker) and the OpenAPI
specification (`/api.yml`, for developers).

On your first visit a one-time hint points you at the <kbd>?</kbd> shortcut.

Found a bug or missing a feature? Open an issue at
[github.com/lufox-digital/timetracker/issues](https://github.com/lufox-digital/timetracker/issues).
