=== Plugin Name: RRZE Multisite Manager CLI ===
Version: 1.0.1
Plugin URI: https://github.com/RRZE-Webteam/rrze-msm-cli
GitHub Issue URL: https://github.com/RRZE-Webteam/rrze-msm-cli/issues
Author: RRZE-Webteam <webmaster@fau.de>
Author URI: https://www.wp.rrze.fau.de
Licence: GNU General Public License v3
Licence URI: http://www.gnu.org/licenses/gpl-3.0.html
Requires at least: 6.9.4
Tested up to: 7.2.0
Requires PHP: 8.3
Text Domain: rrze-msm-cli
Tags: WP-CLI, WordPress, Multisite, RRZE, FAU

== Description ==

Console and cron tools for the RRZE Multisite Manager: WP-CLI commands and scripts that run on the WordPress multisite server.

== Usage ==

The WP-CLI commands are called through the launcher `bin/msm-cli`. It finds
WP-CLI and the WordPress directory (`--path=<dir>` or `WP_PATH` in
`config/msm-cli.ini`, see `config/msm-cli.ini.example`) and loads the commands.

    bin/msm-cli [--path=<wordpress>] <command> [<arguments>]

Create or check the configuration and the permissions first:

    bin/msm-cli setup

It proposes the WordPress directory, WP-CLI, system user and group, writes
`config/msm-cli.ini` after confirmation and checks that the system user can
read it and write to `logs/` and `locks/`. Options: `bin/msm-cli setup --help`.

== WP-CLI Commands ==

= wp msm-import =

Imports a WordPress export file (WXR) into an existing website of the multisite.

Steps: check the target website and the export file, show a summary,
import with the WordPress Importer (attachments are downloaded from the
source website), replace the old URL with the URL of the target website
(only in the tables of the target website, with dry run and confirmation)
and create missing image sizes.

Options:

* `[<file>]`: WordPress export file (WXR/XML).
* `[--site=<site>]`: Target website: site ID or URL. The website must already exist.
* `[--old-url=<url>]`: URL of the source website. After the import it is replaced with the URL of the target website.
* `[--authors=<authors>]`: Assignment of authors: create, skip or path to a mapping CSV file. Default: create.
* `[--duplicates=<mode>]`: What to do with content that already exists on the target website (e.g. from an earlier import): skip, replace or add. Without this option the command asks if it finds such content; without a terminal it skips. Media files already in the media library are always reused and never downloaded again.
* `[--search=<term>]`: List websites whose domain or path contains the term, then exit.
* `[--skip-url-rewrite]`: Do not replace the old URL after the import.
* `[--skip-regenerate]`: Do not create missing image sizes after the import.
* `[--strip-control-chars]`: If the export file contains control characters that are not allowed in XML (e.g. from pasted terminal output), import a cleaned copy without asking. The original file stays unchanged.
* `[--ignore-owner]`: Run even if the process user or group differs from the owner of the uploads directory. Only needed when the command is called with wp directly instead of through bin/msm-cli.
* `[--yes]`: Answer all questions with yes (for runs without a terminal).

Examples:

    # Find the target website
    $ wp msm-import --search=institut

    # Import into website 42
    $ wp msm-import /tmp/export.xml --site=42 --old-url=https://alt.example.org/unterseite

    # Import by URL without questions
    $ wp msm-import /tmp/export.xml --site=https://www.example.org/neu --old-url=https://alt.example.org --yes

Help: `bin/msm-cli help msm-import`

= wp msm-status =

Shows the most important data of the WordPress installation.

Shows WordPress, server, network and database data, the status of the
RRZE Multisite Manager with its latest metrics, and the status of
rrze-msm-cli (configuration, running imports). If the Multisite
Manager is missing or not network-activated, a recommendation follows.

Read-only: the command starts no metric run and changes nothing. The
metrics of the Multisite Manager are the ones of its last completed
run.

Options:

* `[--format=<format>]`: Output format. Default: text.

Examples:

    # Overview
    $ wp msm-status

    # For monitoring scripts
    $ wp msm-status --format=json

Help: `bin/msm-cli help msm-status`
