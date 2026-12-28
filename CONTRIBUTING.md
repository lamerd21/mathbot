# Contributing to Mathbot

Read [Development](docs/development.md) and [Architecture](docs/architecture.md). Work on a branch based on main and keep each pull request focused on one behavior. Use Persian for bot messages and describe user-visible changes in the changelog.

Before submitting, run `bash scripts/test.sh`. Include the PHP and MariaDB versions, the expected behavior and the test that covers it. For timing changes include the date, Tehran time, and exact before/after boundaries. For migrations include upgrade and recovery steps. For UI changes use fictional examples.

Never attach a production dump or live config. See [Security](SECURITY.md) for private reporting.
