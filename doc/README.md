# RRZE Multisite Manager CLI documentation

rrze-msm-cli collects console and cron tools for the [RRZE Multisite Manager](https://github.com/RRZE-Webteam/rrze-multisite-manager). The tools are stored on the server of the WordPress multisite and run from the console or from cron. This documentation is written from a developer and operator perspective.

The project is not a WordPress plugin. WP-CLI commands are loaded with `--require` only when they are called. The file `msm-cli.php` carries a plugin header for metadata only.

## Contents

- [Requirements](#requirements)
- [Setup](#setup)
- [Usage](#usage)
- [Command: wp msm-status](#command-wp-msm-status)
- [Command: wp msm-import](#command-wp-msm-import)
- [Logging](#logging)
- [Directory structure](#directory-structure)
- [Development](#development)

## Requirements

| Component | Version | Source of the value |
| --- | --- | --- |
| PHP | 8.3 or newer, extension `xmlreader` | `compatibility.phprequires` in `package.json` |
| WordPress | 6.9.4 or newer, multisite | `compatibility.wprequires` in `package.json` |
| WP-CLI | developed against 2.11 | — |
| Node.js / npm | only for development (version and `readme.txt`) | — |

`msm-import` also needs the plugin `wordpress-importer`. The command installs and activates it on the target website if necessary.

## Setup

1. Put the project on the server, for example next to the WordPress installation.
2. Run `bin/msm-cli setup` (as root, or as a user who may use sudo for the system user). It creates `config/msm-cli.ini` and checks the permissions, see [Setup command](#setup-command). `msm-cli.ini` is server-specific and not versioned.

Manual alternative: copy `config/msm-cli.ini.example` to `config/msm-cli.ini`, adjust it, and create `logs/` and `locks/`, and make sure that the system user can read the file and write to both directories.

### Setup command

```
bin/msm-cli setup [--path=<wordpress>] [--wp-cli=<file>] [--user=<user>] [--group=<group>] [--config=<file>] [--wp-cli-yml] [--yes]
```

`setup` runs in the launcher before the configuration is loaded, so it also works when the file is missing or broken. It does not need WordPress to be loadable. Steps:

1. **WordPress directory:** proposal from `--path`, the existing `WP_PATH`, the current directory and its parents, then `Config::WP_PATH_CANDIDATES`. Must contain `wp-load.php`. Then checks `wp-config.php` (in the directory or one level above) for `define('MULTISITE', true)`; if missing, this counts as a problem.
2. **WP-CLI:** proposal from `--wp-cli`, the existing `WP_CLI`, `Config::WP_CLI_CANDIDATES`, then `wp` in `PATH`. Must be executable and answer `--version`.
3. **System user and group:** proposal from the option, the existing value, the owner/group of the uploads directory, then `www-data`. A configured value comes before the uploads owner, so that a check run does not change it silently. Must exist; a note follows if it differs from the uploads directory (the launcher will then ask on each run).
4. **Summary** with old and new values, then a question before writing. An unchanged file is not written. An existing file is kept as `<file>.bak` (git-ignored) and keeps its mode and group; a new file gets mode 640 and the system group. Comments come from the existing file or from `msm-cli.ini.example`.
5. **Permissions**, checked as the system user and group (via sudo if needed): read the INI file, write to `logs/` and `locks/` (created if missing), write to the uploads directory. For the first three, setup offers `chgrp <group>` plus `chmod g+r` (file) or `g+rwx` (directories); this needs root or the owner with membership in the group, otherwise setup prints the commands. The uploads directory belongs to WordPress and is only reported. If sudo refuses the user and group (or asks for a password that is not given), the checks are skipped and reported as a problem.
6. **WP-CLI configuration (optional):** offers to load `msm-cli.php` through `wp-cli.yml` in the WordPress directory, so that `wp msm-status` and `wp msm-import` work there without the launcher (WP-CLI reads `wp-cli.local.yml` and `wp-cli.yml` from the current directory upwards, so only when `wp` is called in the WordPress directory or below). The question defaults to no; `--yes` alone does not set it up, `--wp-cli-yml` does without asking. Without the file, setup creates it (mode 644) with a `require:` block; an existing file without `require:` gets the block appended (backup `wp-cli.yml.bak`); an existing `require:` list is not changed, because setup has no YAML parser, so setup prints the line to add. An entry already present (also in `wp-cli.local.yml`) is reported as ok. Setup mentions a Git working copy in the WordPress directory, where the file may show up as untracked or be removed by a deployment. Loading the file through `wp-cli.yml` and the launcher's `--require` at the same time is harmless.

Each value is proposed; Enter accepts it, any other input replaces it and is checked. Values given as options are taken without a question. Values must not contain `"` or line breaks.

Without a terminal, `--yes` is required: it takes the proposals and answers every question with yes, including permission changes. If no proposal exists (e.g. no WordPress directory), setup stops and asks for the option.

Exit code: 0 if no problems were found, 1 otherwise (a missing `wp-cli.yml` entry is not a problem; an entry that cannot be written is). Run again with an existing file, `setup` therefore works as a check of the installation.

### Configuration file

`config/msm-cli.ini` is an INI file with lines of the form `KEY="value"`. Comments start with `;` (not `#`), so that Bash and PHP (`parse_ini_file()`) read the file the same way. Bash scripts parse the file; they never `source` it, so no shell code from the file is executed. The environment variable `MSM_CONFIG_FILE` points to another file.

| Key | Meaning | If empty |
| --- | --- | --- |
| `WP_PATH` | WordPress directory (contains `wp-load.php`) | `--path=<dir>` must be given; then `Config::WP_PATH_CANDIDATES` (currently empty) |
| `WP_CLI` | WP-CLI binary | `/proj/cms/wp-cli/wp`, then `/usr/local/bin/wp` (`Config::WP_CLI_CANDIDATES`) |
| `WP_SYSTEM_USER` | System user that owns the WordPress files; WP-CLI runs as this user | `www-data` (`Config::WP_SYSTEM_USER`) |
| `WP_SYSTEM_GROUP` | System group of the WordPress files; WP-CLI runs with this group | `www-data` (`Config::WP_SYSTEM_GROUP`) |

The defaults are constants of `RRZE\MultisiteManager\CLI\Config` in `includes/Config.php`.

Missing or unreadable configuration:

| Situation | Behaviour |
| --- | --- |
| `config/msm-cli.ini` does not exist | The defaults apply; the launcher prints a note to stderr that points to `bin/msm-cli setup`. Without `--path` it stops, because `WP_PATH` has no default. |
| `MSM_CONFIG_FILE` points to a file that does not exist (or to a directory) | Error, nothing runs. A typo must not silently switch to the defaults. |
| The file exists but is not readable or cannot be parsed | Error, nothing runs. |
| The launcher switches to another user or group, and that user cannot read the file | Error before the switch (`sudo -u <user> -g <group> -- test -r <file>`). The commands read the file again as that user. Typical fix: `chgrp www-data config/msm-cli.ini` and `chmod 640`. |

When the launcher switches the user, it passes `MSM_CONFIG_FILE` as an absolute path.

Before commands that write files (`msm-import`, except with `--search`), the launcher also checks as the target user and group that `logs/` and `locks/` exist and are writable and that every existing lock file in `locks/` is writable (e.g. one left behind by an earlier run as root). Otherwise it stops before anything starts and points to `sudo bin/msm-cli setup`; for a lock file it names the owner and says to remove the file if no import is running. `msm-status`, help calls and `--search` are not checked.

## Usage

The WP-CLI commands are called through the launcher `bin/msm-cli`:

```bash
bin/msm-cli [--path=<wordpress>] [--run-as=<user>] [--run-as-group=<group>] <command> [<arguments>]
bin/msm-cli --version
bin/msm-cli help msm-import
```

The launcher:

1. checks the PHP version against `Config::REQUIRES_PHP`,
2. finds WP-CLI (`WP_CLI`, then the default paths),
3. takes the WordPress directory from `--path`, otherwise from `WP_PATH`,
4. determines the system user and group (see below),
5. starts `wp --path=<wordpress> --require=<project>/msm-cli.php <arguments>`, if necessary through `sudo -u <user> -g <group>`, and passes on its exit code.

`MSM_CLI_DEBUG=1` prints the final command line to stderr.

### System user and group

New files and directories, for example uploaded attachments, must belong to the user and group of the WordPress installation. The launcher therefore runs WP-CLI as `WP_SYSTEM_USER` with the group `WP_SYSTEM_GROUP` (both `www-data` by default):

1. `--run-as=<user>` and `--run-as-group=<group>` set user and group directly.
2. Otherwise the launcher compares the owner and the group of the uploads directory (`<wordpress>/wp-content/uploads`, `Config::UPLOADS_DIR`) with the configured values. If they differ, it asks for each of them:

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

If the chosen user or group differs from the one of the current process, the launcher starts WP-CLI with `sudo -u <user> -g <group>`. This needs root or a sudo rule that allows the target user and group (`Runas_Spec` with group). sudo resets the environment; `MSM_CONFIG_FILE` is passed on explicitly. If the user is `root`, `--allow-root` is added. The user and group must exist, and the PHP extension `posix` is required.

Help calls (`help`, `cli`, `--help`) run as the current user without a check.

The check uses the default location of the uploads directory. A different `UPLOADS` or `WP_CONTENT_DIR` in `wp-config.php` is not taken into account.

Without the launcher the commands can be called directly:

```bash
wp --path=/var/www/wordpress --require=/path/to/rrze-msm-cli/msm-cli.php msm-import --help
```

The directory `logs/` must be writable for the system user, because the commands write their log files there.

## Command: wp msm-status

```
bin/msm-cli msm-status [--format=text|json]
```

Shows the most important data of the installation. Read-only: it starts no metric run, writes no options and contacts no other server.

| Section | Contents |
| --- | --- |
| WordPress | Version, database version, directories, environment type, language, `WP_DEBUG`, `DISABLE_WP_CRON`, external object cache, `WP_MEMORY_LIMIT`, number of installed plugins, must-use plugins and themes |
| Network | Name, main website, subdomain installation, number of networks, websites (total, archived, spam, deactivated), users, network-activated plugins |
| Server | Host name, PHP version and `memory_limit`, process user, uploads directory with owner, free space on its volume |
| Database | Server version, host, name, table prefix, character set, size of all tables with the base prefix (from `information_schema`) |
| RRZE Multisite Manager | Status, version and metrics, see below |
| rrze-msm-cli | Version, configuration file, configured system user and group, running imports (lock files in `locks/`) |

**RRZE Multisite Manager.** The plugin is found by its text domain `rrze-multisite-manager`, so another folder name also works. Status: not installed, installed but inactive, active on the main website only, or network-activated.

- Not installed: a note recommends installing it and activating it network-wide (link to the repository).
- Installed but not network-activated: a note gives the activation command (`wp plugin activate <folder> --network`).
- Network-activated: the command shows whether scheduled metric runs are enabled, whether a run is in progress (with progress), and the metrics of the last completed run: time of the run, websites by status, sums of posts, pages and media files, storage used by websites, measured media storage, website database tables (each with the number of websites without a value), and the five websites with the most storage used.

The metrics come from the class `RRZE\MultisiteManager\Metrics\DashboardMetricsHistoryStore` of the Multisite Manager (`getCurrentSnapshots()`), which reads its central metrics table `rrze_msm_analysis_dashboard_metrics`. The command does not use `MetricsService::getDashboardData()`, because that may schedule a new metric run. Run state and scheduling come from the network options `rrze_msm_dashboard_metrics_scheduling_enabled`, `rrze_msm_dashboard_metrics_batch_state`, `…_batch_offset` and `…_batch_total` (see `doc/runtime-state.md` of the Multisite Manager). If the class is missing (e.g. WP-CLI with `--skip-plugins`, or an incompatible version) or the read fails, a warning appears and the other sections are still shown.

**Notes and warnings** at the end of the text output: Multisite Manager missing or not network-activated, scheduled metric runs disabled, no completed metric run, last metric run older than two days, metrics not readable, less than 10 % free space on the uploads volume, installation not a multisite.

**Running imports:** for each lock file the website, PID and start time; a lock whose process no longer runs on this host is marked as left over (harmless, the next import takes it over). Processes of other users count as running.

**JSON** (`--format=json`): one object per section with machine-readable values (sizes in bytes, times in ISO 8601), plus `notes` with `level` and `message`. Suitable for monitoring scripts.

## Command: wp msm-import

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
| `--authors` | `create` (default), `skip` or path to a mapping CSV file; passed to `wp import` |
| `--duplicates` | What to do with content that already exists on the target website: `skip`, `replace` or `add` (see [Existing content and media](#existing-content-and-media)). Without the option the command asks if it finds such content; without a terminal or with `--yes` it skips. Existing media files are always reused. |
| `--search` | Lists websites whose domain or path contains the term (at most `Config::SITE_SEARCH_LIMIT`), then exits |
| `--skip-url-rewrite` | No search-replace after the import |
| `--skip-regenerate` | No `wp media regenerate` after the import |
| `--strip-control-chars` | Imports a cleaned copy without asking if the export file contains control characters that are not allowed in XML (see step 2) |
| `--ignore-owner` | Runs even if the process user or group differs from the owner of the uploads directory (only relevant without the launcher, see below) |
| `--yes` | Answers all questions with yes; required for runs without a terminal (cron) |

**Owner check without the launcher.** Called with `wp` directly (e.g. through `wp-cli.yml`), the launcher's user check does not run. `msm-import` then compares the process user and group with the owner and group of the uploads directory (`wp_upload_dir()['basedir']`) and stops if they differ, because imported media would belong to the wrong account (e.g. root). The launcher sets the environment variable `MSM_CLI_LAUNCHER=1` (through `env` after `sudo`), so the check is skipped when it has already chosen user and group. Also skipped with `--ignore-owner`, without the posix extension, or if the uploads directory does not exist.

### Steps

1. **Target website:** resolved by ID or by exact domain and path. Unlike `get_site_by_path()` there is no fallback to a parent website. A missing website ends the command; `--search` helps to find it. Archived, deleted or spam websites cause a warning.
1. **Lock:** the import into this website is locked (see [Locks](#locks)). If another import into the same website is running, the command stops and shows who holds the lock.
2. **Control characters:** XML 1.0 forbids the control characters 0x00–0x08, 0x0B, 0x0C and 0x0E–0x1F everywhere, CDATA included. WordPress exports them unchanged if they are in the content, e.g. ESC from pasted terminal output (`ESC[31m`); libxml then reports the misleading error "Input is not proper UTF-8". The command scans the file line by line first and, if it finds some, shows their number, kind and the first ten lines. After a confirmation (or with `--strip-control-chars` or `--yes`) it writes a copy without them to the temporary directory (`sys_get_temp_dir()`, as `msm-import-<name>-<pid>.xml`), imports that copy and deletes it after the import, on cancel and on abort. The original file stays unchanged. Only these characters are removed; tab, line feed and carriage return stay. The log file and `rrze.log.notice` record the number, kinds and lines. Declined or without a terminal: the command stops and shows the option and a `perl` command to clean the file by hand. The temporary directory needs room for a copy of the export file.
2. **Export file:** read with `XMLReader` as a stream (large files need little memory), without network access and without resolving external entities. The command stops if the file is not readable, empty, not well-formed, not a WXR file or contains no items.
3. **Summary:** source URL according to the export, content types with their number, check of the content types against the target website, notes on plugins and authors. The content types of the target website are read in a WP-CLI subprocess with `--url`, because plugins that are active only on the target website are not loaded in the current process.
4. **Existing content:** checks which items of the export already exist on the target website and asks once what to do with them, see [Existing content and media](#existing-content-and-media).
4. **Confirmation** (`Continue?`).
5. **Import:** installs and activates `wordpress-importer` if necessary, then runs `wp import <file> --url=<target> --authors=<…> --skip=image_resize` in a subprocess with `memory_limit` from `Config::IMPORT_PHP_INI`. Attachments are downloaded from the source website, which must be reachable. The complete output goes to the log file only. The console shows a progress line (`Item 303 of 779 (38 %)`; in a terminal one line that updates itself, without a terminal one line per 10 %), lines with `Failed to import`, WP-CLI warnings and errors, fatal errors and the final `Success:` line. Counted and summarized after the import: items that could not be imported (`Failed to import`), items that already existed (`… already exists.`, skipped), and PHP notices of plugins or WordPress (`Warning|Notice|Deprecated: … on line N`, log file only). If the subprocess ends with an error, the last ten lines of its output are shown. `wp media regenerate` (step 7) is shown the same way (`3/120 Regenerated …` as progress). Running the import again with the same file (with `--duplicates=skip`) fetches missing attachments and does not create existing items or media files again. After the import the command shows how many media files were downloaded or reused and how many items were new, skipped, replaced or created again.
6. **URL rewrite:** `wp search-replace` for the plain URL and for the JSON-escaped form used in block attributes (`https:\/\/…`), only in the tables of the target website, GUIDs unchanged. First a dry run with `--format=count`, then a confirmation, then the replacement and `wp cache flush`.
7. **Image sizes:** before the question, the command compares the image sizes of the source with those of the target website and shows both themes if known. Then `wp media regenerate --only-missing` after a confirmation.
   - *Source:* the export has no theme field. The sizes come from the attachment metadata (`_wp_attachment_metadata`, exported with every attachment): name and the largest width and height seen per size. The metadata is a serialized PHP array from a foreign file; it is read with `unserialize()` without classes (`allowed_classes => false`) and only integers are used. The theme of the source is shown if the export names it: block themes through the taxonomy `wp_theme` of templates and global styles, additional CSS (`custom_css`) through its post name.
   - *Target:* theme and `wp_get_registered_image_subsizes()` of the target website, read in a WP-CLI subprocess with `--url` (`wp eval`), so that the theme and plugins of that website count.
   - *Comparison:* a size of the source that the target does not register is "not created on the target". For a cropped target size the dimensions must be equal; for an uncropped one the source must fit into the target box (0 = unlimited). Otherwise "different".
   - *Why it matters:* the importer downloads only the original images. Posts that link to a size variant (`bild-300x200.jpg`) of a size that the target does not create show a missing image, also after regenerating. The warning names the sizes; it is also written to `rrze.log.warning` and to the final result (`image_sizes_missing`, `image_sizes_different`).

All questions (`Continue?` before the start, cleaned copy, URL replacement, image sizes) default to yes (`[Y/n]`): Enter alone confirms, `n` declines. A "no" to a question skips only that step; a "no" to `Continue?` cancels the import. The command prints the WP-CLI command to do the step later. Without a terminal and without `--yes`, every question is answered with "no".

### Existing content and media

Importing in several steps (first posts, then pages from another export) or running an import again meets content that is already on the target website. The WordPress Importer itself recognizes existing items only by title, date and post type, also for attachments. For an existing item it still adds the post meta of the export again (`add_post_meta`, so the values are doubled), and it does not check menu items at all. `msm-import` therefore hooks into the importer (`includes/Import/ImporterHooks.php`, loaded in the import subprocess with `--require=includes/Import/importer-hooks.php`; settings through the environment variables `MSM_CLI_DUPLICATES` and `MSM_CLI_IMPORT_REPORT`). The decision is made once for the whole run, never per item. Nothing extra is stored on the imported items: the checks use only data WordPress keeps anyway. They are meant for imports run shortly after one another, while titles, slugs and files are still unchanged.

**Recognition** (`includes/Import/DuplicateFinder.php`, first match wins; items in the trash and auto drafts do not count):

| Check | Applies to | Meaning |
| --- | --- | --- |
| file name | media | `_wp_attached_file` = year/month/file name of the source URL (also as WordPress cleans the name). The importer stores the file under the same year/month and name, unless the name was taken. A different image with the same name in the same month on the target website would also match. |
| slug | other content | Same slug (`post_name`) and post type. Pages with the same slug under different parents count as the same. |
| title and date | all | Same title, date and post type (`post_exists()`, the check of the importer itself) |

**Media** that already exist are never downloaded again. In the content imported in this run, links to them (the file and its size variants such as `bild-300x200.jpg`, also with JSON-escaped slashes in block attributes) are pointed to the existing file, before the URL rewrite of step 6. Links in post meta (e.g. page builder fields) are not changed.

**Other content** that already exists, by the answer to the single question before the start (default `skip`; with `--duplicates` no question):

| Mode | Effect |
| --- | --- |
| `skip` | The existing item stays unchanged: no new post, no post meta, terms or comments from the export. |
| `replace` | The existing item is updated with the export (title, content, date, status, parent, author). Its terms are replaced by those of the export. Post meta keys that the export contains are removed first and then written from the export; other keys stay. Comments are added only if they do not exist yet (author and date). |
| `add` | The item is created again as an additional item (WordPress adds `-2` to the slug). |

Before the question the command shows how many media files and items exist, how they were found, and up to five examples. The check runs in a subprocess on the target website (`wp eval-file includes/Import/check-duplicates.php <file> --url=<target>`) and changes nothing. If it fails, the import still recognizes existing content, with the mode from `--duplicates` or `skip`.

Not covered: menu items (`nav_menu_item`) are created again on every run (the importer does not check them), and terms and authors are matched by the importer itself (by slug or login).

### What the import does not transfer

The WXR format contains posts, pages, custom post types, terms, comments, menus, post meta and authors. It does not contain site options (title, permalinks, front page), widgets, Customizer and theme settings, plugin settings, custom database tables, or users without posts. These have to be set up on the target website separately.

### Locks

`msm-import` locks per target website, not the command as a whole: imports into different websites can run at the same time, a second import into the same website is refused.

- Lock file: `locks/msm-import-site<ID>.lock`, keyed by the site ID (the same website reached through different URLs gets the same lock).
- Content (JSON): `command`, `site_id`, `site_url`, `file`, `old_url`, `pid`, `host`, `system_user`, `started`, `run_id`. A blocked run shows PID, start time, user and file of the holder and writes a warning through `rrze.log.warning`.
- The lock is taken right after the target website is found, before the summary and the first question, and is released (file removed) at the end, on cancel and before every abort.
- The lock uses `flock()`. If the process ends unexpectedly (kill, crash), the operating system releases it; a lock file left behind does not block the next run and is overwritten by it.
- `locks/` and existing lock files must be writable for the system user; the launcher checks this before the start (see [Configuration file](#configuration-file)). If opening the lock or log file still fails, the error names the reason of the operating system (e.g. `Permission denied`), the account of the process and the `setup` command. `flock()` works only on the local file system; the project must not be on a network share used by several servers at the same time.

Class `RRZE\MultisiteManager\CLI\Support\Lock` (`includes/Support/Lock.php`); reusable for other tools with their own lock name.

## Logging

Each tool writes two kinds of logs.

**Log file:** `logs/<tool>-…-<YYYYmmdd-HHMMSS>.log`, for example `logs/msm-import-site42-20261208-153000.log`. It contains the calls of the subprocesses and their complete output. Class `RRZE\MultisiteManager\CLI\Log`.

**rrze.log actions:** in the WordPress context, status, warnings and errors are also sent through the logging actions used by the Multisite Manager:

```php
do_action('rrze.log.error|warning|notice|info', string $message, array $context);
```

Class `RRZE\MultisiteManager\CLI\WpLog`. Messages start with `RRZE-MSM-CLI <tool>:` and are English. Every entry of a run carries the same `run_id`. Without a plugin listening to the actions (for example rrze-log) the calls do nothing; `--debug` shows a note in that case.

Entries of `msm-import`:

| Event | Level |
| --- | --- |
| Blocked by a running import into the same website | warning |
| Cancelled at the first confirmation | info |
| Import started / started with warnings (content types not registered, old URL differs from the export, no attachments, website flags) | notice / warning |
| Importer plugin installed or activated | notice |
| Import step finished / with failed items | info / warning |
| URL rewrite done, not needed / declined | info / warning |
| Image sizes reported errors | warning |
| Import completed / completed with problems (result and duration) | notice / warning |
| Any abort after the start | error |

Context of every entry: `run_id`, `site_id`, `site_url`, `file`, `old_url`, `system_user`, and after the start `log_file`. Validation errors before the start (missing arguments, website not found, invalid XML) are not sent, because nothing has been changed yet.

## Directory structure

| Path | Content |
| --- | --- |
| `bin/msm-cli` | Launcher for the WP-CLI commands |
| `msm-cli.php` | WP-CLI entry file: plugin header (metadata), textdomain, `WP_CLI::add_command()`. Called directly (`php msm-cli.php`), it prints a hint to `bin/msm-cli` and exits with code 1 |
| `includes/` | PHP classes in namespace `RRZE\MultisiteManager\CLI`, autoloader `includes/autoload.php` |
| `includes/Config.php` | Constants and settings, reads `config/msm-cli.ini`; independent of WordPress |
| `includes/Command/` | WP-CLI commands |
| `includes/Import/` | Import helpers: `WxrFile` (reads the export), `DuplicateFinder` (existing content), `ImporterHooks` with `importer-hooks.php` (loaded in the import subprocess), `check-duplicates.php` (check before the import) |
| `includes/Setup/` | `SetupCommand`: `bin/msm-cli setup` (runs without WordPress) |
| `includes/Support/` | General helpers (`SystemUser`: users, groups, file owners, permission checks as another user; `Lock`: lock files; `FileError`: reason of a failed file operation for error messages) |
| `scripts/` | Node build scripts, and Bash scripts if any (a Bash script calls `bin/msm-cli` instead of reading the configuration itself) |
| `config/` | `msm-cli.ini.example` (versioned), `msm-cli.ini` (server-specific, not versioned) |
| `logs/`, `locks/` | Log and lock files. Not in the repository: `bin/msm-cli setup` creates them (git-ignored). |
| `doc/` | This documentation |
| `readme.txt` | Generated by `npm run readme`; do not edit |

## Development

### Version and readme.txt

`package.json` is the single source for the version and the compatibility values. Do not change version numbers by hand.

| Command | Effect |
| --- | --- |
| `npm run dev` | Development version (`0.1.0` → `0.1.0-1` → `0.1.0-2`), then `readme.txt` |
| `npm run prod` | Patch version (`0.1.0-2` → `0.1.1`), then `readme.txt` |
| `npm run release` | Minor version (`0.1.1` → `0.2.0`), then `readme.txt` |
| `npm run version:sync` | Writes the current version to all files without changing it |
| `npm run readme` | Builds `readme.txt` only |

`scripts/build-version.js` writes the version and compatibility values to `package.json`, the header of `msm-cli.php`, `readme.txt` and the constants `VERSION`, `REQUIRES_PHP` and `REQUIRES_WP` in `includes/Config.php`. If a step fails after `package.json` was written, fix the cause and run `npm run version:sync`.

`scripts/build-readme.js` builds `readme.txt` from `package.json` and lists the tools automatically:

- WP-CLI commands from every `WP_CLI::add_command('<name>', Class::class)` in `msm-cli.php`, with description, options and examples from the docblock of the class's `__invoke()` method (the same source as `wp help`),
- Bash scripts from every `scripts/*.sh`, with the comment block at the top of the file.

### Adding a WP-CLI command

1. Create a class in `includes/Command/` in namespace `RRZE\MultisiteManager\CLI\Command` with an `__invoke()` method. Put the WP-CLI documentation (`## OPTIONS`, `## EXAMPLES`) in the docblock of `__invoke()`; WP-CLI ignores the class docblock for invokable classes.
2. Register it in `msm-cli.php` with `\WP_CLI::add_command('<name>', Command\<Class>::class);`.
3. Put settings and defaults in `Config`.
4. Use `WpLog` for status and errors in the WordPress context and `Log` for the log file.
5. Make console texts translatable with `__()`/`_n()` and the textdomain `rrze-msm-cli`.
6. Run `npm run dev`.

### Code conventions

- Namespace `RRZE\MultisiteManager\CLI`; the tools are meant to connect to the Multisite Manager later.
- Code style as in the Multisite Manager: K&R braces, methods in camelCase.
- Every PHP file starts with `PHP_SAPI === 'cli' || exit;`. Exception: `msm-cli.php` uses `return`, so that a request is not ended if WordPress ever loads the file as a plugin.
- Translations are loaded from `languages/rrze-msm-cli-<locale>.mo` if the file exists. There is no translation yet.
