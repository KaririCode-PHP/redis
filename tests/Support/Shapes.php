<?php

declare(strict_types=1);

namespace KaririCode\Redis\Tests\Support;

use KaririCode\Redis\ValueObject\Frame;
use KaririCode\Redis\ValueObject\Reply\Map;

/**
 * Turns parsed values into nested arrays that `assertSame` compares by type
 * at every depth: objects become their class and properties, maps their
 * ordered pairs, NaN a marker (NaN is never identical to itself).
 */
final class Shapes
{
    public const string NAN = '(NaN)';

    public static function of(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Map => [Map::class => array_map(
                static fn(mixed $key, mixed $item): array => [self::of($key), self::of($item)],
                $value->keys(),
                $value->values(),
            )],
            $value instanceof Frame => [Frame::class => [
                'value' => self::of($value->value),
                'kind' => $value->kind,
                'attributes' => self::of($value->attributes),
            ]],
            is_object($value) => [$value::class => self::of(get_object_vars($value))],
            is_array($value) => array_map(self::of(...), $value),
            is_float($value) && is_nan($value) => self::NAN,
            default => $value,
        };
    }
}
