# Architecture

Mathbot serves one shared timetable. Each request loads the private config and creates a PDO connection through [bootstrap](../app/bootstrap.php). [AttendanceBot](../app/bot.php) handles updates, owner actions, scheduling and delivery. The optional transport closure lets tests capture outgoing requests without calling Telegram.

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

The webhook verifies the Telegram secret header. The update handler accepts private conversations with matching chat and sender IDs. A named lock serializes changes. Within a transaction, `processed_updates` deduplicates Telegram update IDs, the sender's role is resolved and changes are written with queued replies. The owner and observer IDs come from configuration. Administrators obtain their role by redeeming a single-use invitation. The owner panel uses its own key, session and CSRF token.

## Storage

| Tables | Purpose |
| --- | --- |
| users, settings | Profiles, conversation state, per-step deadlines and shared configuration |
| schedule, sessions | Weekly slots and individual dated meetings with cancellation decisions |
| attendance | One record per session and user, with name and student number at check-in |
| duplicate_pairs | Review status of possible identity matches |
| invites, audit | Hashed invitation tokens and administrative actions |
| processed_updates, outbox | Input deduplication and durable delivery queue |

See [schema.sql](../app/schema.sql) for indexes and defaults. The bot stores local Tehran timestamps and displays Jalali dates. A check-in is allowed from start minus the configured lead time through the earlier of session end and start plus the configured allowance. A cancelled meeting does not produce a valid report. Manual corrections are audited.

## Delivery

Cron generates sessions up to 14 days ahead. A stable event key prevents repeated scheduling of the same reminder, prompt or automatic report. Webhook and Cron workers can drain the shared queue. Only one sender runs at a time. The update lock is released before the Telegram HTTP call. Permission and session checks run before dispatch. Already dispatched messages cannot be recalled by revocation.

A successful Cron HTTP response may still report a partial delivery. Inspect `scheduled`, `delivery` for this run and `queue` for outstanding totals. An explicit temporary error can be retried. A missing acknowledgement can mean Telegram already received a message. The durable claim uses `delivery_unknown` until the result is known. Persistent unknown outcomes require review before a manual resend. Delivery is not guaranteed exactly once.
