# Developer guide

How rrze-msm-cli is built and how to extend it. For setup and use, see the [user guide](user-guide.md).

## Contents

- [Architecture](#architecture)
- [Launcher](#launcher)
- [Configuration](#configuration)
- [Setup command](#setup-command)
- [msm-status](#msm-status)
- [msm-import](#msm-import)
- [Locks](#locks)
- [Logging](#logging)
- [Directory structure](#directory-structure)
- [Development](#development)

## Architecture

The project is not a WordPress plugin. The WP-CLI commands are loaded with `--require=msm-cli.php` only when they are called. `msm-cli.php` carries a plugin header for metadata only; it registers the commands with `WP_CLI::add_command()` and loads translations if a `.mo` file exists. Called directly (`php msm-cli.php`), it prints a hint to `bin/msm-cli` and exits with code 1. If WordPress ever loads it as a plugin, it returns without doing anything.

| Component | Version | Source of the value |
| --- | --- | --- |
| PHP | 8.3 or newer | `compatibility.phprequires` in `package.json` |
| WordPress | 6.9.4 or newer, multisite | `compatibility.wprequires` in `package.json` |
| WP-CLI | developed against 2.11 | — |
| Node.js / npm | only for development (version and `readme.txt`) | — |

## Launcher

`bin/msm-cli` is a PHP script that runs without WordPress:

1. checks the PHP version against `Config::REQUIRES_PHP`,
2. dispatches `setup` to `Setup\SetupCommand` before the configuration is loaded,
3. finds WP-CLI (`WP_CLI`, then `Config::WP_CLI_CANDIDATES`),
4. takes the WordPress directory from `--path`, otherwise from `WP_PATH`, then `Config::WP_PATH_CANDIDATES` (currently empty),
5. determines the system user and group (see the [user guide](user-guide.md#system-user-and-group)),
6. checks as that user and group that the configuration file is readable (`SystemUser::canAccess()`, i.e. `sudo -u <user> -g <group> -- test -r <file>`), and before writing commands (`msm-import` without `--search`) that `logs/`, `locks/` and every `locks/*.lock` are writable,
7. starts `wp --path=<wordpress> --require=<project>/msm-cli.php <arguments>` with the WordPress directory as working directory and passes on its exit code.

WP-CLI runs in the WordPress directory because some servers call WP-CLI through a wrapper script that ignores `--path` and only accepts the WordPress directory as current directory. Therefore `absolutePathArgs()` makes relative paths absolute before the start: arguments after the command name and values of `--option=value` that name an existing file or directory relative to the current directory (e.g. the export file, `--authors=<file>`, `--path=<dir>`). `WP_PATH` is resolved with `realpath()` as well. Subprocesses of `msm-import` inherit the working directory.

With a user or group switch the command is `sudo -u <user> -g <group> -- env MSM_CLI_LAUNCHER=1 MSM_CONFIG_FILE=<absolute path> <php> <wp-cli> …`, because sudo resets the environment. Without a switch the variables are set with `putenv()`. `--allow-root` is added for root. The PHP extension `posix` is required for the user check.

`MSM_CLI_LAUNCHER=1` tells `msm-import` that the launcher has already chosen the user, so its own owner check is skipped. `MSM_CLI_DEBUG=1` prints the final command line and the working directory to stderr.

## Configuration

`includes/Config.php` (`RRZE\MultisiteManager\CLI\Config`) holds the constants and defaults and reads `config/msm-cli.ini` with `parse_ini_file()`; it does not depend on WordPress. Comments in the INI file start with `;`, so that a Bash script could parse the same file; Bash scripts must never `source` it.

| Constant | Meaning |
| --- | --- |
| `VERSION`, `REQUIRES_PHP`, `REQUIRES_WP` | Maintained by `scripts/build-version.js`, do not edit |
| `TEXTDOMAIN`, `LANGUAGES_DIR` | `rrze-msm-cli`, `languages/` |
| `CONFIG_FILE`, `LOG_DIR`, `LOCK_DIR` | Paths relative to the project |
| `WP_CLI_CANDIDATES`, `WP_PATH_CANDIDATES` | Search lists for WP-CLI and WordPress |
| `WP_SYSTEM_USER`, `WP_SYSTEM_GROUP` | Defaults `www-data` |
| `UPLOADS_DIR` | Uploads directory relative to WordPress, for the owner check |
| `IMPORT_PHP_INI` | PHP settings of the import subprocess (`memory_limit`) |
| `IMPORTER_PLUGIN`, `IMPORT_DEFAULT_AUTHORS` | `wordpress-importer`, `create` |
| `SITE_SEARCH_LIMIT` | Maximum number of hits of `--search` |

An explicitly given file (constructor parameter or `MSM_CONFIG_FILE`) that does not exist is an error; only the default file may be missing (`isFileLoaded()` reports which case applies).

## Setup command

`includes/Setup/SetupCommand.php`, not translatable, runs without WordPress. The user-visible steps are in the [user guide](user-guide.md#setup-command). Notes on the implementation:

- WordPress directory: also `Config::WP_PATH_CANDIDATES`. `wp-config.php` is searched in the directory and one level above, for `define('MULTISITE', true)`.
- WP-CLI version: the first line of `--version` output that starts with `WP-CLI` (deprecation notices may come first).
- Writing: comments come from the existing file or from `msm-cli.ini.example`. Values must not contain `"` or line breaks.
- Permission checks run through `SystemUser::canRunAs()` first (sudo runs `true`); if sudo refuses or would ask for a password, the checks are skipped and reported. `proc_open` is called with `@` so that a refused sudo does not print PHP warnings.
- `wp-cli.yml`: setup has no YAML parser. It detects an existing entry in `wp-cli.yml` and `wp-cli.local.yml` by text, appends a block `require:\n  - '<project>/msm-cli.php'` only to a file without its own `require:` key, and otherwise prints the line. Loading `msm-cli.php` through `wp-cli.yml` and through the launcher's `--require` at the same time is harmless.
- Exit code 1 if any problem was found; a missing `wp-cli.yml` entry is not a problem, an entry that cannot be written is.

## msm-status

`includes/Command/StatusCommand.php`, read-only.

- Database size: sum of `data_length + index_length` from `information_schema.tables` for tables with the base prefix.
- The Multisite Manager is found by its text domain `rrze-multisite-manager` in the plugin headers, so another folder name works.
- Metrics come from `RRZE\MultisiteManager\Metrics\DashboardMetricsHistoryStore::getCurrentSnapshots()`, which reads the central table `rrze_msm_analysis_dashboard_metrics`. `MetricsService::getDashboardData()` is deliberately not used, because it may schedule a new metric run.
- Run state and scheduling come from the network options `rrze_msm_dashboard_metrics_scheduling_enabled`, `rrze_msm_dashboard_metrics_batch_state`, `…_batch_offset` and `…_batch_total` (see `doc/runtime-state.md` of the Multisite Manager).
- If the class is missing (for example WP-CLI with `--skip-plugins`, or an incompatible version) or reading fails, a warning appears and the other sections are still shown.
- Running imports: `locks/*.lock` are read; a process counts as running if `posix_kill($pid, 0)` succeeds or fails with `EPERM` (process of another user) on the same host.

## msm-import

`includes/Command/ImportCommand.php`. The WP-CLI documentation is in the docblock of `__invoke()`. User view: [user guide](user-guide.md#command-msm-import).

### Target website and export file

- The website is resolved by ID or by exact domain and path. Unlike `get_site_by_path()` there is no fallback to a parent website.
- `Import\WxrFile` reads the export with `XMLReader` as a stream, with `LIBXML_NONET` and without `LIBXML_NOENT` (no network, no external entities). `analyze()` returns version, base URLs, number of items, post types, image sizes and theme hints; `items()` yields the fields of each item that the duplicate check needs.
- Control characters: XML 1.0 forbids 0x00–0x08, 0x0B, 0x0C and 0x0E–0x1F everywhere, CDATA included; libxml reports them as "Input is not proper UTF-8". `WxrFile::findControlCharacters()` scans line by line; `writeWithoutControlCharacters()` writes the copy (`fopen` mode `x`, removed on error) as `sys_get_temp_dir()/msm-import-<name>-<pid>.xml`. The copy is removed after the import, on cancel, in `fail()` and in the destructor. Tab, line feed and carriage return stay. The log file and `rrze.log.notice` record number, kinds and lines.
- Post types of the target website are read in a WP-CLI subprocess with `--url` (`post-type list`), because plugins active only on the target website are not loaded in the current process.

### Owner check

Without the launcher (`MSM_CLI_LAUNCHER` not set), `checkProcessOwner()` compares the process user and group with the owner and group of `wp_upload_dir()['basedir']` and stops if they differ. Skipped with `--ignore-owner`, without the posix extension, or if the uploads directory does not exist.

### Import subprocess

`runImport()` runs `wp import <file> --url=<target> --authors=<…> --skip=image_resize --require=includes/Import/importer-hooks.php` through `streamWp()`:

- The subprocess gets its own PHP settings (`-d` from `Config::IMPORT_PHP_INI`) and the global options `--path`, `--user` and `--allow-root` of the current run.
- Every line of output goes to the log file. `classifyOutputLine()` sorts it for the console: progress (`-- 303 of 779` of `wp import`, `3/120 ` of `wp media regenerate`), `failed` (`Failed to import`), `skipped` (`… already exists.`), `php` (`(PHP )?(Warning|Notice|Deprecated|Strict Standards): … on line N`, log only), `important` (`Warning:`, `Error:`, `Success:`, `Fatal error`). In a terminal the progress is one line redrawn with `\r\033[K` (also after every message); without a terminal one line per 10 %.
- On a non-zero exit code the last ten lines are shown.

### Existing content and media

The WordPress Importer (checked against its source, `src/class-wp-import.php`, version 0.9.x) recognizes existing items only with `post_exists(title, '', post_date, post_type)` plus the filter `wp_import_existing_post`, also for attachments. For an existing item it still processes terms, comments (deduplicated with `comment_exists()`) and post meta with `add_post_meta()`, which doubles the values. It does not check menu items. A downloaded file gets a unique name with `wp_unique_filename()` (`bild-1.jpg`).

`msm-import` adds three parts. None of them stores data on the items.

**`Import\DuplicateFinder`** (needs WordPress, current website = target): `find($item)` returns `['id' => …, 'by' => …]` or null. Checks, first match wins:

1. attachments: `file`, `_wp_attached_file` equal to `YYYY/MM/name` of the source URL (as is and as `sanitize_file_name(rawurldecode(name))`),
2. other types: `slug`, same `post_name` and post type,
3. all: `title_date`, `post_exists()` with title, date and type.

The lookup tables (posts without trash, auto drafts and revisions; `_wp_attached_file`) are read once with one query each.

**`includes/Import/check-duplicates.php`**, run before the question with `wp eval-file … <file> --url=<target>` (`checkDuplicates()`): counts matches with `DuplicateFinder` over `WxrFile::items()`, skipping `nav_menu_item` and auto drafts, and prints JSON on the last line (`content`, `content_by`, `media`, `media_by`, `examples`). It changes nothing. If it fails, the import still runs with the mode from `--duplicates` or `skip`.

**`Import\ImporterHooks`**, registered by `includes/Import/importer-hooks.php` (loaded with `--require` in the import subprocess, hooks added on `after_wp_load`). Settings come from environment variables that `runImport()` sets with `putenv()` and removes afterwards: `MSM_CLI_DUPLICATES` (`skip|replace|add`) and `MSM_CLI_IMPORT_REPORT` (path of the JSON report). The mode applies to the whole run.

| Hook | Use |
| --- | --- |
| `wp_import_existing_post` | `DuplicateFinder::find()`. Attachment found: return its ID (no download) and remember the URL pairs. Other content: `skip` returns the ID, `replace` and `add` return 0. A trashed match of the importer's own check is ignored (returns 0). |
| `wp_import_post_data_processed` | `replace`: sets `ID` to the existing post and removes `import_id`, so that `wp_insert_post()` updates it |
| `wp_import_insert_post` | Counts new and replaced items, remembers the post IDs of this run |
| `add_attachment` (core) | Counts downloaded attachments; the importer has no action of its own after inserting an attachment |
| `wp_import_post_terms` | `skip` and reused media: empty list. `replace`: unchanged (the importer sets terms without appending, so they are replaced) |
| `wp_import_post_comments` | `skip` and reused media: empty list. `replace`: without comments that `comment_exists()` finds on this post |
| `wp_import_post_meta` | `skip` and reused media: empty list. `replace`: deletes the existing values of every key in the list first |
| `import_end` | Points links to reused media in the posts of this run to the existing files, then writes the report |

Link replacement: for each reused attachment the pairs are the full URL and the stub `<dir>/<name>-` (size variants; `-scaled` removed), both also with JSON-escaped slashes. They are applied longest first with `UPDATE … SET post_content = REPLACE(post_content, …) WHERE ID IN (<posts of this run>)`, then `clean_post_cache()`. This runs before the URL rewrite of `msm-import`.

`reportDuplicates()` reads the report and adds `media_new`, `media_reused`, `content_new`, `content_skipped`, `content_replaced`, `content_added_again` and `urls_remapped` to the result.

### URL rewrite

`wp search-replace <old> <new> --url=<target> --skip-columns=guid --format=count` for the plain URL and for the JSON-escaped form (`https:\/\/…`) used in block attributes, first with `--dry-run`, then for real after a confirmation, then `wp cache flush`. GUIDs stay unchanged.

### Image sizes

- Source: `WxrFile` reads `_wp_attachment_metadata` of every attachment, a serialized PHP array from a foreign file, with `unserialize(…, ['allowed_classes' => false, 'max_depth' => 8])` and uses only integers: per size name the largest width and height and the number of attachments. Theme hints: `<category domain="wp_theme" nicename="…">` of templates and global styles, and `post_name` of `custom_css`.
- Target: `wp eval` with `--url` returns `get_stylesheet()`, the theme name and `wp_get_registered_image_subsizes()` as JSON on the last line.
- Comparison (`compareImageSizes()`): a source size the target does not register is missing. For a cropped target size width and height must be equal; for an uncropped one the source must fit into the target box (0 = unlimited). Missing and different sizes go to `rrze.log.warning` and to the result (`image_sizes_missing`, `image_sizes_different`).
- Then `wp media regenerate --only-missing --url=<target>`.

### Questions

`confirm($question, $defaultYes)` prints `[Y/n]` or `[y/n]`; all questions of `msm-import` use the default yes. `choose()` offers several choices with a default (Enter). With `--yes` both return yes or the default; without a terminal `confirm()` returns no and `choose()` the default. Unlike `WP_CLI::confirm()`, a "no" does not end the command.

## Locks

`Support\Lock` (`includes/Support/Lock.php`), reusable with another lock name.

- `msm-import` locks per target website: `locks/msm-import-site<ID>.lock`, keyed by the site ID, so the same website reached through different URLs gets the same lock.
- Content (JSON): `command`, `site_id`, `site_url`, `file`, `old_url`, `pid`, `host`, `system_user`, `started`, `run_id`. A blocked run shows the holder and writes `rrze.log.warning`.
- Taken right after the target website is found, released (file removed) at the end, on cancel and before every abort.
- Uses `flock()`. On an unexpected end the operating system releases it; a lock file left behind does not block the next run. `flock()` works only on a local file system; the project must not be on a network share used by several servers at the same time.
- Errors when opening the lock or log file name the reason of the operating system (`Support\FileError::reason()`), the account of the process and the `setup` command.

## Logging

**Log file:** `RRZE\MultisiteManager\CLI\Log`, `logs/<tool>-…-<YYYYmmdd-HHMMSS>.log`. Contains the calls of the subprocesses and their complete output.

**rrze.log actions:** `RRZE\MultisiteManager\CLI\WpLog` sends status, warnings and errors through the logging actions used by the Multisite Manager:

```php
do_action('rrze.log.error|warning|notice|info', string $message, array $context);
```

Messages start with `RRZE-MSM-CLI <tool>:` and are English. Every entry of a run carries the same `run_id`. Without a plugin listening to the actions (for example rrze-log) the calls do nothing; `--debug` shows a note in that case.

Entries of `msm-import`:

| Event | Level |
| --- | --- |
| Blocked by a running import into the same website | warning |
| Cancelled at the first confirmation | info |
| Import started / started with warnings (content types not registered, old URL differs from the export, no attachments, website flags) | notice / warning |
| Control characters removed | notice |
| Importer plugin installed or activated | notice |
| Check for existing content failed | warning |
| Import step finished / with failed items | info / warning |
| URL rewrite done, not needed / declined | info / warning |
| Image sizes of the source differ from the target website | warning |
| Image sizes reported errors | warning |
| Import completed / completed with problems (result and duration) | notice / warning |
| Any abort after the start | error |

Context of every entry: `run_id`, `site_id`, `site_url`, `file`, `old_url`, `system_user`, and after the start `log_file`; the start entry also has `authors`, `duplicates`, `items`, `post_types` and `source_url`. Validation errors before the start (missing arguments, website not found, invalid XML) are not sent, because nothing has been changed yet.

## Directory structure

| Path | Content |
| --- | --- |
| `bin/msm-cli` | Launcher |
| `msm-cli.php` | WP-CLI entry file: plugin header (metadata), textdomain, `WP_CLI::add_command()` |
| `includes/` | PHP classes in namespace `RRZE\MultisiteManager\CLI`, autoloader `includes/autoload.php` |
| `includes/Config.php` | Constants and settings, reads `config/msm-cli.ini`; independent of WordPress |
| `includes/Log.php`, `includes/WpLog.php` | Log file and rrze.log actions |
| `includes/Command/` | WP-CLI commands (`ImportCommand`, `StatusCommand`) |
| `includes/Import/` | `WxrFile` (reads the export), `DuplicateFinder` (existing content), `ImporterHooks` with `importer-hooks.php` (import subprocess), `check-duplicates.php` (check before the import) |
| `includes/Setup/` | `SetupCommand`: `bin/msm-cli setup` (runs without WordPress) |
| `includes/Support/` | `SystemUser` (users, groups, file owners, permission checks as another user), `Lock` (lock files), `FileError` (reason of a failed file operation) |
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
| `npm run version:sync` | Writes the version from `package.json` to all files without changing it |
| `npm run readme` | Builds `readme.txt` only |

Versions follow SemVer with a hyphen before the development number (`1.0.0-3`). `scripts/build-version.js` writes the version and compatibility values to `package.json`, the header of `msm-cli.php`, `readme.txt` and the constants `VERSION`, `REQUIRES_PHP` and `REQUIRES_WP` in `includes/Config.php`. `version:sync` does not check the value. If a step fails after `package.json` was written, fix the cause and run `npm run version:sync`.

`scripts/build-readme.js` builds `readme.txt` from `package.json` and lists the tools automatically:

- WP-CLI commands from every `WP_CLI::add_command('<name>', Class::class)` in `msm-cli.php`, with description, options and examples from the docblock of the class's `__invoke()` method (the same source as `wp help`),
- Bash scripts from every `scripts/*.sh`, with the comment block at the top of the file.

### Adding a WP-CLI command

1. Create a class in `includes/Command/` in namespace `RRZE\MultisiteManager\CLI\Command` with an `__invoke()` method. Put the WP-CLI documentation (`## OPTIONS`, `## EXAMPLES`) in the docblock of `__invoke()`; WP-CLI ignores the class docblock for invokable classes.
2. Register it in `msm-cli.php` with `\WP_CLI::add_command('<name>', Command\<Class>::class);`.
3. Put settings and defaults in `Config`.
4. Use `WpLog` for status and errors in the WordPress context and `Log` for the log file.
5. Write console texts in English and make them translatable with `__()`/`_n()` and the textdomain `rrze-msm-cli`. The launcher and `setup` are not translatable.
6. Document it in the [user guide](user-guide.md) and here.
7. Run `npm run dev`.

### Code conventions

- Namespace `RRZE\MultisiteManager\CLI`; the tools are meant to connect to the Multisite Manager later.
- Code style as in the Multisite Manager: K&R braces, methods in camelCase.
- Every PHP file starts with `PHP_SAPI === 'cli' || exit;`. Exception: `msm-cli.php` uses `return`, so that a request is not ended if WordPress ever loads the file as a plugin.
- Translations would be loaded from `languages/rrze-msm-cli-<locale>.mo`. There is none on purpose: the console output stays English (a `.mo` file would make the language depend on the target website). Revisit if rrze-msm-cli produces texts for customers.
