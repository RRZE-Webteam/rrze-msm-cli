/* eslint-disable no-console */
'use strict';

var fs = require('fs');
var path = require('path');

function readJson(filePath) {
    var raw = fs.readFileSync(filePath, 'utf8');
    return JSON.parse(raw);
}

function writeJson(filePath, obj) {
    var out = JSON.stringify(obj, null, 2) + '\n';
    fs.writeFileSync(filePath, out, 'utf8');
}

function parseSemver(version) {
    var m = version.match(/^(\d+)\.(\d+)\.(\d+)(?:-([0-9A-Za-z.-]+))?$/);
    if (!m) {
        throw new Error('Invalid semver: ' + version);
    }

    return {
        major: parseInt(m[1], 10),
        minor: parseInt(m[2], 10),
        patch: parseInt(m[3], 10),
        prerelease: m[4] || ''
    };
}

function formatSemver(v) {
    var base = String(v.major) + '.' + String(v.minor) + '.' + String(v.patch);
    if (v.prerelease) {
        return base + '-' + v.prerelease;
    }
    return base;
}

function bumpDev(version) {
    var v = parseSemver(version);

    if (!v.prerelease) {
        v.prerelease = '1';
        return formatSemver(v);
    }

    var m = v.prerelease.match(/^(\d+)$/);
    if (!m) {
        v.prerelease = '1';
        return formatSemver(v);
    }

    var n = parseInt(m[1], 10);
    v.prerelease = String(n + 1);

    return formatSemver(v);
}

function bumpProd(version) {
    var v = parseSemver(version);

    v.prerelease = '';
    v.patch = v.patch + 1;

    return formatSemver(v);
}

function bumpRelease(version) {
    var v = parseSemver(version);

    v.prerelease = '';
    v.minor = v.minor + 1;
    v.patch = 0;

    return formatSemver(v);
}

function replaceInFile(filePath, replacer) {
    var content = fs.readFileSync(filePath, 'utf8');
    var updated = replacer(content);

    if (updated !== content) {
        fs.writeFileSync(filePath, updated, 'utf8');
    }
}

function setReadmeTxtVersion(pluginRoot, newVersion) {
    var filePath = path.join(pluginRoot, 'readme.txt');
    var replacements = 0;

    if (!fs.existsSync(filePath)) {
        return;
    }

    replaceInFile(filePath, function replaceReadmeVersion(content) {
        content = content.replace(
            /^(Stable tag:\s*)(.+)$/m,
            function replaceStableTag(match, p1) {
                replacements++;
                return p1 + newVersion;
            }
        );

        content = content.replace(
            /^(Version:\s*)(.+)$/m,
            function replaceVersion(match, p1) {
                replacements++;
                return p1 + newVersion;
            }
        );

        return content;
    });

    if (replacements === 0) {
        throw new Error('No version field found in readme.txt');
    }
}

function setPluginVersion(pluginRoot, pkg, newVersion) {
    if (!pkg.main || typeof pkg.main !== 'string') {
        throw new Error('package.json has no valid "main" entry');
    }

    var filePath = path.join(pluginRoot, pkg.main);
    var replacements = 0;

    if (!fs.existsSync(filePath)) {
        throw new Error('Plugin main file not found: ' + filePath);
    }

    replaceInFile(filePath, function replacePluginVersion(content) {
        content = content.replace(
            /^(\s*\*\s*Version:\s*)(.+)$/m,
            function replaceHeaderVersion(match, p1) {
                replacements++;
                return p1 + newVersion;
            }
        );

        return content;
    });

    if (replacements === 0) {
        throw new Error('No plugin header version field found in ' + pkg.main);
    }
}

function getPluginUri(pkg) {
    var repository = pkg.repository && typeof pkg.repository === 'object' ? pkg.repository : {};
    var url = typeof repository.url === 'string' ? repository.url.trim() : '';

    // The header expects a web URL, not a clone URL such as git+https://….git.
    url = url.replace(/^git\+/, '').replace(/\.git$/, '');

    if (!/^https:\/\//.test(url)) {
        return '';
    }

    return url;
}

function setPluginUri(pluginRoot, pkg) {
    var pluginUri = getPluginUri(pkg);
    var filePath = '';
    var valueColumn = 0;
    var replacements = 0;

    if (pluginUri === '') {
        return;
    }

    if (!pkg.main || typeof pkg.main !== 'string') {
        throw new Error('package.json has no valid "main" entry');
    }

    filePath = path.join(pluginRoot, pkg.main);

    if (!fs.existsSync(filePath)) {
        throw new Error('Plugin main file not found: ' + filePath);
    }

    replaceInFile(filePath, function replacePluginUri(content) {
        var versionLine = content.match(/^([ \t]*\*[ \t]*Version:[ \t]*)\S/m);

        // Align the value with the other header fields.
        valueColumn = versionLine ? versionLine[1].length : 0;

        return content.replace(
            /^([ \t]*\*[ \t]*Plugin URI:)[ \t]*(.*)$/m,
            function replaceHeaderPluginUri(match, p1) {
                var padding = ' ';

                if (valueColumn > p1.length + 1) {
                    padding = ' '.repeat(valueColumn - p1.length);
                }

                replacements++;
                return p1 + padding + pluginUri;
            }
        );
    });

    if (replacements === 0) {
        throw new Error('No Plugin URI field found in the plugin header of ' + pkg.main);
    }
}

