<?php

declare(strict_types=1);

namespace App\Event\Entity;

use App\Event\Type\BigIntIntType;
use App\Event\VenueContent;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'venue')]
class Venue
{
    #[ORM\Id]
    #[ORM\Column(name: 'source_id', type: Types::STRING, length: 100)]
    private string $sourceId;

    #[ORM\Column(name: 'source_version', type: BigIntIntType::NAME)]
    private int $sourceVersion;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $name;

    #[ORM\Column(name: 'name_en', type: Types::STRING, length: 255, nullable: true)]
    private ?string $nameEn = null;

    #[ORM\Column(name: 'city_code', type: Types::STRING, length: 100, options: ['default' => ''])]
    private string $cityCode = '';

    #[ORM\Column(type: Types::STRING, length: 1000, nullable: true)]
    private ?string $address = null;

    #[ORM\Column(name: 'address_en', type: Types::STRING, length: 1000, nullable: true)]
    private ?string $addressEn = null;

    #[ORM\Column(type: Types::STRING, length: 100, nullable: true)]
    private ?string $timezone = null;

    public function __construct(VenueContent $content)
    {
        $this->sourceId = $content->sourceId;
        $this->updateContent($content);
    }

    /** Apply a newer own version; callers must not pass stale data. */
    public function updateContent(VenueContent $content): void
    {
        if ($this->sourceId !== $content->sourceId) {
            throw new \InvalidArgumentException('A venue source identifier cannot change');
        }

        $this->sourceVersion = $content->sourceVersion;
        $this->name = $content->name;
        if ($content->nameEnProvided) {
            $this->nameEn = $content->nameEn;
        }
        if ($content->addressEnProvided) {
            $this->addressEn = $content->addressEn;
        }
        $this->cityCode = $content->cityCode;
        $this->address = $content->address;
        $this->timezone = $content->timezone;
    }

    public function toContent(): VenueContent
    {
        return new VenueContent(
            sourceId: $this->sourceId,
            sourceVersion: $this->sourceVersion,
            name: $this->name,
            cityCode: $this->cityCode,
            address: $this->address,
            timezone: $this->timezone,
            nameEn: $this->nameEn,
            addressEn: $this->addressEn,
        );
    }

    public function getSourceId(): string
    {
        return $this->sourceId;
    }

    public function getSourceVersion(): int
    {
        return $this->sourceVersion;
    }
}
