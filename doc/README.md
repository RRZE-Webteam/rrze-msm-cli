# RRZE Multisite Manager CLI documentation

rrze-msm-cli collects console and cron tools for the [RRZE Multisite Manager](https://github.com/RRZE-Webteam/rrze-multisite-manager). The tools are stored on the server of the WordPress multisite and run from the console or from cron, through the launcher `bin/msm-cli`.

## Documents

- **[User guide](user-guide.md):** requirements, setup, configuration file, calling the commands, `msm-status`, `msm-import` with its questions and limits, log files.
- **[Developer guide](developer-guide.md):** architecture and launcher, how the commands work inside (including the hooks into the WordPress Importer), locks, logging, directory structure, versions, adding a command, code conventions.

## Commands

| Command | Purpose |
| --- | --- |
| `bin/msm-cli setup` | Creates or checks `config/msm-cli.ini`, `logs/`, `locks/` and the permissions |
| `bin/msm-cli msm-status` | Shows the most important data of the installation and the metrics of the Multisite Manager (read-only) |
| `bin/msm-cli msm-import` | Imports a WordPress export file into an existing website of the multisite |

## Quick start

```bash
sudo bin/msm-cli setup
bin/msm-cli msm-status
bin/msm-cli msm-import --search=<part of the domain>
bin/msm-cli msm-import /tmp/export.xml --site=42 --old-url=https://old.example.org/sub
```
