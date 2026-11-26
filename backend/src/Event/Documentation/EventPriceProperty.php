<?php

declare(strict_types=1);

namespace App\Event\Documentation;

use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_PROPERTY)]
final class EventPriceProperty extends OA\Property
{
    public function __construct()
    {
        // Only 16- and 19-digit values need boundary comparisons; every
        // positive 17- or 18-digit integer lies inside this interval.
        $pattern = '^(?:'.self::boundaryPattern('9007199254740992', true)
            .'|[1-9][0-9]{16,17}|'.self::boundaryPattern('9223372036854775807', false)
            .')(?![\s\S])';

        parent::__construct(
            description: 'Цена: целое число до 9007199254740991 включительно, выше точная десятичная строка до 9223372036854775807.',
            oneOf: [
                new OA\Schema(type: 'integer', minimum: 0, maximum: 9007199254740991),
                new OA\Schema(type: 'string', pattern: $pattern, minLength: 16, maxLength: 19),
            ],
        );
    }

    private static function boundaryPattern(string $bound, bool $atLeast): string
    {
        $alternatives = [$bound];
        $length = strlen($bound);
        for ($position = 0; $position < $length; ++$position) {
            $digit = (int) $bound[$position];
            $from = $atLeast ? $digit + 1 : (0 === $position ? 1 : 0);
            $to = $atLeast ? 9 : $digit - 1;
            if ($from > $to) {
                continue;
            }
            $next = $from === $to ? (string) $from : "[$from-$to]";
            $remaining = $length - $position - 1;
            $alternatives[] = substr($bound, 0, $position).$next.(0 === $remaining ? '' : '[0-9]{'.$remaining.'}');
        }

        return implode('|', $alternatives);
    }
}
