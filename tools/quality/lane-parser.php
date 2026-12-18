<?php

declare(strict_types=1);

/*
 * Instruction lane `parser` (KaririCode Specification 4.8.1 §13.4,
 * SPEC-001 §16, ADR-028): the replies a busy request reads, fed as a
 * socket delivers them, in reads of 8 KiB. Devkit passes the number of
 * passes in $argv[1] and counts the instructions of one steady pass. A
 * pass reads, with a new parser, a list of 1,000 strings, a map of 100
 * fields, 100 doubles, 100 integers and a list of 100 pairs, and counts
 * the elements it decoded.
 */

use KaririCode\Redis\Core\Protocol\Parser;

require __DIR__ . '/../../vendor/autoload.php';

$replies = "*1000\r\n";
for ($index = 0; $index < 1_000; ++$index) {
    $replies .= sprintf("$10\r\nvalue-%04d\r\n", $index);
}

$replies .= "%100\r\n";
for ($index = 0; $index < 100; ++$index) {
    $replies .= sprintf("$9\r\nfield-%03d\r\n$5\r\nv-%03d\r\n", $index, $index);
}

$replies .= str_repeat(",3.141592653589793\r\n", 100) . str_repeat(":1797598304\r\n", 100);
$replies .= "*100\r\n" . str_repeat("*2\r\n$3\r\nkey\r\n,2.5\r\n", 100);
$reads = str_split($replies, 8_192);

$passes = max(1, (int) ($argv[1] ?? 1));
$elements = 0;

for ($pass = 0; $pass < $passes; ++$pass) {
    $parser = new Parser();
    foreach ($reads as $read) {
        $parser->feed($read);
        while (($frame = $parser->next()) !== null) {
            $elements += is_countable($frame->value) ? count($frame->value) : 1;
        }
    }
}

// Each pass decodes 1,000 strings, 100 pairs of the map, 100 doubles, 100 integers and 100 pairs.
if ($elements !== 1_400 * $passes) {
    fwrite(STDERR, "parser: a lane total is off\n");
    exit(1);
}
