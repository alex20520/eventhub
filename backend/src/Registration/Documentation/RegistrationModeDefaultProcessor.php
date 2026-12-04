<?php

declare(strict_types=1);

namespace App\Registration\Documentation;

use OpenApi\Analysis;
use OpenApi\Generator;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('nelmio_api_doc.swagger.processor')]
final class RegistrationModeDefaultProcessor
{
    public function __invoke(Analysis $analysis): void
    {
        foreach ($analysis->openapi->components->schemas as $schema) {
            if (!in_array($schema->schema, ['RegistrationCreateRequest', 'CreateRegistrationInputDTO'], true)) {
                continue;
            }

            foreach ($schema->properties as $property) {
                if ('registrationMode' === $property->property) {
                    // Nelmio переносит сюда PHP-default для пропущенного аргумента, хотя API отклоняет явный null.
                    $property->default = Generator::UNDEFINED;
                }
            }
        }
    }
}
