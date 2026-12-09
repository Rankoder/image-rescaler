<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * Runs an action as www-data when the tests run as root (the dev container), so a file without permission bits
 * is really unreadable there. Any other process is already unprivileged and runs the action as it is.
 */
final class AsUnprivilegedUser
{
    /**
     * @template T
     * @param callable(): T $action
     * @return T
     */
    public static function run(callable $action): mixed
    {
        if (posix_geteuid() !== 0) {
            return $action();
        }

        $user = posix_getpwnam('www-data');
        if ($user === false) {
            throw new RuntimeException('There is no www-data user to run the action as.');
        }

        posix_setegid($user['gid']);
        posix_seteuid($user['uid']);
        try {
            return $action();
        } finally {
            posix_seteuid(0);
            posix_setegid(0);
        }
    }
}
