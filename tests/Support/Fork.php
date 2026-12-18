<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use Closure;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Throwable;

/**
 * Runs a step in a child process made by `fork()`, for the scenarios that
 * need one (SPEC-001 §15, S08). The child writes what the step returned, or
 * what it threw, to a file and ends itself with SIGKILL, so neither PHPUnit's
 * shutdown nor any destructor runs twice; the parent waits for it and reads
 * the file.
 */
final class Fork
{
    /** Skips the test when the extensions that fork and signal are missing. */
    public static function requireExtensions(): void
    {
        if (!extension_loaded('pcntl') || !extension_loaded('posix')) {
            Assert::markTestSkipped('ext-pcntl and ext-posix run the child process.');
        }
    }

    /** @param Closure(): string $step */
    public static function run(Closure $step): string
    {
        self::requireExtensions();
        $file = tempnam(sys_get_temp_dir(), 'kariricode-redis-fork-');
        if ($file === false) {
            throw new RuntimeException('Cannot make the file the child writes to.');
        }

        $child = pcntl_fork();
        if ($child === -1) {
            throw new RuntimeException('fork() failed.');
        }

        if ($child === 0) {
            try {
                file_put_contents($file, $step());
            } catch (Throwable $thrown) {
                file_put_contents($file, 'the child failed: ' . $thrown::class . ': ' . $thrown->getMessage());
            }

            posix_kill(posix_getpid(), SIGKILL);
        }

        pcntl_waitpid($child, $status);
        $result = (string) file_get_contents($file);
        unlink($file);

        return $result;
    }
}
