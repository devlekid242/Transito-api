<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\City;
use Symfony\Component\Serializer\Attribute\Groups;

final class PublicCityDto
{
    public function __construct(
        #[Groups(['city:public'])]
        public readonly ?int $id,
        #[Groups(['city:public'])]
        public readonly ?string $name,
        #[Groups(['city:public'])]
        public readonly ?string $code,
        #[Groups(['city:public'])]
        public readonly ?string $country,
        #[Groups(['city:public'])]
        public readonly ?string $imageUrl,
    ) {}

    public static function fromCity(City $city): self
    {
        return new self(
            $city->getId(),
            $city->getName(),
            $city->getCode(),
            $city->getCountry(),
            $city->getImagePath() === null || $city->getImageUpdatedAt() === null
                ? null
                : sprintf(
                    '/api/public/cities/%d/image?v=%s',
                    $city->getId(),
                    rawurlencode($city->getImageUpdatedAt()->format('U.u')),
                ),
        );
    }
}
