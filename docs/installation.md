# Installation and upgrades

[راهنمای گام‌به‌گام cPanel](../README.fa.md)

## Fresh installation

1. Use PHP 8.1+ with PHP sessions, ctype, mbstring, cURL and PDO MySQL. Provide an empty MySQL or MariaDB database with InnoDB and named locks. Use a separate database user. The installer needs permissions to create tables and indexes. Telegram needs a public HTTPS endpoint on port 443, and PHP needs outbound HTTPS access to api.telegram.org.
2. Extract the application outside the web root. Expose only `public/`. Confirm that `/app/config.php` cannot be fetched over HTTP. Configure the web server to pass the Authorization and Telegram secret headers to PHP.
3. Copy `app/install-key.example.php` to `app/install-key.php`. Put a random alphanumeric password of at least 24 characters inside the empty quotes. Restrict key files to the PHP account. Allow PHP to write to `app/` during setup.
4. Open `https://bot.example.com/install.php` on your domain. Use the directory URL without the filename as the base URL. Supply the setup password, bot token, numeric Telegram IDs and database credentials. The installer checks the bot, initializes tables, saves private settings, registers the webhook and generates an independent owner panel key. If webhook registration fails after config creation, fix the connectivity issue and retry with the same setup key. For a partially created schema and no config, inspect the database before retrying with an empty one.
5. Keep `app/installed.lock`. Remove the deployed installer and setup key. Restrict file permissions again. Open `admin.php` with the key in `app/panel-key.php`. An invitation lasts 24 hours and grants access to the first ordinary account that redeems it. Keep links private. A panel session lasts 15 minutes.
6. Schedule one HTTPS request per minute. Prefer the Authorization header. The private config contains `cron_secret`. An HTTPS GET with `?key=...` is available for schedulers that cannot set headers. URLs may be recorded in logs. Keep the secrets out of shell history, public tickets and screenshots.
7. Send `/start` from the owner and observer accounts. Test a new student profile, one check-in, a report, a cancellation and receipt of the audit notification. Check the actual messages in Telegram as well as the scheduler response.

## Upgrades

Back up the files and database. Pause Cron and drain in-flight requests before replacing files. Keep `config.php`, `panel-key.php`, and `installed.lock` in the private app directory. Do not run the new installation wizard on an existing database.

**1.3.4 or 1.4.0 to 2.0.0** — Follow [the deployment checklist](upgrade-2.0.0.fa.md). With Cron and webhooks paused, install all runtime PHP files and bundled migrations, preserve keys and configuration, and open the authenticated admin page. Confirm the detected version and use the panel upgrade once. It writes an additional SQL snapshot before applying DDL. Keep your own offline copy too. Never import schema.sql into an existing installation. Run one authenticated request per enabled Cron partition every minute. The legacy URL serves partition 1. The optional watch URL should run independently.

**Historical step only, 1.3.4 to 1.4.0** — Pause webhook and panel traffic as well as Cron. Import [the migration](../app/migrations/1.3.4-to-1.4.0.sql) exactly once in phpMyAdmin. Deploy `app/groups.php`, `app/bot.php` and `public/admin.php`, then resume traffic. Existing users and schedules belong to group 1. Incomplete steps are cleared. The weekly counter starts at migration. See [Persian instructions](upgrade-1.4.0.fa.md).

For older versions use the 1.3.4 release files for this intermediate step first.

| Installed version | Steps to reach 1.3.4 |
| --- | --- |
| 1.3.1 through 1.3.3 | Replace `app/bot.php`, `app/bootstrap.php` and `public/cron.php`. No schema change. |
| 1.1 or 1.2 | Update runtime PHP files in app and public, including admin.php. Exclude the installer, key files and configuration. If missing, create a private `app/panel-key.php` returning a new random 64-character alphanumeric string. |
| 1.0 | Verify that both student number columns are missing. Run [the 1.0 migration](../app/migrate_v1_to_v1.1.sql) once on the backup-tested database, then follow the 1.1 instructions. |

Restart Cron and check the response body. Older pending messages without safe routing metadata may be skipped. Users can repeat the request. After moving from 1.2, cancel outstanding legacy invitations in the owner panel and ask users to send `/start` to refresh their menus. To roll back a schema change, restore the matching database backup as well as the previous code.
