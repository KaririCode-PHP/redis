<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Runs a script in a PHP process whose tracing JIT is on, as a worker may run
 * the client. The JIT cannot be switched on in a running process. It compiles
 * a method after 127 calls, so a script calls it more often than that.
 */
final class TracingJit
{
    private const array OPTIONS = [
        'opcache.enable_cli=1',
        'opcache.jit=tracing',
        'opcache.jit_buffer_size=16M',
        'opcache.file_update_protection=0',
        'pcov.enabled=0',
        'xdebug.mode=off',
        'max_execution_time=20',
    ];

    /** What the script writes; the autoloader is loaded before it. */
    public static function output(string $script): string
    {
        $command = [PHP_BINARY];
        foreach (self::OPTIONS as $option) {
            array_push($command, '-d', $option);
        }
        array_push($command, '-r', 'require $argv[1]; ' . $script, dirname(__DIR__, 2) . '/vendor/autoload.php');

        $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
        Assert::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        return $output;
    }
}
