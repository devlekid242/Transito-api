<?php

namespace App\Controller;

use App\Dto\PublicCityDto;
use App\Repository\CityRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\SerializerInterface;


class CityController extends AbstractController
{
    public function __construct(
        private readonly CityRepository $cityRepository,
        private readonly SerializerInterface $serializer,
    ) {}

    #[Route('/api/public/cities', name: 'api_public_cities_list', methods: ['GET'])]
    public function getCities(Request $request): Response
    {
        $limit = $this->queryInteger($request, 'limit', 100);
        $offset = $this->queryInteger($request, 'offset', 0);
        if ($limit === null || $limit < 1 || $limit > 100 || $offset === null || $offset < 0) {
            return $this->json([
                'success' => false,
                'errors' => ['pagination' => ['limit doit être entre 1 et 100 et offset doit être positif ou nul.']],
            ], Response::HTTP_BAD_REQUEST);
        }

        $cities = $this->cityRepository->findActivePublicPage($limit, $offset);
        $total = $this->cityRepository->countActiveForSite();
        $data = array_map(
            fn ($city): array => $this->serializer->normalize(
                PublicCityDto::fromCity($city),
                null,
                ['groups' => ['city:public']],
            ),
            $cities,
        );
        $payload = [
            'data' => $data,
            'pagination' => [
                'limit' => $limit,
                'offset' => $offset,
                'total' => $total,
            ],
        ];
        $etag = hash('sha256', json_encode([
            $payload,
            array_map(static fn ($city): array => [
                'id' => $city->getId(),
                'siteDisplayOrder' => $city->getSiteDisplayOrder(),
                'imageUpdatedAt' => $city->getImageUpdatedAt()?->format('U.u'),
            ], $cities),
        ], JSON_THROW_ON_ERROR));
        $response = $this->json($payload);
        $response->setEtag($etag);
        $response->setPublic();
        $response->setMaxAge(300);

        if ($response->isNotModified($request)) {
            return $response;
        }

        return $response;
    }

    private function queryInteger(Request $request, string $key, int $default): ?int
    {
        $value = $request->query->all()[$key] ?? null;
        if ($value === null) {
            return $default;
        }
        if (!is_string($value) || !preg_match('/^\d+$/', $value)) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_INT) === false ? null : (int) $value;
    }
}