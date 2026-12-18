<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Catalog;

use KaririCode\Redis\Core\Catalog\BlockTime;
use KaririCode\Redis\Core\Catalog\CommandCatalog;
use KaririCode\Redis\Enum\ServerFamily;
use KaririCode\Redis\ValueObject\Command;
use KaririCode\Redis\ValueObject\Deadline;
use KaririCode\Redis\ValueObject\Key;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The block time of each blocking command (ADR-009), read where the
 * official argument schemas put it, in the unit the schema gives.
 */
#[CoversClass(BlockTime::class)]
final class BlockTimeTest extends TestCase
{
    private const string SOURCES = __DIR__ . '/../../../../build/sources';

    /** @return iterable<string, array{Command, int|null}> */
    public static function commands(): iterable
    {
        yield 'BLPOP, seconds last' => [Command::of('BLPOP', 'a', 'b', 30), 30_000];
        yield 'BRPOP, a fraction' => [Command::of('BRPOP', 'a', 0.25), 250];
        yield 'BZPOPMIN, a decimal string' => [Command::of('BZPOPMIN', 'a', '1.5'), 1_500];
        yield 'BZPOPMAX, a thousandth rounded up' => [Command::of('BZPOPMAX', 'a', 0.0001), 1];
        yield 'BRPOPLPUSH' => [Command::of('BRPOPLPUSH', 'a', 'b', 2), 2_000];
        yield 'BLMOVE' => [Command::of('BLMOVE', 'a', 'b', 'LEFT', 'RIGHT', 3), 3_000];
        yield 'BLMOVEM, before its options' => [Command::of('BLMOVEM', 'a', 'b', 'LEFT', 'RIGHT', 4, 'COUNT', 9, 'BULK'), 4_000];
        yield 'BZMOVE, before COUNT' => [Command::of('BZMOVE', 'a', 'b', 'MIN', 5, 'COUNT', 9), 5_000];
        yield 'BLMPOP, first' => [Command::of('BLMPOP', 6, 2, 'a', 'b', 'LEFT', 'COUNT', 9), 6_000];
        yield 'BZMPOP, first' => [Command::of('BZMPOP', 7, 1, 'a', 'MAX'), 7_000];
        yield 'WAIT, milliseconds' => [Command::of('WAIT', 1, 800), 800];
        yield 'WAITAOF, milliseconds' => [Command::of('WAITAOF', 1, 0, 900), 900];
        yield 'XREAD BLOCK' => [Command::of('XREAD', 'COUNT', 10, 'BLOCK', 500, 'STREAMS', 'a', '$'), 500];
        yield 'XREAD block lower case' => [Command::of('XREAD', 'block', '250', 'streams', 'a', '$'), 250];
        yield 'XREAD without BLOCK' => [Command::of('XREAD', 'STREAMS', 'a', '0'), null];
        yield 'XREAD with a stream named BLOCK' => [Command::of('XREAD', 'STREAMS', 'BLOCK', '1'), null];
        yield 'XREADGROUP BLOCK' => [Command::of('XREADGROUP', 'GROUP', 'g', 'c', 'BLOCK', 700, 'NOACK', 'STREAMS', 'a', '>'), 700];
        yield 'XREADGROUP with a group named BLOCK' => [Command::of('XREADGROUP', 'GROUP', 'BLOCK', 'c', 'STREAMS', 'a', '>'), null];
        yield 'XREADGROUP with a consumer named BLOCK' => [Command::of('XREADGROUP', 'GROUP', 'g', 'BLOCK', 'STREAMS', 'a', '>'), null];
        yield 'XREADGROUP with a consumer named BLOCK that blocks' => [Command::of('XREADGROUP', 'GROUP', 'g', 'BLOCK', 'BLOCK', 700, 'STREAMS', 'a', '>'), 700];
        yield 'BLOCK without its value' => [Command::of('XREAD', 'BLOCK'), null];
        yield 'XREAD with neither BLOCK nor STREAMS' => [Command::of('XREAD', 'COUNT', 10), null];
        yield 'zero: without end' => [Command::of('BLPOP', 'a', 0), 0];
        yield 'WAIT zero' => [Command::of('WAIT', 0, 0), 0];
        yield 'not a number' => [Command::of('BLPOP', 'a', 'soon'), null];
        yield 'negative seconds' => [Command::of('BLPOP', 'a', -1), null];
        yield 'negative milliseconds' => [Command::of('WAIT', 1, -1), null];
        yield 'milliseconds as a decimal' => [Command::of('WAIT', 1, '1.5'), null];
        yield 'infinite seconds' => [Command::of('BLPOP', 'a', INF), null];
        yield 'a marked key where the timeout goes' => [Command::of('BLPOP', Key::of('a')), null];
        yield 'no arguments' => [Command::of('BLPOP'), null];
        yield 'too few for WAIT' => [Command::of('WAIT', 1), null];
        yield 'past the longest budget' => [Command::of('BLPOP', 'a', 1e15), Deadline::LONGEST_MS];
        yield 'past the longest budget, in milliseconds' => [Command::of('WAIT', 1, '99999999999999999999999'), Deadline::LONGEST_MS];
        yield 'a command that does not block' => [Command::of('GET', 'a'), null];
    }

