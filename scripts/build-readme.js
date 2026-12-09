'use strict';

/*
 * Builds readme.txt from package.json, based on scripts/build-readme.js of
 * rrze-multisite-manager.
 *
 * In addition to the metadata, readme.txt lists the tools of this project,
 * so new tools appear without editing this script:
 *
 * - WP-CLI commands: every WP_CLI::add_command('<name>', Class::class) in the
 *   main file (package.json "main"). Description and options come from the
 *   docblock of the class's __invoke() method (WP-CLI format).
 * - Bash scripts: every scripts/*.sh. Description from the comment block at
 *   the top of the file (first line with the file name is skipped).
 */

var fs = require('fs');
var path = require('path');

// Namespace of the PHP classes, mapped to includes/ (see includes/autoload.php).
var PHP_NAMESPACE = 'RRZE\\MultisiteManager\\CLI\\';
var PHP_CLASS_DIR = 'includes';
var SCRIPT_DIR = 'scripts';

function readJson(filePath) {
    var raw = fs.readFileSync(filePath, 'utf8');
    return JSON.parse(raw);
}

function isNonEmptyString(value) {
    return typeof value === 'string' && value.trim() !== '';
}

function getString(obj, key, fallback) {
    if (!obj || typeof obj !== 'object') {
        return fallback;
    }

    if (!Object.prototype.hasOwnProperty.call(obj, key)) {
        return fallback;
    }

    if (!isNonEmptyString(obj[key])) {
        return fallback;
    }

    return obj[key].trim();
}

function getCsv(value) {
    if (Array.isArray(value)) {
        return value.join(', ');
    }

    if (isNonEmptyString(value)) {
        return value.trim();
    }

    return '';
}

// ---------------------------------------------------------------------------
// WP-CLI commands
// ---------------------------------------------------------------------------

// Reads the namespace of a PHP file.
function getPhpNamespace(content) {
    var m = content.match(/^\s*namespace\s+([^;\s]+)\s*;/m);
    return m ? m[1] : '';
}

// Resolves a class name as written in the main file to a file in includes/.
function resolveClassFile(root, className, currentNamespace) {
    var fqcn = className.replace(/^\\/, '');

    if (className.charAt(0) !== '\\' && currentNamespace !== '') {
        fqcn = currentNamespace + '\\' + fqcn;
    }

    if (fqcn.indexOf(PHP_NAMESPACE) !== 0) {
        return '';
    }

    return path.join(root, PHP_CLASS_DIR, fqcn.substring(PHP_NAMESPACE.length).split('\\').join(path.sep) + '.php');
}

