<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Unit\Core\Catalog;

use KaririCode\Redis\Core\Catalog\HashSlot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Key slots as the Redis Cluster specification defines them: CRC16 XMODEM
 * of the key or of its hash tag, modulo 16384, with the specification's own
 * reference values and hash tag examples.
 */
#[CoversClass(HashSlot::class)]
final class HashSlotTest extends TestCase
{
    #[Test]
    public function matchesTheReferenceOutputOfTheSpecification(): void
    {
        self::assertSame(0x31C3, HashSlot::crc16('123456789'));
        self::assertSame(0, HashSlot::crc16(''));
    }

    /** The table equals the bitwise CRC16-CCITT (XMODEM) computation, polynomial 0x1021. */
    #[Test]
    public function computesTheSameCrcAsTheBitwiseAlgorithm(): void
    {
        $samples = ['a', 'foo', 'user:1000', "\x00\xff\x80", str_repeat('k', 300), random_bytes(64)];
        foreach (range(0, 255) as $byte) {
            $samples[] = chr($byte);
        }

        foreach ($samples as $sample) {
            self::assertSame(self::bitwiseCrc16($sample), HashSlot::crc16($sample), bin2hex($sample));
        }
    }

    #[Test]
    #[TestWith(['foo', 12182])]
    #[TestWith(['bar', 5061])]
    #[TestWith(['', 0])]
    #[TestWith(['123456789', 12739])]
    public function placesKeysInTheirSlot(string $key, int $slot): void
    {
        self::assertSame($slot, HashSlot::of($key));
    }

    #[Test]
    #[TestWith(['{user1000}.following', 'user1000'])]
    #[TestWith(['{user1000}.followers', 'user1000'])]
    #[TestWith(['foo{}{bar}', 'foo{}{bar}'])]
    #[TestWith(['foo{{bar}}zap', '{bar'])]
    #[TestWith(['foo{bar}{zap}', 'bar'])]
    #[TestWith(['{}binary', '{}binary'])]
    #[TestWith(['no tag', 'no tag'])]
    #[TestWith(['open{only', 'open{only'])]
    #[TestWith(['close}{', 'close}{'])]
    #[TestWith(['a}b{c}', 'c'])]
    public function hashesTheTagWhenTheKeyHasOne(string $key, string $hashed): void
    {
        self::assertSame($hashed, HashSlot::tag($key));
        self::assertSame(HashSlot::crc16($hashed) % HashSlot::COUNT, HashSlot::of($key));
    }

    #[Test]
    public function keepsKeysWithTheSameTagTogether(): void
    {
        self::assertSame(HashSlot::of('{user1000}.following'), HashSlot::of('{user1000}.followers'));
        self::assertSame(HashSlot::of('user1000'), HashSlot::of('{user1000}.followers'));
    }

    #[Test]
    public function returnsSlotsInsideTheRange(): void
    {
        foreach (range(1, 2000) as $number) {
            $slot = HashSlot::of('key:' . $number);
            self::assertGreaterThanOrEqual(0, $slot);
            self::assertLessThan(16384, $slot);
        }
    }

    private static function bitwiseCrc16(string $data): int
    {
        $crc = 0;
        foreach (str_split($data) as $char) {
            $crc ^= ord($char) << 8;
            for ($bit = 0; $bit < 8; ++$bit) {
                $crc = ($crc & 0x8000) !== 0 ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF;
            }
        }

        return $crc;
    }
}