function setPluginCompatibility(pluginRoot, pkg) {
    if (!pkg.main || typeof pkg.main !== 'string') {
        throw new Error('package.json has no valid "main" entry');
    }

    var compatibility = pkg.compatibility;
    var filePath = path.join(pluginRoot, pkg.main);

    if (!compatibility || typeof compatibility !== 'object') {
        return;
    }

    if (!fs.existsSync(filePath)) {
        throw new Error('Plugin main file not found: ' + filePath);
    }

    replaceInFile(filePath, function replacePluginCompatibility(content) {
        var updated = content;

        if (typeof compatibility.phprequires === 'string' && compatibility.phprequires.trim() !== '') {
            updated = updated.replace(
                /^( \* Requires PHP:\s*)(.+)$/m,
                function replacePhpRequirement(match, p1) {
                    return p1 + compatibility.phprequires.trim();
                }
            );
        }

        if (typeof compatibility.wprequires === 'string' && compatibility.wprequires.trim() !== '') {
            updated = updated.replace(
                /^( \* Requires at least:\s*)(.+)$/m,
                function replaceWpRequirement(match, p1) {
                    return p1 + compatibility.wprequires.trim();
                }
            );
        }

        return updated;
    });
}

// Updates the constants VERSION, REQUIRES_PHP and REQUIRES_WP in
// includes/Config.php (class RRZE\MultisiteManager\CLI\Config).
function setConfigConstants(pluginRoot, pkg, newVersion) {
    var compatibility = pkg.compatibility && typeof pkg.compatibility === 'object' ? pkg.compatibility : {};
    var filePath = path.join(pluginRoot, 'includes', 'Config.php');
    var values = {
        VERSION: newVersion,
        REQUIRES_PHP: typeof compatibility.phprequires === 'string' ? compatibility.phprequires.trim() : '',
        REQUIRES_WP: typeof compatibility.wprequires === 'string' ? compatibility.wprequires.trim() : ''
    };
    var missing = [];

    if (!fs.existsSync(filePath)) {
        throw new Error('Config file not found: ' + filePath);
    }

    replaceInFile(filePath, function replaceConfigConstants(content) {
        Object.keys(values).forEach(function replaceConstant(name) {
            var pattern = new RegExp("(public\\s+const\\s+" + name + "\\s*=\\s*')[^']*(';)");
            var found = false;

            if (values[name] === '') {
                return;
            }

            content = content.replace(pattern, function replaceValue(match, p1, p2) {
                found = true;
                return p1 + values[name] + p2;
            });

            if (!found) {
                missing.push(name);
            }
        });

        return content;
    });

    if (missing.length > 0) {
        throw new Error('Constant(s) ' + missing.join(', ') + ' not found in includes/Config.php');
    }
}

function formatPoRevisionDate(date) {
    function pad(number) {
        return String(number).padStart(2, '0');
    }

    return date.getUTCFullYear()
        + '-'
        + pad(date.getUTCMonth() + 1)
        + '-'
        + pad(date.getUTCDate())
        + ' '
        + pad(date.getUTCHours())
        + ':'
        + pad(date.getUTCMinutes())
        + '+0000';
}

function shouldReplacePoRevisionDate(value) {
    var trimmed = value.trim();

    return trimmed === ''
        || trimmed === 'YEAR-MO-DA HO:MI+ZONE'
        || trimmed === 'YEAR-MO-DA HO:MI+0000';
}

function getPotContactMetadata(pkg) {
    var author = pkg.author && typeof pkg.author === 'object' ? pkg.author : {};
    var repository = pkg.repository && typeof pkg.repository === 'object' ? pkg.repository : {};
    var authorValue = typeof author.name === 'string' ? author.name.trim() : '';
    var authorUrl = typeof author.url === 'string' ? author.url.trim() : '';
    var issuesUrl = typeof repository.issues === 'string' ? repository.issues.trim() : '';
    var supportEmail = pkg.supports && typeof pkg.supports.email === 'string' ? pkg.supports.email.trim() : '';
    var emailMatch = authorValue.match(/<([^>]+)>/);
    var authorEmail = supportEmail || (emailMatch ? emailMatch[1].trim() : '');
    var authorName = authorValue.replace(/\s*<[^>]+>\s*/, '').trim();
    var translator = authorName;

    if (authorEmail !== '') {
        translator += ' <' + authorEmail + '>';
    }

    return {
        authorName: authorName,
        reportBugsTo: issuesUrl || (authorEmail !== '' ? 'mailto:' + authorEmail : authorUrl),
        translator: translator
    };
}