// Returns the lines of the docblock directly above __invoke(), without the
// leading " * ".
function getInvokeDocLines(content) {
    var m = content.match(/\/\*\*([\s\S]*?)\*\/\s*public\s+function\s+__invoke\s*\(/);
    var lines;

    if (!m) {
        return [];
    }

    // Use only the last docblock before __invoke().
    lines = m[1].split('/**').pop().split('\n');

    return lines.map(function stripDocPrefix(line) {
        return line.replace(/^\s*\*( ?)/, '').replace(/\s+$/, '');
    });
}

// Splits WP-CLI docblock lines into description, options and examples.
function parseWpCliDoc(lines) {
    var doc = {
        shortdesc: '',
        longdesc: [],
        options: [],
        examples: []
    };
    var section = 'desc';
    var option = null;
    var inYaml = false;

    lines.forEach(function parseLine(line) {
        var heading = line.match(/^##\s+(.+)$/);

        if (heading) {
            section = heading[1].trim().toUpperCase();
            option = null;
            return;
        }

        if (section === 'desc') {
            if (doc.shortdesc === '' && line.trim() !== '') {
                doc.shortdesc = line.trim();
            } else if (doc.shortdesc !== '') {
                doc.longdesc.push(line);
            }
            return;
        }

        if (section === 'OPTIONS') {
            if (line.trim() === '---') {
                inYaml = !inYaml;
                return;
            }
            if (inYaml) {
                var def = line.match(/^\s*default:\s*(.+)$/);
                if (def && option) {
                    option.default = def[1].trim();
                }
                return;
            }
            if (/^\s*[[<-]/.test(line)) {
                option = { synopsis: line.trim(), description: '', default: '' };
                doc.options.push(option);
                return;
            }
            if (option && /^\s*:\s*/.test(line)) {
                option.description = line.replace(/^\s*:\s*/, '').trim();
            }
            return;
        }

        if (section === 'EXAMPLES') {
            doc.examples.push(line);
        }
    });

    doc.longdesc = trimBlankLines(doc.longdesc);
    doc.examples = trimBlankLines(doc.examples);

    return doc;
}

function trimBlankLines(lines) {
    var start = 0;
    var end = lines.length;

    while (start < end && lines[start].trim() === '') {
        start++;
    }
    while (end > start && lines[end - 1].trim() === '') {
        end--;
    }

    return lines.slice(start, end);
}

function getWpCliCommands(root, pkg) {
    var mainFile = path.join(root, getString(pkg, 'main', ''));
    var content;
    var namespace;
    var pattern = /WP_CLI::add_command\(\s*'([^']+)'\s*,\s*([\\\w]+)::class/g;
    var commands = [];
    var m;

    if (!fs.existsSync(mainFile) || !fs.statSync(mainFile).isFile()) {
        return commands;
    }

    content = fs.readFileSync(mainFile, 'utf8');
    namespace = getPhpNamespace(content);

    while ((m = pattern.exec(content)) !== null) {
        var classFile = resolveClassFile(root, m[2], namespace);
        var doc = { shortdesc: '', longdesc: [], options: [], examples: [] };

        if (classFile === '' || !fs.existsSync(classFile)) {
            throw new Error('Class file for command "' + m[1] + '" not found: ' + m[2]);
        }

        doc = parseWpCliDoc(getInvokeDocLines(fs.readFileSync(classFile, 'utf8')));
        commands.push({ name: m[1], doc: doc });
    }

    return commands;
}

function formatCommands(commands) {
    var out = [];

    commands.forEach(function formatCommand(command) {
        var doc = command.doc;

        out.push('= wp ' + command.name + ' =');
        out.push('');
        if (doc.shortdesc) {
            out.push(doc.shortdesc);
            out.push('');
        }
        if (doc.longdesc.length > 0) {
            out = out.concat(doc.longdesc);
            out.push('');
        }
        if (doc.options.length > 0) {
            out.push('Options:');
            out.push('');
            doc.options.forEach(function formatOption(option) {
                var line = '* `' + option.synopsis + '`';
                if (option.description) {
                    line += ': ' + option.description;
                }
                if (option.default) {
                    line += ' Default: ' + option.default + '.';
                }
                out.push(line);
            });
            out.push('');
        }
        if (doc.examples.length > 0) {
            out.push('Examples:');
            out.push('');
            out = out.concat(doc.examples);
            out.push('');
        }
        out.push('Help: `bin/msm-cli help ' + command.name + '`');
        out.push('');
    });

    return out;
}

// ---------------------------------------------------------------------------
// Bash scripts
// ---------------------------------------------------------------------------

function getBashScripts(root) {
    var dir = path.join(root, SCRIPT_DIR);
    var scripts = [];

    if (!fs.existsSync(dir)) {
        return scripts;
    }

    fs.readdirSync(dir).sort().forEach(function readScript(name) {
        var file = path.join(dir, name);
        var lines;
        var description = [];

        if (!/\.sh$/.test(name) || !fs.statSync(file).isFile()) {
            return;
        }

        lines = fs.readFileSync(file, 'utf8').split('\n');
        if (lines.length > 0 && /^#!/.test(lines[0])) {
            lines.shift();
        }

        for (var i = 0; i < lines.length; i++) {
            if (!/^#/.test(lines[i])) {
                break;
            }
            var text = lines[i].replace(/^#\s?/, '');
            if (text.trim() === name) {
                continue;
            }
            description.push(text);
        }

        scripts.push({ name: name, description: trimBlankLines(description) });
    });

    return scripts;
}

function formatBashScripts(scripts) {
    var out = [];

    scripts.forEach(function formatScript(script) {
        out.push('= ' + SCRIPT_DIR + '/' + script.name + ' =');
        out.push('');
        if (script.description.length > 0) {
            out = out.concat(script.description);
            out.push('');
        }
    });

    return out;
}

// ---------------------------------------------------------------------------
// readme.txt
// ---------------------------------------------------------------------------

function buildReadme(pkg, root) {
    var authorObj = pkg.author && typeof pkg.author === 'object' ? pkg.author : {};
    var repository = pkg.repository && typeof pkg.repository === 'object' ? pkg.repository : {};
    var compatibility = pkg.compatibility && typeof pkg.compatibility === 'object' ? pkg.compatibility : {};

    var pluginName = getString(pkg, 'title', getString(pkg, 'name', 'RRZE Plugin'));
    var version = getString(pkg, 'version', '0.0.0');
    var description = getString(pkg, 'description', '');

    var author = getString(authorObj, 'name', '');
    var authorUri = getString(authorObj, 'url', '');

    var license = getString(pkg, 'license', '');
    var licenseUri = getString(pkg, 'licenseurl', '');
    var textDomain = getString(pkg, 'textdomain', '');

    var githubURL = getString(repository, 'url', '');
    var githubIssue = getString(repository, 'issues', '');

    var requiresAtLeast = getString(compatibility, 'wprequires', '');
    var requiresPHP = getString(compatibility, 'phprequires', '');
    var testedUpTo = getString(compatibility, 'wptestedup', '');

    var tags = getCsv(pkg.tags);

    var commands = getWpCliCommands(root, pkg);
    var scripts = getBashScripts(root);

    var out = [];

    out.push('=== Plugin Name: ' + pluginName + ' ===');
    out.push('Version: ' + version);
    out.push('Plugin URI: ' + githubURL);
    out.push('GitHub Issue URL: ' + githubIssue);
    out.push('Author: ' + author);
    out.push('Author URI: ' + authorUri);
    out.push('Licence: ' + license);
    out.push('Licence URI: ' + licenseUri);

    if (requiresAtLeast) {
        out.push('Requires at least: ' + requiresAtLeast);
    }
    if (testedUpTo) {
        out.push('Tested up to: ' + testedUpTo);
    }
    if (requiresPHP) {
        out.push('Requires PHP: ' + requiresPHP);
    }
    if (textDomain) {
        out.push('Text Domain: ' + textDomain);
    }
    if (tags) {
        out.push('Tags: ' + tags);
    }

    out.push('');
    out.push('== Description ==');
    out.push('');
    out.push(description);
    out.push('');

    out.push('== Usage ==');
    out.push('');
    out.push('The WP-CLI commands are called through the launcher `bin/msm-cli`. It finds');
    out.push('WP-CLI and the WordPress directory (`--path=<dir>` or `WP_PATH` in');
    out.push('`config/msm-cli.ini`, see `config/msm-cli.ini.example`) and loads the commands.');
    out.push('');
    out.push('    bin/msm-cli [--path=<wordpress>] <command> [<arguments>]');
    out.push('');
    out.push('Create or check the configuration and the permissions first:');
    out.push('');
    out.push('    bin/msm-cli setup');
    out.push('');
    out.push('It proposes the WordPress directory, WP-CLI, system user and group, writes');
    out.push('`config/msm-cli.ini` after confirmation and checks that the system user can');
    out.push('read it and write to `logs/` and `locks/`. Options: `bin/msm-cli setup --help`.');
    out.push('');

    if (commands.length > 0) {
        out.push('== WP-CLI Commands ==');
        out.push('');
        out = out.concat(formatCommands(commands));
    }

    if (scripts.length > 0) {
        out.push('== Scripts ==');
        out.push('');
        out = out.concat(formatBashScripts(scripts));
    }

    return trimBlankLines(out).join('\n') + '\n';
}

function main() {
    var root = process.cwd();
    var pkgPath = path.join(root, 'package.json');
    var pkg = readJson(pkgPath);

    var readme = buildReadme(pkg, root);
    var outPath = path.join(root, 'readme.txt');

    fs.writeFileSync(outPath, readme, 'utf8');
    console.log('readme.txt written.');
}

main();
