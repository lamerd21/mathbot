# Changelog

This summary covers the uploaded base and upgrade packages. Git history starts with the import. The earlier versions below describe application changes.

## 2.0.0

- Organize multiple class times under each lesson with one group code, enrollment moderation and group notifications.
- Add an academic calendar, one-off meetings, per-lesson late and absence rules, correction requests and XLSX reports.
- Add the owner dashboard, message and complaint history, admin suspension, backups and database upgrades.
- Partition Cron work and check delivery health. Isolate direct student check-ins from the conversation lock.

## 1.4.0

- Add self-service administrator groups, multi-group student membership, isolated schedules and configurable student numbers.
- Add weekly and active limits to the web panel and group usage counters in Telegram.
- Add administrator broadcasts with a preview, attribution and recipient checks.
- Add sample times, guided class entry and hide removed sessions from upcoming classes.
- Migrate the original timetable, users and records to group 1. See [upgrade instructions](docs/installation.md#upgrades).

## 1.3.4

- Bind check-in receipts to active attendance records and use historical student information.
- Refresh reminder countdowns and end-of-class counts when dispatching. Deliver current cancellation notices through the scheduled end.
- Recheck previously dismissed identity matches after profile edits. Expire incomplete input steps after 15 minutes.
- Release the update lock before Telegram calls, report queue totals and avoid automatic retries of ambiguous sends.

## 1.3.3

- Recheck roles and recipients before sending. Drop superseded notifications, isolate conversation steps and record delivery metadata.

## 1.3.2

- Add authenticated Cron requests with an HTTPS query key alongside bearer authorization.

## 1.3.1

- Move invitation creation and administrator removal to the owner's web panel.
- Lock each profile field after registration. Add administrator corrections and paginated history.

## 1.2

- Add browser installation for shared hosting and register the Telegram webhook during setup.

## 1.1

- Collect student numbers, support administrator self check-in and show numbers and times in attendance reports.

## 1.0

- Introduce the shared schedule, attendance, reminders, reports and observer activity feed.
