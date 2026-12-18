<?php

declare(strict_types=1);

/*
 * Instruction lane `hash-slot` (KaririCode Specification 4.8.1 §13.4,
 * SPEC-001 §16, ADR-028): the slot a cluster client finds for the key of
 * each command. Devkit passes the number of passes in $argv[1] and counts
 * the instructions of one steady pass. A pass finds the slot of 10,000
 * keys, half of them with a hash tag, and adds them up.
 */

use KaririCode\Redis\Core\Catalog\HashSlot;

require __DIR__ . '/../../vendor/autoload.php';

$keys = [];
for ($index = 0; $index < 10_000; ++$index) {
    $keys[] = $index % 2 === 0 ? 'session:' . $index : '{user:' . ($index % 97) . '}:cart:' . $index;
}

$passes = max(1, (int) ($argv[1] ?? 1));
$slots = 0;

for ($pass = 0; $pass < $passes; ++$pass) {
    foreach ($keys as $key) {
        $slots += HashSlot::of($key);
    }
}

// The sum of the slots of one pass, counted when the lane was written; CRC16 and hash tags fix it.
if ($slots !== 84_010_600 * $passes) {
    fwrite(STDERR, "hash-slot: a lane total is off\n");
    exit(1);
}