    #[Test]
    #[DataProvider('commands')]
    public function readsTheBlockTimeWhereTheSchemaPutsIt(Command $command, ?int $milliseconds): void
    {
        self::assertSame($milliseconds, (new BlockTime())->of($command));
    }

    #[Test]
    public function knowsEveryCommandACatalogFlagsBlocking(): void
    {
        $catalog = new CommandCatalog();
        $known = self::rules();

        foreach ([ServerFamily::Redis, ServerFamily::Valkey] as $family) {
            foreach ($catalog->names($family) as $name) {
                if ($catalog->find($name, $family)?->isBlocking() === true) {
                    self::assertArrayHasKey($name, $known, $family->name . ' flags ' . $name . ' BLOCKING');
                }
            }
        }
    }

    #[Test]
    public function putsEachTimeoutWhereTheOfficialSchemaDoes(): void
    {
        if (!is_dir(self::SOURCES . '/redis/src/commands')) {
            self::markTestSkipped('tools/catalog/fetch.sh puts the pinned sources in build/sources.');
        }

        foreach (self::rules() as $name => [$table, $index]) {
            $arguments = self::schema($name);
            if ($table === 'BLOCK_OPTION_FROM') {
                $tokens = array_column($arguments, 'token');
                self::assertContains('BLOCK', $tokens, $name);
                self::assertContains('STREAMS', $tokens, $name);

                continue;
            }

            $position = $index === -1 ? array_key_last($arguments) : $index;
            self::assertIsInt($position, $name);
            self::assertSame('timeout', $arguments[$position]['name'] ?? null, $name);
            self::assertSame($table === 'SECONDS_AT' ? 'double' : 'integer', $arguments[$position]['type'] ?? null, $name . ': the unit');
            foreach (array_slice(array: $arguments, offset: 0, length: $position) as $before) {
                self::assertTrue($index === -1 || !isset($before['multiple']) && !isset($before['optional']), $name . ': one word before the timeout');
            }
        }
    }

    /**
     * Every rule, read from the private tables: name => [table, index].
     *
     * @return array<string, array{string, int}>
     */
    private static function rules(): array
    {
        $type = new \ReflectionClass(BlockTime::class);
        $rules = [];
        foreach (['SECONDS_AT', 'MILLISECONDS_AT', 'BLOCK_OPTION_FROM'] as $table) {
            $entries = $type->getConstant($table);
            self::assertIsArray($entries);
            foreach ($entries as $name => $index) {
                self::assertIsString($name);
                self::assertIsInt($index);
                $rules[$name] = [$table, $index];
            }
        }

        return $rules;
    }

    /** @return list<array<mixed>> the top-level arguments of a command in the first source that has it */
    private static function schema(string $name): array
    {
        foreach (['redis', 'valkey'] as $server) {
            $file = self::SOURCES . '/' . $server . '/src/commands/' . strtolower($name) . '.json';
            if (is_file($file)) {
                $document = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
                self::assertIsArray($document);
                $command = $document[$name] ?? null;
                self::assertIsArray($command, $name);
                $arguments = $command['arguments'] ?? [];
                self::assertIsArray($arguments);

                return array_values(array_filter($arguments, is_array(...)));
            }
        }

        self::fail('no source describes ' . $name);
    }
}
