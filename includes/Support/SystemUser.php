<?php

namespace RRZE\MultisiteManager\CLI\Support;

PHP_SAPI === 'cli' || exit;

/**
 * System users, groups and file owners. Needs the PHP extension posix;
 * without it isSupported() is false and the other methods return null.
 */
class SystemUser {
    public static function isSupported(): bool {
        return function_exists('posix_geteuid') && function_exists('posix_getpwuid') && function_exists('posix_getpwnam')
            && function_exists('posix_getegid') && function_exists('posix_getgrgid') && function_exists('posix_getgrnam');
    }

    /**
     * Name of the effective user of this process.
     */
    public static function current(): ?string {
        if (!self::isSupported()) {
            return null;
        }

        $user = posix_getpwuid(posix_geteuid());

        return is_array($user) ? (string)$user['name'] : null;
    }

    /**
     * Name of the owner of a file or directory, or the numeric UID if no
     * user with that UID exists.
     */
    public static function ownerOf(string $path): ?string {
        if (!self::isSupported() || !file_exists($path)) {
            return null;
        }

        $uid = @fileowner($path);
        if ($uid === false) {
            return null;
        }

        $user = posix_getpwuid($uid);

        return is_array($user) ? (string)$user['name'] : (string)$uid;
    }

    public static function exists(string $name): bool {
        return self::isSupported() && $name !== '' && posix_getpwnam($name) !== false;
    }

    /**
     * Name of the effective group of this process.
     */
    public static function currentGroup(): ?string {
        if (!self::isSupported()) {
            return null;
        }

        $group = posix_getgrgid(posix_getegid());

        return is_array($group) ? (string)$group['name'] : null;
    }

    /**
     * Name of the group of a file or directory, or the numeric GID if no
     * group with that GID exists.
     */
    public static function groupOf(string $path): ?string {
        if (!self::isSupported() || !file_exists($path)) {
            return null;
        }

        $gid = @filegroup($path);
        if ($gid === false) {
            return null;
        }

        $group = posix_getgrgid($gid);

        return is_array($group) ? (string)$group['name'] : (string)$gid;
    }

    public static function groupExists(string $name): bool {
        return self::isSupported() && $name !== '' && posix_getgrnam($name) !== false;
    }

    /**
     * Command prefix to run a command as the given user and group: empty if
     * the process already runs as both, otherwise sudo. Always names the
     * group: without -g, sudo would use the primary group of the user.
     *
     * @return string[]
     */
    public static function sudoPrefix(string $user, string $group): array {
        if ($user === self::current() && $group === self::currentGroup()) {
            return [];
        }

        return ['sudo', '-u', $user, '-g', $group, '--'];
    }

    /**
     * True if the process can run commands as the given user and group
     * (directly or via sudo).
     */
    public static function canRunAs(string $user, string $group): bool {
        $process = @proc_open(array_merge(self::sudoPrefix($user, $group), ['true']), [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);

        return is_resource($process) && proc_close($process) === 0;
    }

    /**
     * Runs "test -<flag> <path>" for each flag as the given user and group,
     * so the real permissions apply (including ACLs and parent
     * directories). False if a test fails or sudo refuses the user or group.
     *
     * @param string[] $flags Flags of test(1), e.g. ['r'] or ['d', 'w', 'x'].
     */
    public static function canAccess(string $user, string $group, string $path, array $flags): bool {
        $prefix = self::sudoPrefix($user, $group);
        $command = $prefix;
        foreach ($flags as $index => $flag) {
            if ($index > 0) {
                $command[] = '-a';
            }
            $command[] = '-' . $flag;
            $command[] = $path;
        }
        array_splice($command, count($prefix), 0, ['test']);

        $process = @proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);

        return is_resource($process) && proc_close($process) === 0;
    }
}
