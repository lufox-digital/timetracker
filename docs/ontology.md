# Domain Ontology

This page names the concepts TimeTracker works with and the relationships between them. It answers questions such as "why can't this user see that customer?", "why does Jira not receive this booking?" and "what happens when I delete this record?".

- **Administrators** start with [The core in one picture](#the-core-in-one-picture) and [Administration pages](#administration-pages).
- **Developers** also need [Links without a foreign key](#links-without-a-foreign-key), [Delete rules](#delete-rules) and [Entities and tables](#entities-and-tables).

"Ontology" means a description of concepts and relationships here. It is not a formal OWL or RDF model. Where this page and the code disagree, the code is right and this page needs a fix.

## The core in one picture

An **entry** is one block of booked time. Everything else either classifies entries, decides what a user is offered for booking, sets how much time is expected, or carries them to another system.

```mermaid
flowchart TB
    Team -- "has members" --> User
    Team -- "makes visible" --> Customer
    Customer -- "owns" --> Project
    Project -- "uses" --> TicketSystem["Ticket system"]
    Contract -- "sets target hours of" --> User
    User -- "books" --> Entry
    Entry -- "is booked on" --> Customer
    Entry -- "is booked on" --> Project
    Entry -- "is classified by" --> Activity
    Preset -- "prefills customer, project, activity of" --> Entry
```

| Concept | Meaning | Easily confused with |
|---|---|---|
| **Customer** | The party time is booked for. Owns projects. | Not a login. A customer never signs in. |
| **Project** | Work for one customer. Holds the ticket prefixes and the ticket system. | A Jira project. A TimeTracker project can accept tickets of several Jira projects. |
| **User** | A person with an account. The *user type* decides the permissions. | A shadow user, see [Synchronization](#synchronization). |
| **Team** | A group of users that also lists customers. This decides which customers the tracking form offers. | A permission role. Teams grant no rights, see [How access and visibility work](#how-access-and-visibility-work). |
| **Activity** | The kind of work, such as development or meeting. | A project or a ticket. |
| **Entry** | One booked block of time with day, start, end, customer, project, activity and description. | A Jira worklog, which is the copy of an entry in Jira. |
| **Ticket** | An issue key typed into an entry, such as `ABC-123`. Stored as text. | A record in TimeTracker. There is none, see [Links without a foreign key](#links-without-a-foreign-key). |
| **Ticket system** | A connection to Jira (the types OTRS and Freshdesk exist, but only Jira receives bookings). | The personal authorization of one user for that system. |
| **Preset** | A template for [bulk entry](user-guide.md#bulk-entry-vacation-sickness-). | An entry. Changing a preset does not change entries made from it. |
| **Contract** | The target hours per weekday of one user for a period. | Booked time. |
| **Holiday** | A public holiday. Lowers the target hours of that day to zero. | Vacation, which is an entry with the activity `Urlaub`. |

## How access and visibility work

Two independent questions decide what a person can do.

**What may the account do?** The user type answers this.

| User type | Tracking | Billing and Administration |
|---|---|---|
| `USER`, `DEV` | yes | no |
| `PL` | yes | yes, because `PL` currently also carries `ROLE_ADMIN` |
| `ADMIN` | yes | yes |

Only `PL` and `ADMIN` see the entries of other people, in the Evaluation and through the interfaces. Every other type sees only its own entries (`UserType::maySeeOtherUsers()`). There is one exception: `GET /getTicketTimeSummary/{ticket}` tells every login the names and the booked time of all people on a ticket, because the [userscript for Jira](features.md#jira-cloud-time-display-userscript) shows them.

**Which customers and projects are offered for booking?** Teams and the *global* flags answer this.

1. The tracking form offers a customer when the customer is **global**, or when the user and the customer share **at least one team**. The presets a user can pick follow the same rule.
2. Once a customer is chosen, the form offers the projects of that customer plus all **global projects**, whoever owns them. A project has no team assignment of its own, and project lists are not filtered by team.
3. Inactive customers and projects are not offered.

**Teams are a selection filter, not an access check.** Saving an entry does not compare the user's teams with the customer, so the API accepts a booking on a customer the form does not offer. Saving does check that the project belongs to the customer or is global, and it refuses an inactive project that is newly chosen. An existing entry keeps its project and can still be edited. An inactive customer is not refused.

An **inactive user** cannot sign in, and their API tokens are rejected. Their entries stay.

## Target hours and working time

```mermaid
flowchart LR
    Contract -- "hours per weekday" --> Target["Target hours"]
    Holiday -- "sets the day to 0" --> Target
    Entry -- "human time only" --> Worked["Worked time"]
    Target --> Balance["Comparison in Overview and Evaluation"]
    Worked --> Balance
```

- The contract that covers a day decides its target. When several cover it, the one with the latest start wins. Bulk entry differs: it takes the one with the earliest start.
- **Without a contract the target is 8 hours per day, Monday to Friday**, not zero.
- Only human time counts as worked time. Entries with the source *agent* are kept apart ([ADR-025](adr/ADR-025-agent-vs-human-time.md)).
- Bulk entry can take its hours from the contract. It then refuses to run for a user without any contract. It skips days that no contract covers or that have 0 hours. The result names the days before the first contract and after the last one; gaps between contracts and days with 0 hours are skipped without a message.
- Bulk entry can skip the maintained holidays. The result names the years without any.

## Tickets and Jira

```mermaid
flowchart TB
    Entry -- "names" --> Key["Ticket key (text)"]
    Key -- "1. is a synced subticket of" --> Project
    Key -- "2. has a prefix of" --> Project
    Project -- "uses" --> TicketSystem["Ticket system"]
    User -- "authorizes" --> Connection["Jira connection of the user"]
    Connection -- "belongs to" --> TicketSystem
    Entry -- "is copied to" --> Worklog["Jira worklog"]
    Connection -- "is used to write" --> Worklog
```

**From ticket to project.** An exact match in a project's subtickets wins over a match of the ticket prefix ([ADR-020](adr/ADR-020-subticket-ticket-resolution.md)). An import only considers projects of the same ticket system. When several projects match, it assigns none and reports the worklog instead.

**From entry to Jira worklog.** Saving an entry books it in Jira only when all of these hold:

1. The entry has a ticket.
2. Its project has a ticket system, or names an internal Jira (see below), which then takes its place.
3. That ticket system is of type Jira and has *time booking* switched on.
4. The user has authorized TimeTracker in that Jira.
5. The entry is human time. Agent entries are never sent.

**Subtickets** are read from Jira with the authorization of the **project lead**. Without a project lead who has connected Jira, a project with main tickets cannot refresh its subtickets ([Subticket sync](subticket-sync.md)).

**Internal mirror.** A project can name a second, internal Jira. Entries are then rewritten to the internal issue and booked there ([Internal Jira mirror](worklog-sync.md#internal-jira-mirror)).

## Synchronization

```mermaid
flowchart TB
    SyncRun["Sync run"] -- "covers" --> TicketSystem["Ticket system"]
    SyncRun -- "was started by" --> User
    SyncRun -- "reports" --> Item["Sync run item"]
    Item -- "may point to" --> Entry
    State["Worklog sync state"] -- "remembers the last common version of" --> Entry
    State -- "was last touched by" --> SyncRun
    Attempt["Worklog create attempt"] -- "protects the first booking of" --> Entry
```

| Concept | Meaning |
|---|---|
| **Sync run** | One execution: `verify`, `import`, `sync`, `personio_export` or `personio_import`. |
| **Sync run item** | One noteworthy result of a run, such as a conflict or an error. |
| **Worklog sync state** | The version of an entry both sides last agreed on. A parked **conflict** or **orphan** lives here. |
| **Worklog create attempt** | A record written and committed before a worklog is created in Jira, so that a lost answer does not lead to a second booking ([worklog-create-outbox.md](worklog-create-outbox.md)). |
| **Shadow user** | An inactive account the import creates for a Jira author without a TimeTracker account. It can be merged into the real user later ([Merging a shadow user](worklog-sync.md#merging-a-shadow-user-into-the-real-user)). |
| **Default import activity** | Set on the ticket system and used by the synchronization. Without it, unknown Jira worklogs are reported and not imported. A separately started import takes its activity as a parameter instead. |

Each user opts in their own worklogs per ticket system. A `PL` or `ADMIN` can additionally opt in to cover everyone whose worklogs their own Jira account can see. Details are in [worklog-sync.md](worklog-sync.md).

**Personio** works in two directions ([personio-sync.md](personio-sync.md)). Both need an active Personio configuration and a Personio employee ID on the user. A run for all users covers only those who opted in; a run started for one user does not check the opt-in.

- *Export:* the human entries of a day become attendance periods.
- *Import:* an absence becomes entries on the **absence project**, with the hours of the user's **contract** (8 hours per day, Monday to Friday, without one). The TimeTracker activity is looked up by the exact names `Urlaub` and `Krank`. Renaming one of these two activities breaks the import and the vacation and sickness counts of the billing export.

## Administration pages

"Needs" lists what must exist first. "Affects" lists what changes elsewhere when you edit the record. The application shows the same information under **Administration → Relationships** and behind the *Relationships* button on every master-data page.

<!-- generated:pages from frontend/src/admin/relations.ts -->

| Page | Needs | Affects | Good to know |
|---|---|---|---|
| **Customers** | Teams | Projects, Presets, Time entries | A global customer needs no team. It is offered to everyone. |
| **Projects** | Customers, Ticket systems, Users | Presets, Time entries, Jira worklogs, Personio | A ticket system is only needed for Jira. Subtickets are read with the Jira connection of the project lead. |
| **Users** | Teams | Teams, Projects, Contracts, Time entries, Personal Jira connections | Every user needs at least one team. Delete a user’s contracts before the user: the Contracts page no longer lists them afterwards. |
| **Teams** | Users | Users, Customers | A team needs a lead. Teams only decide which customers the tracking form offers; they grant no rights. Deleting a team does not ask about its members. |
| **Holidays** | – | Target hours, Bulk entry |  |
| **Presets** | Customers, Projects, Activities | Bulk entry | The project must belong to the customer or be global. |
| **Ticket systems** | – | Projects, Personal Jira connections, Sync runs and their results, Sync state of time entries |  |
| **Personio** | Projects | Personio synchronization | The project is the absence project. It is only needed to import absences. |
| **Activities** | – | Time entries, Presets, Default import activity of ticket systems, Personio synchronization | Do not rename the activities “Urlaub” and “Krank”: the absence import and the billing export find them by these names. |
| **Contracts** | Users | Target hours, Bulk entry, Personio synchronization | Without a contract, the target is 8 hours per day, Monday to Friday. |
| **Status** | – | – |  |
| **Worklog sync** | Ticket systems, Personal Jira connections | Time entries, Jira worklogs |  |
| **Project import** | Ticket systems, Personal Jira connections | Projects, Customers | Lists the Jira prefixes that a worklog sync or import could not assign to a project. They are looked up with your own Jira connection. |
| **Personio employee match** | Personio | Users |  |

<!-- /generated:pages -->

Users need a team and teams need a lead, so a new installation starts with an account that has no team yet: an administrator created with `app:user:create`. (A first LDAP login creates an account of type `DEV`, which cannot open the administration.) A workable order after that: ticket systems, activities, teams led by this account, users, customers, projects, contracts, holidays, presets, Personio.

## Delete rules

**Deactivate instead of deleting** when a customer, project or user has booked time. Deactivating keeps all entries and evaluations.

A delete is refused with "Other datasets refer to this one." while a blocking record exists. The administration pages also refuse it when somebody changed the record after the list was loaded.

<!-- generated:deletes from frontend/src/admin/relations.ts -->

| Delete … | Blocked by | Deleted along with it | Reference is emptied | Stays behind |
|---|---|---|---|---|
| **Customers** | Projects, Time entries, Presets | Assignments of customers to teams | – | – |
| **Projects** | Time entries, Presets | – | Absence project of Personio | – |
| **Users** | Time entries, Teams they lead, Projects they lead | Team memberships, Personal Jira connections, API tokens, Sync runs and their results, Records of the Personio synchronization | “Logged by” and “responsible” on time entries, Records of Jira booking attempts | Contracts, Passkeys |
| **Teams** | – | Team memberships, Assignments of customers to teams | – | – |
| **Activities** | Time entries, Presets | – | Default import activity of ticket systems | – |
| **Ticket systems** | Projects, Rows in the unused tickets table | Personal Jira connections, Sync runs and their results, Sync state of time entries, Records of Jira booking attempts | – | Projects that use it as internal Jira |
| **Holidays** | – | – | – | – |
| **Presets** | – | – | – | – |
| **Personio** | – | – | – | – |
| **Contracts** | – | – | – | – |
| **Time entries** | – | Paired entry of an agent booking, Sync state of time entries, Jira worklogs | Results of sync runs | Records of Jira booking attempts, Records of the Personio synchronization |

<!-- /generated:deletes -->

Rules that are easy to miss:

- Deleting a **team** does not ask about its members. They are no longer offered the customers they reached only through this team, and can end up without any team.
- Deleting a **user** leaves their **contracts** and **passkeys** in the database, because neither has a foreign key to the user. The Contracts page no longer lists such contracts, so delete the contracts first.
- A **ticket system** that a project uses only as its *internal* Jira does not block the delete. The project keeps the ID of a system that no longer exists.
- Deleting a **time entry** also deletes its Jira worklog. If Jira refuses or cannot be reached, the entry is deleted anyway and the worklog stays in Jira.
- Emptying the ticket system in the project form has no effect: the project keeps its current one. Choose another ticket system instead.

## Links without a foreign key

These links exist only by value. The database does not protect them, so a rename or delete on one side leaves the other side unchanged.

| From | To | Matched by |
|---|---|---|
| `entries.ticket` | Issue in the ticket system | Issue key |
| `entries.worklog_id` | Jira worklog | Worklog ID in Jira |
| `projects.jira_id` | Jira projects | Comma-separated ticket prefixes |
| `projects.jira_ticket`, `projects.subtickets` | Jira issues | Comma-separated issue keys |
| `projects.internal_jira_ticket_system` | Ticket system | ID, not declared as a relation |
| `projects.internal_jira_project_key` | Project in the internal Jira | Project key |
| `customers.tempo_customer_key` | Tempo customer | Key |
| `users.personio_employee_id` | Personio employee | Personio ID |
| `users_ticket_systems.remote_account_id` | Jira account | Account ID, user name or e-mail address |
| `webauthn_credentials.user_handle` | User | `users.webauthn_user_handle` |
| `contracts.user_id` | User | ID; a relation in the entity, but no foreign key in the schema |
| `worklog_create_attempts.entry_ref` | Entry | ID. On purpose: the attempt must outlive its entry |
| `personio_absence_import.entry_ids` | Entries | List of IDs (JSON) |
| `personio_attendance_export.period_ids` | Personio attendance periods | List of IDs (JSON) |
| Activity names `Urlaub` and `Krank` | Vacation and sickness | Exact name |

## Entities and tables

| Entity (`src/Entity`) | Table | Belongs to |
|---|---|---|
| `Customer` | `customers` | Teams (n:m, `teams_customers`) |
| `Project` | `projects` | Customer, ticket system, project lead, technical lead |
| `User` | `users` | Teams (n:m, `teams_users`) |
| `Team` | `teams` | Lead user |
| `Activity` | `activities` | – |
| `Contract` | `contracts` | User |
| `Holiday` | `holidays` | –; matched by day |
| `Preset` | `presets` | Customer, project, activity |
| `Entry` | `entries` | User, customer, project, activity; optionally logged by, responsible user, paired entry |
| `TicketSystem` | `ticket_systems` | Default import activity |
| `UserTicketsystem` | `users_ticket_systems` | User, ticket system. The personal Jira connection with its encrypted tokens |
| `Ticket` | `tickets` | Ticket system, by foreign key only; the entity declares no relation. Unused: no service, controller or repository reads or writes it |
| `SyncRun` | `sync_runs` | Ticket system (none for Personio runs), user who started it |
| `SyncRunItem` | `sync_run_items` | Sync run; optionally entry |
| `WorklogSyncState` | `worklog_sync_state` | Entry (1:1), ticket system, last sync run |
| `WorklogCreateAttempt` | `worklog_create_attempts` | Ticket system, sender, author; the entry by ID only |
| `PersonioConfig` | `personio_configs` | Absence project |
| `PersonioAttendanceExport` | `personio_attendance_export` | User, last sync run |
| `PersonioAbsenceImport` | `personio_absence_import` | User, last sync run |
| `ApiToken` | `api_tokens` | User; OAuth client if it is a connection a user allowed |
| `OAuthClient` | `oauth_clients` | – |
| `OAuthToken` | `oauth_tokens` | API token |
| `WebauthnCredential` | `webauthn_credentials` | User, through the user handle |

`AdminVersioned` and `AdminVersionTrait` in the same directory are not entities. They add the version number that detects concurrent changes to a master-data record.

## Where the application differs from its labels

These fields can be edited, but the code does not do what their label suggests. Each was checked against all of `src/` and `frontend/src/`.

| Field | What the label suggests | What the code does |
|---|---|---|
| Activity: *factor* | Weights the duration | Stored and listed only, as its help text says. No evaluation reads it. |
| Activity: *needs ticket* | A ticket number is required | Checked for users of type `DEV` only. Exempt are bulk entries, imported absences, and existing entries without a ticket that keep their activity. |
| Project: *billing* | Covers every billing type | `BillingType` has a fourth value, `MIXED`, that the form does not offer. |
| Project: *technical lead*; team: *team lead* | Gives the person a responsibility in the application | No permission or notification depends on it. The team lead is also read by the SQL view `v_Projektsummen`. Being a lead blocks deleting the user. |

## Keeping this page current

`frontend/src/admin/relations.ts` is the source for the two generated tables on this page, for the Relationships page and for the *Relationships* button. Edit that file and its texts in `frontend/messages/`, then write the tables with `bun run test src/admin/relations.test.ts -u` in `frontend/`.

The same test fails when a foreign key in `sql/full.sql` and the delete rules disagree, when an administration page has no entry, or when the tables here are out of date. The rules that the application applies itself, without a foreign key, are compared with a fixed list in the test, not with the PHP code. The test also cannot check the "Needs", "Affects" and "Good to know" columns, the diagrams or the prose against the code. Review those by hand when you add or remove an entity, change a relation, or change what a save or delete does.
