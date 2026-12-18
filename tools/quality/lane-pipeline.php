<?php

declare(strict_types=1);

/*
 * Instruction lane `pipeline` (KaririCode Specification 4.8.1 §13.4,
 * SPEC-001 §16, ADR-028): a pipeline of 1,000 commands through the
 * client, with a recorded transport in place of the server. Devkit passes
 * the number of passes in $argv[1] and counts the instructions of one
 * steady pass; the handshake falls in the warm-up pass. A pass admits each
 * command, looks up in the catalog whether it blocks and whether it only
 * reads, encodes the batch, parses the 1,000 replies and adds them up:
 * 500 strings of 10 bytes and the integers of 500 `INCR`.
 */

use KaririCode\Redis\Client;
use KaririCode\Redis\Configuration\ClientConfig;
use KaririCode\Redis\Core\Connection\RecordedTransport;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Endpoint;

require __DIR__ . '/../../vendor/autoload.php';

$commands = [];
$replies = '';
for ($index = 0; $index < 1_000; ++$index) {
    if ($index % 2 === 0) {
        $commands[] = Command::of('GET', 'session:' . $index);
        $replies .= sprintf("$10\r\nvalue-%04d\r\n", $index);
    } else {
        $commands[] = Command::of('INCR', 'hits:' . $index);
        $replies .= ':' . $index . "\r\n";
    }
}

$passes = max(1, (int) ($argv[1] ?? 1));
$handshake = "%1\r\n+proto\r\n:3\r\n+OK\r\n+OK\r\n";
$transport = new RecordedTransport(incoming: [$handshake, ...array_fill(0, $passes, $replies)]);
$client = new Client(new ClientConfig(Endpoint::tcp('127.0.0.1')), static fn(): RecordedTransport => $transport);
$total = 0;

for ($pass = 0; $pass < $passes; ++$pass) {
    foreach ($client->pipeline(...$commands)->values() as $value) {
        $total += match (true) {
            is_int($value) => $value,
            is_string($value) => strlen($value),
            default => 0,
        };
    }
}

// Each pass reads 500 strings of 10 bytes and the odd integers from 1 to 999, which add up to 250,000.
if ($total !== 255_000 * $passes) {
    fwrite(STDERR, "pipeline: a lane total is off\n");
    exit(1);
}
