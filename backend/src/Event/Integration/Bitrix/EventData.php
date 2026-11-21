<?php

declare(strict_types=1);

namespace App\Event\Integration\Bitrix;

use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;

final class EventData
{
    public static function validate(mixed $item): array
    {
        if (!is_array($item)) {
            throw new \UnexpectedValueException('Event must be an object');
        }
        $violations = Validation::createValidator()->validate($item, new Assert\Collection(
            fields: [
                'sourceId' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Length(max: 100)],
                'title' => [new Assert\NotBlank(normalizer: 'trim'), new Assert\Type('string')],
                'description' => [new Assert\NotNull(), new Assert\Type('string')],
                'startsAt' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\DateTime(format: \DateTimeInterface::RFC3339)],
                'timezone' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Choice(choices: \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC))],
                'capacity' => [new Assert\NotNull(), new Assert\Type('integer'), new Assert\PositiveOrZero()],
            ],
            allowExtraFields: true,
        ));
        if (count($violations) > 0) {
            throw new \UnexpectedValueException('Invalid event content');
        }
        return array_intersect_key($item, array_flip(['sourceId', 'title', 'description', 'startsAt', 'timezone', 'capacity']));
    }
}
