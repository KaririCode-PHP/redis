<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\ValueObject;

use KaririCode\Redis\ValueObject\HashFields;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** A hash's fields keep their names as strings, the ones PHP would turn into integers included (ADR-004). */
#[CoversClass(HashFields::class)]
final class HashFieldsTest extends TestCase
{
    private const array NAMES = ['7', '07', '-0', '-7', '9223372036854775808', 'name', ''];

    #[Test]
    public function keepsEveryNameAsTheStringTheServerSent(): void
    {
        $fields = HashFields::fromPairs(array_merge(...array_map(static fn(string $name): array => [$name, 'v' . $name], self::NAMES)));

        self::assertSame(self::NAMES, $fields->names());
        self::assertSame(array_map(static fn(string $name): string => 'v' . $name, self::NAMES), $fields->values());
        self::assertCount(count(self::NAMES), $fields);

        $iterated = [];
        foreach ($fields as $name => $value) {
            $iterated[] = [$name, $value];
        }

        self::assertSame(array_map(static fn(string $name): array => [$name, 'v' . $name], self::NAMES), $iterated, 'each name a string in the server\'s order');
    }

    #[Test]
    public function findsAFieldByItsName(): void
    {
        $fields = HashFields::fromPairs(['7', 'seven', '07', 'oh-seven']);

        self::assertSame('seven', $fields->get('7'));
        self::assertSame('oh-seven', $fields->get('07'));
        self::assertNull($fields->get('007'));
        self::assertTrue($fields->has('7'));
        self::assertFalse($fields->has('007'));
    }

    #[Test]
    public function holdsNothingForAnEmptyHashAndDropsANameWithoutItsValue(): void
    {
        self::assertSame([[], [], 0], [HashFields::fromPairs([])->names(), HashFields::fromPairs([])->values(), count(HashFields::fromPairs([]))]);
        self::assertSame(['a'], HashFields::fromPairs(['a', '1', 'b'])->names());
    }

    #[Test]
    public function tellsAnEmptyValueFromAMissingField(): void
    {
        $fields = HashFields::fromPairs(['empty', '']);

        self::assertSame('', $fields->get('empty'));
        self::assertTrue($fields->has('empty'));
        self::assertNull($fields->get('missing'));
    }
}
