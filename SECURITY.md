# Security and privacy

Use GitHub private vulnerability reporting if the repository has it enabled. Otherwise contact the repository owner privately. Keep student data, credentials and sensitive reproductions out of public issues.

- Serve only `public/` over HTTPS. Keep app, tests, dumps and backups outside the web root.
- Never commit live config.php, install-key.php, panel-key.php, tokens, invitation links or logs. Use the example files only as templates.
- Restrict database access. Names, student numbers, Telegram IDs, timestamps, audit records and message payloads are personal data. Notify participants, restrict exports and establish a retention policy.
- Prefer the Cron authorization header. A key placed in a URL can appear in logs. If a key leaks, rotate it and update the scheduler. If a bot token leaks, revoke it through BotFather, update the private config and re-register the webhook with a fresh secret.
- If an invitation is disclosed, cancel outstanding links, check the admin list and revoke unintended access. A role change cannot recall messages that have already left the server.
