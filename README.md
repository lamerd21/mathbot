# Mathbot · Telegram attendance for Persian-speaking classes

[راهنمای فارسی](README.fa.md) · [Installation](docs/installation.md) · [Development](docs/development.md) · [Architecture](docs/architecture.md) · [Changes](CHANGELOG.md) · [Single-page flowchart (Persian PDF)](docs/mathbot-flowchart-2.0.0-fa.pdf)

Mathbot runs independent weekly timetables. New administrators create a group at first login. Students can join several groups using separate codes. Students register in a private Telegram chat and check in during a configurable window. Administrators schedule classes, cancel individual meetings, correct attendance and review possible duplicate identities. Administrators choose whether student numbers are mandatory and can preview and send notices to their students. The owner manages trusted invitations for the original group and sets global or group-specific limits through an HTTPS page. Each group defaults to 7 active slots and 30 creations per week. Deleting a slot does not restore weekly quota. Observers receive a read-only activity feed.

The interface is in Persian. The week starts on Saturday. Times use `Asia/Tehran`, and the bot displays dates in the Jalali calendar.

## What happens during a class?

For a 10:00–12:00 class with the default settings, the bot asks administrators about cancellation at 18:00 the previous day. Without a decision the class goes ahead. At 09:50 reminders become due and check-in opens. Registration stays available during the class. Self check-in closes at 12:00.

If an administrator sets “after start” to 15 minutes, check-in closes at 10:15. The number of attendees does not change this window. A check-in records a Telegram account's action. It cannot verify physical presence.

## Try it locally

The test suite runs without a bot token or a public server. Use Bash, PHP CLI 8.1+ with mbstring, ctype and PDO MySQL, and MariaDB server and client tools for the integration test.

```sh
git clone https://github.com/lamerd21/mathbot.git
cd mathbot
bash scripts/test.sh --unit
bash scripts/test.sh
```

The full run creates a temporary MariaDB data directory and Unix socket, simulates Telegram requests and removes the database on exit. [Development notes](docs/development.md) include package names and a map of the tests.

## Deploy

Use the [release package](https://github.com/lamerd21/mathbot/releases) or a checkout. Point your HTTPS site's document root at **`public/`**. Keep the rest of the tree private. The web installer needs an empty database. Existing installations should follow the [upgrade instructions](docs/installation.md#upgrades). Schedule the authenticated Cron endpoint once a minute.

| Task | Where to start |
| --- | --- |
| Install on cPanel without a terminal | [راهنمای نصب فارسی](README.fa.md) |
| Use the bot as an administrator | [راهنمای ادمین](docs/admin-guide.html) — download and open locally |
| Trace a Telegram update or a reminder | [Data flow](docs/architecture.md) |
| Change a feature or run tests | [Contributing](CONTRIBUTING.md) |
| Handle secrets or student data | [Security and privacy](SECURITY.md) |

Attendance, student numbers, Telegram IDs and administrative activity are stored in the database. Keep backups private and explain data collection to participants before registration. Text reports can be copied from Telegram. Version 2.0.0 includes XLSX reports for sessions, lessons and terms. A single group code includes future classes. Lesson settings apply across weekly times in the same term and default to one warning after two absences. See [the upgrade checklist](docs/upgrade-2.0.0.fa.md) before deploying.
