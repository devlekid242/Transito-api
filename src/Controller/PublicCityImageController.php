<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\City;
use App\Repository\CityRepository;
use App\Service\CityImageService;
use App\Service\CityImageUploadException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class PublicCityImageController extends AbstractController
{
    public function __construct(
        private readonly CityRepository $cityRepository,
        private readonly CityImageService $cityImageService,
    ) {}

    #[Route(
        '/api/public/cities/{id}/image',
        name: 'api_public_city_image',
        requirements: ['id' => '\d+'],
        methods: ['GET'],
    )]
    public function show(int $id, Request $request): Response
    {
        $city = $this->cityRepository->find($id);
        if (!$city instanceof City || $city->getIsActive() !== 1 || !$city->isShowOnSite()) {
            return $this->notFound();
        }

        try {
            $image = $this->cityImageService->getImage($city);
        } catch (CityImageUploadException) {
            return $this->json(['success' => false, 'message' => 'Image indisponible.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }
        if ($image === null) {
            return $this->notFound();
        }

        $response = new Response($image['contents'], Response::HTTP_OK, [
            'Content-Type' => $image['mimeType'],
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setEtag($image['etag']);
        $response->setPublic();
        $response->setMaxAge(86400);

        $response->isNotModified($request);

        return $response;
    }

    private function notFound(): Response
    {
        return $this->json(['success' => false, 'message' => 'Image introuvable.'], Response::HTTP_NOT_FOUND);
    }
}