function setPotMetadata(pluginRoot, pkg, newVersion) {
    var textdomain = typeof pkg.textdomain === 'string' && pkg.textdomain.trim() !== ''
        ? pkg.textdomain.trim()
        : String(pkg.name || '').trim();
    var title = typeof pkg.title === 'string' && pkg.title.trim() !== ''
        ? pkg.title.trim()
        : String(pkg.name || '').trim();
    var filePath = path.join(pluginRoot, 'languages', textdomain + '.pot');
    var replacements = 0;
    var buildDate = new Date();
    var revisionDate = formatPoRevisionDate(buildDate);
    var contact = getPotContactMetadata(pkg);
    var license = typeof pkg.license === 'string' ? pkg.license.trim() : '';

    if (textdomain === '' || title === '' || !fs.existsSync(filePath)) {
        return;
    }

    replaceInFile(filePath, function replacePotMetadata(content) {
        if (contact.authorName !== '') {
            content = content.replace(
                /^# Copyright \(C\) .*$/m,
                '# Copyright (C) ' + buildDate.getUTCFullYear() + ' ' + contact.authorName
            );
        }

        if (license !== '') {
            content = content.replace(
                /^# This file is distributed under the .*\.$/m,
                '# This file is distributed under the ' + license + '.'
            );
        }

        content = content.replace(
            /("Project-Id-Version:\s*)[^\\]*(\\n")/,
            function replaceProjectIdVersion(match, p1, p2) {
                replacements++;
                return p1 + title + ' ' + newVersion + p2;
            }
        );

        if (contact.reportBugsTo !== '') {
            content = content.replace(
                /("Report-Msgid-Bugs-To:\s*)[^\\]*(\\n")/,
                function replaceReportBugsTo(match, p1, p2) {
                    replacements++;
                    return p1 + contact.reportBugsTo + p2;
                }
            );
        }

        if (contact.translator !== '') {
            content = content.replace(
                /("Last-Translator:\s*)[^\\]*(\\n")/,
                function replaceLastTranslator(match, p1, p2) {
                    replacements++;
                    return p1 + contact.translator + p2;
                }
            );
            content = content.replace(
                /("Language-Team:\s*)[^\\]*(\\n")/,
                function replaceLanguageTeam(match, p1, p2) {
                    replacements++;
                    return p1 + contact.translator + p2;
                }
            );
        }

        content = content.replace(
            /("PO-Revision-Date:\s*)([^\\]*)(\\n")/,
            function replacePoRevisionDate(match, p1, value, p2) {
                if (!shouldReplacePoRevisionDate(value)) {
                    return match;
                }

                replacements++;
                return p1 + revisionDate + p2;
            }
        );

        return content;
    });

    if (replacements === 0) {
        throw new Error('No Project-Id-Version or PO-Revision-Date field found in ' + filePath);
    }
}

function getNextVersion(mode, currentVersion) {
    if (mode === 'dev') {
        return bumpDev(currentVersion);
    }

    if (mode === 'prod') {
        return bumpProd(currentVersion);
    }

    if (mode === 'release') {
        return bumpRelease(currentVersion);
    }

    throw new Error('Unsupported mode: ' + mode);
}

function main() {
    var mode = process.argv[2];
    if (mode !== 'dev' && mode !== 'prod' && mode !== 'release' && mode !== 'sync') {
        console.error('Usage: node scripts/build-version.js dev|prod|release|sync');
        process.exit(1);
    }

    var pluginRoot = process.cwd();
    var packagePath = path.join(pluginRoot, 'package.json');
    var pkg = readJson(packagePath);

    if (!pkg.version || typeof pkg.version !== 'string') {
        throw new Error('package.json has no valid version');
    }

    var current = pkg.version;
    var next = mode === 'sync' ? current : getNextVersion(mode, current);

    if (mode !== 'sync') {
        pkg.version = next;
        writeJson(packagePath, pkg);
    }

    setReadmeTxtVersion(pluginRoot, next);
    setPluginVersion(pluginRoot, pkg, next);
    setPluginUri(pluginRoot, pkg);
    setPluginCompatibility(pluginRoot, pkg);
    setConfigConstants(pluginRoot, pkg, next);
    setPotMetadata(pluginRoot, pkg, next);

    if (mode === 'sync') {
        console.log('Version metadata synchronized: ' + current);
    } else {
        console.log('Version bumped (' + mode + '): ' + current + ' -> ' + next);
    }
}

main();
