# Development

Start at the repository root. The runtime has no Composer dependencies. PHP 8.1 is the minimum version. Use a currently supported PHP release with PDO MySQL, mbstring, ctype, sessions and cURL. Bash and MariaDB tools are needed for the full test suite.

## Run tests

On a disposable Ubuntu 24.04 development machine, the following packages provide the CLI dependencies. If you already have a MySQL installation, use a separate container or VM to avoid replacing its packages.

```sh
sudo apt-get update
sudo apt-get install php-cli php-curl php-mbstring php-mysql mariadb-server-core mariadb-client-core
bash scripts/test.sh
```

Run the script as an ordinary user. It lints the PHP source and runs the two unit suites. It then starts a private MariaDB with networking disabled, runs the integration suite and stops the server. It never uses the production config. A failure exits nonzero. The integration test creates a database, so use the wrapper instead of passing in a live database socket.

- `bash scripts/test.sh --unit` skips the database phase.
- `PHP_BIN=/path/to/php MARIADB_BASE=/path/to/mariadb bash scripts/test.sh` selects alternate installations. MariaDB tools are expected under bin and sbin.
- If the server fails to start, check the script's startup log and confirm the account can write to its temporary directory.

| Test | What it exercises |
| --- | --- |
| [core](../tests/core_test.php) | Tehran dates, check-in boundaries, digit handling, identity matching, report lines |
| [installer](../tests/install_test.php) | HTTPS base URLs, role configuration, private file writes |
| [groups](../tests/groups_test.php) | Membership, quotas, notices, profile isolation, session removal, migration from 1.3.4 |
| [integration](../tests/integration_test.php) | Real SQL and synthetic Telegram updates, roles, attendance, Cron, retries, revocation and expiry |

The integration suite also runs the lesson, school and panel suites. They verify membership scope, shared lesson settings, Excel payloads, corrections, notifications, migrations, backup restore and Cron credentials. Run `MATHBOT_LOAD=1 bash scripts/test.sh` for batches of 100, 500 and 1,000 check-ins across 12 PHP processes with synthetic Telegram responses.

## Make a change

1. Reproduce the behavior with a small test. For a callback, use the integration fixture's request helper and pass true for the button parameter. Use synthetic IDs and names.
2. Follow the [request flow](architecture.md). Keep calculations in core.php independent of transport. For a message that can become invalid in the queue, persist its kind and session ID and test eligibility after changing the underlying state.
3. Run the full suite. For database changes, provide a migration, verify fresh installation and upgrade paths, and document rollback.
4. For a live smoke test, use a separate Telegram bot, a test database and a dedicated HTTPS subdomain. Registration replaces that bot's existing webhook. Confirm delivery in the test chat and cleanup after the test.

## Useful debugging checks

- **No active session** — Compare the session's local start and end, status, and both attendance settings at the time the request was processed. Check `attendanceOpen()` at the exact second. Do not infer a participant limit from the number of registered students.
- **Pending callback** — Inspect database lock waits and Bot API latency. The callback acknowledgement follows the database transaction. Queue delivery runs separately. Existing integration tests do not measure throughput under load.
- **Unexpected notification** — In the private database correlate `event_key`, `kind`, `session_id` and the payload's `_delivery` fields. Avoid copying message bodies or identifiers into issues.
