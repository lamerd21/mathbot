# Architecture

Mathbot serves multiple isolated timetables. [AttendanceGroups](../app/groups.php) resolves membership, quotas, scheduling and student notices. Each request loads the private config and creates a PDO connection through [bootstrap](../app/bootstrap.php). [AttendanceBot](../app/bot.php) handles updates, owner actions, scheduling and delivery. The optional transport closure lets tests capture outgoing requests without calling Telegram.

```mermaid
flowchart LR
  TG[Telegram] --> W[webhook.php]
  O[Owner] --> A[admin.php]
  T[Minute scheduler] --> C[cron.php]
  W --> B[AttendanceBot]
  A --> B
  C --> B
  B --> DB[(MariaDB or MySQL)]
  DB --> Q[Outbox worker]
  Q --> TG
```

## Input and permissions

The webhook verifies the Telegram secret header. The update handler accepts private conversations with matching chat and sender IDs. A named lock serializes conversation steps and administrative actions. Eligible student check-in callbacks lock the user row and read the membership and session under shared locks. Cron commits one group at a time. Within a transaction, `processed_updates` deduplicates Telegram update IDs, the sender's role is resolved and changes are written with queued replies. The owner and observer IDs come from configuration. New admins create an isolated group at first login. Single-use panel invitations grant trusted administration of group 1. Configured observers can review all groups. The owner panel uses its own key, session and CSRF token.

The selected group controls profile, timetable and history. Reminder callbacks use the session’s schedule and check membership independently of that selection. Every queued group delivery records its group and rechecks access before dispatch. Broadcasts require a matching single-use preview token and an active sender at delivery. Recipient eligibility is evaluated at confirmation and rechecked at dispatch.

## Storage

| Tables | Purpose |
| --- | --- |
| users, settings | Profiles, conversation state, per-step deadlines and group-scoped settings |
| class_groups, group_members | Independent groups, codes, membership and local profile corrections |
| class_creations | Successful additions including reactivations, counted from Saturday midnight in Tehran |
| lessons, terms, holidays | Group-owned lesson identities, term boundaries and days off |
| broadcasts, complaints, appeals | Message history, student complaints and attendance corrections |
| worker_health | Cron starts, completion times, last delivery totals and alert throttles |
| schedule, sessions | Weekly slots and individual dated meetings with cancellation decisions |
| attendance | One record per session and user, with name and student number at check-in |
| duplicate_pairs | Review status of possible identity matches |
| invites, audit | Hashed invitation tokens and administrative actions |
| processed_updates, outbox | Input deduplication and durable delivery queue |

See [schema.sql](../app/schema.sql) for indexes and defaults. The bot stores local Tehran timestamps and displays Jalali dates. A check-in is allowed from start minus the configured lead time through the earlier of session end and start plus the configured allowance. A cancelled meeting does not produce a valid report. Manual corrections are audited.

## Delivery

Cron generates sessions up to 14 days ahead. A stable event key prevents repeated scheduling of the same reminder, prompt or automatic report. Webhook and Cron workers can drain the shared queue. Each configured worker owns the groups with matching (id − 1) modulo worker count and the recipients with matching chat ID modulo worker count. Scheduling and delivery have separate worker locks. One delivery process runs per partition. The original Cron URL serves part 1. The update lock is released before the Telegram HTTP call. Permission and session checks run before dispatch. Already dispatched messages cannot be recalled by revocation.

A successful Cron HTTP response may still report a partial delivery. Inspect `scheduled`, `delivery` for this run and `queue` for outstanding totals. An explicit temporary error can be retried. A missing acknowledgement can mean Telegram already received a message. The durable claim uses `delivery_unknown` until the result is known. Persistent unknown outcomes require review before a manual resend. Delivery is not guaranteed exactly once.
