<?php

declare(strict_types=1);

namespace App\Event\Entity;

use App\Event\SpeakerContent;
use App\Event\Type\BigIntIntType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'speaker')]
class Speaker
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

    #[ORM\Column(name: 'bio_ru', type: Types::TEXT, nullable: true)]
    private ?string $bioRu = null;

    #[ORM\Column(name: 'bio_en', type: Types::TEXT, nullable: true)]
    private ?string $bioEn = null;

    #[ORM\Column(name: 'photo_url', type: Types::STRING, length: 2048, nullable: true)]
    private ?string $photoUrl = null;

    public function __construct(SpeakerContent $content)
    {
        $this->sourceId = $content->sourceId;
        $this->updateContent($content);
    }

    /** Apply a newer own version; callers must not pass stale data. */
    public function updateContent(SpeakerContent $content): void
    {
        if ($this->sourceId !== $content->sourceId) {
            throw new \InvalidArgumentException('A speaker source identifier cannot change');
        }

        $this->sourceVersion = $content->sourceVersion;
        $this->name = $content->name;
        if ($content->nameEnProvided) {
            $this->nameEn = $content->nameEn;
        }
        $this->bioRu = $content->bioRu;
        $this->bioEn = $content->bioEn;
        $this->photoUrl = $content->photoUrl;
    }

    public function toContent(): SpeakerContent
    {
        return new SpeakerContent(
            sourceId: $this->sourceId,
            sourceVersion: $this->sourceVersion,
            name: $this->name,
            bioRu: $this->bioRu,
            bioEn: $this->bioEn,
            photoUrl: $this->photoUrl,
            nameEn: $this->nameEn,
        );
    }

    public function getName(): string
    {
        return $this->name;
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
