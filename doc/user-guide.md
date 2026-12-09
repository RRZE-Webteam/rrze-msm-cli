# User guide

How to set up and use rrze-msm-cli on the server of a WordPress multisite. For the inner workings, see the [developer guide](developer-guide.md).

## Contents

- [Requirements](#requirements)
- [Setup](#setup)
- [Configuration file](#configuration-file)
- [Usage](#usage)
- [Command: msm-status](#command-msm-status)
- [Command: msm-import](#command-msm-import)
- [Log files](#log-files)

## Requirements

| Component | Version |
| --- | --- |
| PHP | 8.3 or newer, extensions `xmlreader` and `posix` |
| WordPress | 6.9.4 or newer, multisite |
| WP-CLI | developed against 2.11 |

`msm-import` also needs the plugin `wordpress-importer`. The command installs and activates it on the target website if necessary.

## Setup

1. Put the project on the server, for example next to the WordPress installation.
2. Run `bin/msm-cli setup` as root, or as a user who may use sudo for the system user. It creates `config/msm-cli.ini`, creates `logs/` and `locks/`, and checks the permissions.

Manual alternative: copy `config/msm-cli.ini.example` to `config/msm-cli.ini` and adjust it, create `logs/` and `locks/`, and make sure that the system user can read the file and write to both directories.

### Setup command

```
bin/msm-cli setup [--path=<wordpress>] [--wp-cli=<file>] [--user=<user>] [--group=<group>] [--config=<file>] [--wp-cli-yml] [--yes]
```

`setup` also works when the configuration file is missing or broken, and it does not need a working WordPress. Steps:

1. **WordPress directory:** proposed from `--path`, the existing `WP_PATH`, or the current directory and its parents. It must contain `wp-load.php`. `wp-config.php` must define `MULTISITE`; otherwise setup reports a problem.
2. **WP-CLI:** proposed from `--wp-cli`, the existing `WP_CLI`, the default paths, then `wp` in `PATH`. Must be executable and answer `--version`.
3. **System user and group:** proposed from the option, the existing value, the owner and group of the uploads directory, then `www-data`. An already configured value wins over the uploads owner, so that a check run does not change it silently. User and group must exist. If they differ from the uploads directory, setup says so (the launcher will then ask on each run).
4. **Summary** with old and new values, then a question before writing. An unchanged file is not written. An existing file is kept as `<file>.bak` and keeps its mode and group; a new file gets mode 640 and the system group.
5. **Permissions**, checked as the system user and group (through sudo if needed): read the configuration file, write to `logs/` and `locks/` (created if missing), write to the uploads directory. For the first three, setup offers `chgrp <group>` plus `chmod g+r` (file) or `g+rwx` (directories). This needs root, or the owner as a member of the group; otherwise setup prints the commands. The uploads directory belongs to WordPress and is only reported. If sudo refuses the user and group, or asks for a password that is not given, the checks are skipped and reported as a problem.
6. **WP-CLI configuration (optional):** offers to register the commands in `wp-cli.yml` in the WordPress directory, so that `wp msm-status` and `wp msm-import` also work there without the launcher (only when `wp` is called in the WordPress directory or below). The question defaults to no; `--yes` alone does not set it up, `--wp-cli-yml` does it without asking. A missing file is created; an existing file without a `require:` list gets the entry appended (backup `wp-cli.yml.bak`). If the file already has its own `require:` list, setup prints the line to add by hand. If the WordPress directory is a Git working copy, setup points out that the file may show up as untracked or be removed by a deployment.

Each value is proposed; Enter accepts it, any other input replaces it and is checked. Values given as options are taken without a question.

Without a terminal, `--yes` is required: it takes the proposals and answers every question with yes, including permission changes.

Exit code: 0 if no problems were found, 1 otherwise. Run again with an existing file, `setup` therefore works as a check of the installation.

## Configuration file

`config/msm-cli.ini` is server-specific and not in the repository. It contains lines of the form `KEY="value"`; comments start with `;`. The environment variable `MSM_CONFIG_FILE` points to another file.

| Key | Meaning | If empty |
| --- | --- | --- |
| `WP_PATH` | WordPress directory (contains `wp-load.php`) | `--path=<dir>` must be given |
| `WP_CLI` | WP-CLI binary | `/proj/cms/wp-cli/wp`, then `/usr/local/bin/wp` |
| `WP_SYSTEM_USER` | System user that owns the WordPress files; WP-CLI runs as this user | `www-data` |
| `WP_SYSTEM_GROUP` | System group of the WordPress files; WP-CLI runs with this group | `www-data` |

Missing or unreadable configuration:

| Situation | Behaviour |
| --- | --- |
| `config/msm-cli.ini` does not exist | The defaults apply, and a note points to `bin/msm-cli setup`. Without `--path` the launcher stops, because `WP_PATH` has no default. |
| `MSM_CONFIG_FILE` points to a file that does not exist | Error, nothing runs. A typo must not silently switch to the defaults. |
| The file exists but cannot be read or parsed | Error, nothing runs. |
| The system user cannot read the file | Error before anything starts. Typical fix: `chgrp www-data config/msm-cli.ini` and `chmod 640`, or `sudo bin/msm-cli setup`. |

Before `msm-import`, the launcher also checks as the system user that `logs/` and `locks/` exist and are writable, and that every lock file in `locks/` is writable (for example one left behind by an earlier run as root). Otherwise it stops before anything starts and points to `sudo bin/msm-cli setup`. For a lock file it names the owner and says to remove the file if no import is running.

## Usage

The commands are called through the launcher `bin/msm-cli`:

```bash
bin/msm-cli [--path=<wordpress>] [--run-as=<user>] [--run-as-group=<group>] <command> [<arguments>]
bin/msm-cli --version
bin/msm-cli help msm-import
```

The launcher finds WP-CLI and the WordPress directory from the configuration, chooses the system user and group, and runs the command as that user in the WordPress directory. Relative paths, such as the export file, refer to the directory you call the launcher from. `MSM_CLI_DEBUG=1` prints the final command line.

### System user and group

New files, for example imported images, must belong to the user and group of the WordPress installation. The launcher therefore runs WP-CLI as `WP_SYSTEM_USER` with the group `WP_SYSTEM_GROUP`:

1. `--run-as=<user>` and `--run-as-group=<group>` set user and group directly.
2. Otherwise the launcher compares the owner and group of the uploads directory (`<wordpress>/wp-content/uploads`) with the configured values. If they differ, it asks:

   ```
   The uploads directory /var/www/wp/wp-content/uploads belongs to user "wwwrun", the configured user (WP_SYSTEM_USER) is "www-data".
   With which user should files and directories be created?
     [1] wwwrun (owner of the uploads directory)
     [2] www-data (configured)
     [3] cancel
   Choice [1]:
   ```

   Without a terminal (cron) the launcher cannot ask and stops; pass `--run-as` and `--run-as-group` there.
3. If owner and group match, or the uploads directory does not exist, the configured values are used.

If the chosen user or group differs from your own, the launcher uses `sudo -u <user> -g <group>`. This needs root or a sudo rule that allows that user and group. Help calls (`help`, `--help`) run as you without a check.

A different `UPLOADS` or `WP_CONTENT_DIR` in `wp-config.php` is not taken into account; the check uses the default location.

### Without the launcher

```bash
wp --path=/var/www/wordpress --require=/path/to/rrze-msm-cli/msm-cli.php msm-import --help
```

Or, after setup step 6, simply `wp msm-import …` in the WordPress directory. Without the launcher nobody switches the user, so run `wp` as the system user yourself (for example `sudo -u www-data wp …`). `msm-import` checks this: if the process user or group differs from the owner of the uploads directory, it stops, because imported files would belong to the wrong account (for example root). `--ignore-owner` skips this check.

## Command: msm-status

```
bin/msm-cli msm-status [--format=text|json]
```

Shows the most important data of the installation. Read-only: it changes nothing and contacts no other server.

| Section | Contents |
| --- | --- |
| WordPress | Version, database version, directories, environment type, language, `WP_DEBUG`, `DISABLE_WP_CRON`, external object cache, `WP_MEMORY_LIMIT`, number of plugins, must-use plugins and themes |
| Network | Name, main website, subdomain installation, number of networks, websites (total, archived, spam, deactivated), users, network-activated plugins |
| Server | Host name, PHP version and `memory_limit`, process user, uploads directory with owner, free space |
| Database | Server version, host, name, table prefix, character set, size of all tables |
| RRZE Multisite Manager | Status, version and metrics, see below |
| rrze-msm-cli | Version, configuration file, system user and group, running imports |

**RRZE Multisite Manager.** Status: not installed, installed but inactive, active on the main website only, or network-activated.

- Not installed: a note recommends installing it and activating it network-wide.
- Installed but not network-activated: a note gives the activation command.
- Network-activated: shows whether scheduled metric runs are enabled, whether a run is in progress, and the metrics of the last completed run: time, websites by status, sums of posts, pages and media files, storage used, media storage, database tables, and the five websites with the most storage used.

**Notes and warnings** at the end: Multisite Manager missing or not network-activated, scheduled metric runs disabled, no metric run yet, last metric run older than two days, metrics not readable, less than 10 % free space on the uploads volume, installation not a multisite.

**Running imports:** website, process ID and start time of each import. A lock whose process no longer runs is marked as left over; that is harmless, the next import takes it over.

**JSON** (`--format=json`): one object per section with machine-readable values (sizes in bytes, times in ISO 8601), plus `notes`. Suitable for monitoring scripts.

## Command: msm-import

Imports a WordPress export file (WXR) into an existing website of the multisite.

```bash
bin/msm-cli msm-import --search=<term>
bin/msm-cli msm-import <file> --site=<id|url> --old-url=<url> [--authors=<create|skip|file>] [--duplicates=<skip|replace|add>] [--skip-url-rewrite] [--skip-regenerate] [--strip-control-chars] [--ignore-owner] [--yes]
```

| Option | Meaning |
| --- | --- |
| `<file>` | WordPress export file (WXR/XML) |
| `--site` | Target website as site ID or URL. The website must exist. |
| `--old-url` | URL of the source website; replaced with the URL of the target website after the import |
| `--authors` | `create` (default), `skip` or path to a mapping CSV file |
| `--duplicates` | What to do with content that already exists on the target website: `skip`, `replace` or `add`, see [Existing content and media](#existing-content-and-media). Without the option the command asks if it finds such content; without a terminal or with `--yes` it skips. |
| `--search` | Lists websites whose domain or path contains the term, then exits |
| `--skip-url-rewrite` | No URL replacement after the import |
| `--skip-regenerate` | No creation of image sizes after the import |
| `--strip-control-chars` | Imports a cleaned copy without asking if the export file contains forbidden control characters, see below |
| `--ignore-owner` | Runs even if the process user differs from the owner of the uploads directory (only relevant without the launcher) |
| `--yes` | Answers all questions with yes; required for runs without a terminal (cron) |

### Steps

1. **Target website:** found by ID or by exact domain and path. A missing website ends the command; `--search` helps to find it. Archived, deleted or spam websites cause a warning.
2. **Lock:** only one import at a time per target website, see [Parallel imports](#parallel-imports).
3. **Control characters:** some exports contain characters that XML forbids, for example ESC from pasted terminal output. The error message of the XML reader is then misleading ("Input is not proper UTF-8"). The command looks for them first and shows their number, kind and the first lines. After a confirmation (or with `--strip-control-chars`) it imports a cleaned copy from the temporary directory and deletes it afterwards. The original file stays unchanged. Declined: the command stops and shows how to clean the file by hand.
4. **Export file:** checked for readability, well-formed XML and WordPress export format. Large files are no problem.
5. **Summary:** source URL according to the export, content types with their number, and whether the target website knows these content types. Plugins that provide custom content types must be active on the target website, otherwise that content is not imported.
6. **Existing content:** shows what already exists on the target website and asks once what to do with it, see [Existing content and media](#existing-content-and-media).
7. **Confirmation** (`Continue?`).
8. **Import:** with the WordPress Importer. Images are downloaded from the source website, which must be reachable. The console shows a progress line (`Item 303 of 779 (38 %)`), failed items, warnings and errors; all details go to the [log file](#log-files). Afterwards the command shows how many items could not be imported, how many media files were downloaded or reused, how many items were new, skipped, replaced or created again, and how many PHP notices of plugins occurred.
9. **URL rewrite:** replaces the old URL with the URL of the target website, only in the tables of the target website. First a dry run with the number of replacements, then a confirmation.
10. **Image sizes:** compares the image sizes of the source with those of the target website, see [Image sizes](#image-sizes), then creates missing image sizes after a confirmation.

**Questions:** all questions default to yes (`[Y/n]`): Enter alone confirms, `n` declines. A "no" skips only that step and prints the command to do it later; a "no" to `Continue?` cancels the import. Without a terminal and without `--yes`, every question is answered with "no"; the question about existing content then takes `skip`.

**Running it again:** running the import again with the same file and `--duplicates=skip` fetches images that failed before and does not create existing items or media files again.

### Existing content and media

Importing in several steps (for example first posts, then pages from another export) or running an import again meets content that already exists on the target website. Without help, the WordPress Importer would download images a second time (`bild-1.jpg`) and double the fields of existing items. `msm-import` prevents this. It stores nothing extra on the imported items; it compares with what is there. This is meant for imports run shortly after one another, while titles, slugs and files are still unchanged.

**How existing content is recognized** (first match wins; items in the trash do not count):

| Check | Applies to | Meaning |
| --- | --- | --- |
| file name | media | Same year/month/file name in the media library, for example `2025/03/bild.jpg`. A different image with the same name in the same month would also match. |
| slug | other content | Same slug and content type. Pages with the same slug under different parent pages count as the same. |
| title and date | all | Same title, date and content type |

**Media** that already exist are never downloaded again, whatever you choose. Links to them in the newly imported content (including size variants such as `bild-300x200.jpg`) are pointed to the existing file. Links in custom fields (for example of page builders) are not changed.

**Other content:** before the start the command shows how many items already exist, how they were found, and up to five examples, then asks once for the whole import:

```
What should happen with the existing items?
   [s] skip: keep the existing items unchanged (default)
   [r] replace: overwrite them with the export (title, content, terms, fields)
   [a] add: create them again as additional items
Choice [S/r/a]
```

| Mode | Effect |
| --- | --- |
| `skip` | The existing item stays unchanged. |
| `replace` | The existing item is updated with the export: title, content, date, status, parent, author. Its categories and tags are replaced by those of the export. Fields contained in the export replace the existing values; other fields stay. Existing comments are not added twice. |
| `add` | The item is created again as an additional item (WordPress adds `-2` to the slug). |

Not covered: menu items are created again on every run.

### Image sizes

Which image sizes exist depends on the theme and plugins of a website. The importer downloads only the original images. Posts that link to a size variant (for example `bild-300x200.jpg`) that the target website does not create show a missing image, also after the image sizes were created.

Before the question about image sizes, the command therefore shows both themes (the source theme only if the export names it, which only block themes and additional CSS do) and a table of the image sizes of the source and the target website. If sizes are missing or differ, a warning names them. Then check the affected posts or insert the images again.

### What the import does not transfer

The export contains posts, pages, custom content types, categories and tags, comments, menus, custom fields and authors. It does not contain site options (title, permalinks, front page), widgets, Customizer and theme settings, plugin settings, custom database tables, or users without posts. These have to be set up on the target website separately.

### Parallel imports

Imports into different websites can run at the same time. A second import into the same website is refused and shows who runs the first one (process, start time, user, file). If an import ends unexpectedly, the lock is released automatically; a lock file left behind does not block the next run.

## Log files

- **Log file per run:** `logs/<command>-…-<YYYYmmdd-HHMMSS>.log`, for example `logs/msm-import-site42-20261208-153000.log`. It contains the complete output of the import and of all steps. Failed items: `grep "Failed to import" <log file>`.
- **rrze-log:** status, warnings and errors also go to the logging of WordPress (for example the plugin rrze-log), with the prefix `RRZE-MSM-CLI msm-import:`. All entries of one run share the same `run_id`. Details in the [developer guide](developer-guide.md#logging).
