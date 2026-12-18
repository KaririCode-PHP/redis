<?php

declare(strict_types=1);

/*
 * Instruction lane `encoder` (KaririCode Specification 4.8.1 §13.4,
 * SPEC-001 §16, ADR-028): the commands a request writes. Devkit passes
 * the number of passes in $argv[1] and counts the instructions of one
 * steady pass. A pass builds 1,000 commands, a third each of `SET` with
 * an expiry, `HSET` with integers and `ZADD` with a float score, and
 * encodes them as one pipeline writes them.
 */

use KaririCode\Redis\Core\Protocol\Encoder;
use KaririCode\Redis\ValueObject\Command;

require __DIR__ . '/../../vendor/autoload.php';

$encoder = new Encoder();
$passes = max(1, (int) ($argv[1] ?? 1));
$bytes = 0;

for ($pass = 0; $pass < $passes; ++$pass) {
    $commands = [];
    for ($index = 0; $index < 1_000; ++$index) {
        $commands[] = match ($index % 3) {
            0 => Command::of('SET', 'session:' . $index, 'value-' . $index, 'EX', 1_800),
            1 => Command::of('HSET', 'user:' . $index, 'visits', $index, 'plan', 'pro'),
            default => Command::of('ZADD', 'board', $index * 1.5, 'member-' . $index),
        };
    }

    $bytes += strlen($encoder->encodeAll(...$commands));
}

// The bytes of one pass, counted when the lane was written; a change of the wire format changes them.
if ($bytes !== 61_201 * $passes) {
    fwrite(STDERR, "encoder: a lane total is off\n");
    exit(1);
}
