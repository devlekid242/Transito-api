<?php

namespace App\Controller\Admin;

use App\Security\AdminRoleVoter;
use App\Entity\AuditLog;
use App\Entity\User;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use App\Entity\AgencyPoint;
use App\Entity\City;
use App\Repository\CityRepository;
use App\Repository\TripRepository;
use App\Service\AdminNotificationService;
use App\Service\AuditLoggerInterface;
use App\Service\CityImageService;
use App\Service\CityImageUploadException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin City Controller for Super Admin Dashboard.
 * Provides full CRUD operations for the reference list of cities
 * (villes desservies), utilisée pour les trajets et les points d'embarquement.
 */
#[Route('/api/admin/cities')]
#[IsGranted(AdminRoleVoter::MODERATION)]
class AdminCityController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private CityRepository $cityRepository,
        private TripRepository $tripRepository,
        private AdminNotificationService $adminNotificationService,
        private AuditLoggerInterface $auditLogger,
        private CityImageService $cityImageService,
    ) {}

    /**
     * Get all cities with optional search and status filter.
     */
    #[Route('', name: 'api_admin_cities_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $search = trim((string) $request->query->get('search', ''));
        $status = $request->query->get('status'); // 'active' | 'inactive' | null (=> toutes)
        $showOnSite = $request->query->get('showOnSite');

        $qb = $this->cityRepository->createQueryBuilder('c')
            ->orderBy('c.name', 'ASC');

        if ($search !== '') {
            $qb->andWhere('(c.name LIKE :search OR c.code LIKE :search)')
                ->setParameter('search', '%' . $search . '%');
        }

        if ($status === 'active') {
            $qb->andWhere('c.isActive = 1');
        } elseif ($status === 'inactive') {
            $qb->andWhere('c.isActive = 0');
        }

        if ($showOnSite !== null) {
            if (!in_array($showOnSite, ['true', 'false', '1', '0'], true)) {
                return $this->json([
                    'success' => false,
                    'errors' => ['showOnSite' => ['La valeur doit être true ou false.']],
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }
            $qb->andWhere('c.showOnSite = :showOnSite')
                ->setParameter('showOnSite', in_array($showOnSite, ['true', '1'], true));
        }

        $cities = $qb->getQuery()->getResult();

        return $this->json([
            'success' => true,
            'data' => array_map([$this, 'normalizeCityWithStats'], $cities),
        ]);
    }

    /**
     * Get a single city.
     */
    #[Route('/{id}', name: 'api_admin_city_detail', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function detail(int $id): JsonResponse
    {
        $city = $this->cityRepository->find($id);

        if (!$city) {
            return $this->json([
                'success' => false,
                'message' => 'Ville introuvable',
            ], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'success' => true,
            'data' => $this->normalizeCityWithStats($city),
        ]);
    }

    /**
     * Create a new city.
     */
    #[Route('', name: 'api_admin_city_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $data = json_decode($request->getContent(), true);

        if (!is_array($data)) {
            return $this->json([
                'success' => false,
                'message' => 'Payload JSON invalide',
            ], Response::HTTP_BAD_REQUEST);
        }

        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            return $this->json([
                'success' => false,
                'message' => "Le champ 'name' est obligatoire",
            ], Response::HTTP_BAD_REQUEST);
        }

        $siteErrors = $this->siteFieldsErrors($data);
        if ($siteErrors !== []) {
            return $this->json(['success' => false, 'errors' => $siteErrors], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->cityRepository->findOneBy(['name' => $name])) {
            return $this->json([
                'success' => false,
                'message' => 'Une ville avec ce nom existe déjà',
            ], Response::HTTP_CONFLICT);
        }

        $city = new City();
        $city->setName($name);
        $city->setCode(!empty($data['code']) ? strtoupper(trim((string) $data['code'])) : null);
        $city->setCountry(!empty($data['country']) ? trim((string) $data['country']) : 'Congo');
        $city->setIsActive(array_key_exists('isActive', $data) ? (int) (bool) $data['isActive'] : 1);
        $city->setShowOnSite($data['showOnSite'] ?? false);
        $city->setSiteDisplayOrder($data['siteDisplayOrder'] ?? null);

        $this->em->persist($city);
        $this->em->flush();
        $this->recordSiteVisibilityAudit($city, null);
        $this->em->flush();

        // 👈 Notifier les admins de la création d'une nouvelle ville
        $this->adminNotificationService->notifyEvent(
            'Nouvelle ville créée',
            sprintf(
                'Une nouvelle ville "%s" (code: %s) a été ajoutée à la plateforme.',
                $city->getName(),
                $city->getCode() ?? 'N/A'
            ),
            'CITY_CREATED',
            ['cityId' => $city->getId(), 'cityName' => $city->getName()]
        );

        return $this->json([
            'success' => true,
            'message' => 'Ville créée avec succès',
            'data' => $this->normalizeCityWithStats($city),
        ], Response::HTTP_CREATED);
    }

    /**
     * Update a city.
     */
    #[Route('/{id}', name: 'api_admin_city_update', requirements: ['id' => '\d+'], methods: ['PUT', 'PATCH'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $city = $this->cityRepository->find($id);

        if (!$city) {
            return $this->json([
                'success' => false,
                'message' => 'Ville introuvable',
            ], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true);

        if (!is_array($data)) {
            return $this->json([
                'success' => false,
                'message' => 'Payload JSON invalide',
            ], Response::HTTP_BAD_REQUEST);
        }

        $siteErrors = $this->siteFieldsErrors($data);
        if ($siteErrors !== []) {
            return $this->json(['success' => false, 'errors' => $siteErrors], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $beforeSiteState = $this->siteVisibilityState($city);
        if (isset($data['name'])) {
            $name = trim((string) $data['name']);
            if ($name === '') {
                return $this->json([
                    'success' => false,
                    'message' => "Le champ 'name' ne peut pas être vide",
                ], Response::HTTP_BAD_REQUEST);
            }

            if ($name !== $city->getName()) {
                $existing = $this->cityRepository->findOneBy(['name' => $name]);
                if ($existing && $existing->getId() !== $city->getId()) {
                    return $this->json([
                        'success' => false,
                        'message' => 'Une ville avec ce nom existe déjà',
                    ], Response::HTTP_CONFLICT);
                }
            }

            $city->setName($name);
        }

        if (array_key_exists('code', $data)) {
            $city->setCode(!empty($data['code']) ? strtoupper(trim((string) $data['code'])) : null);
        }

        if (array_key_exists('country', $data)) {
            $city->setCountry(!empty($data['country']) ? trim((string) $data['country']) : null);
        }

        if (array_key_exists('isActive', $data)) {
            $city->setIsActive((int) (bool) $data['isActive']);
        }
        if (array_key_exists('showOnSite', $data)) {
            $city->setShowOnSite($data['showOnSite']);
        }
        if (array_key_exists('siteDisplayOrder', $data)) {
            $city->setSiteDisplayOrder($data['siteDisplayOrder']);
        }

        $this->em->persist($city);
        $this->em->flush();
        if ($beforeSiteState !== $this->siteVisibilityState($city)) {
            $this->recordSiteVisibilityAudit($city, $beforeSiteState);
            $this->em->flush();
        }

        // 👈 Notifier les admins de la modification de la ville
        $this->adminNotificationService->notifyEvent(
            'Ville mise à jour',
            sprintf(
                'La ville "%s" a été modifiée.',
                $city->getName()
            ),
            'CITY_UPDATED',
            ['cityId' => $city->getId(), 'cityName' => $city->getName()]
        );

        return $this->json([
            'success' => true,
            'message' => 'Ville mise à jour avec succès',
            'data' => $this->normalizeCityWithStats($city),
        ]);
    }

    #[Route('/site-visibility', name: 'api_admin_cities_site_visibility', methods: ['PATCH'])]
    public function updateSiteVisibility(Request $request): JsonResponse
    {
        $items = json_decode($request->getContent(), true);
        if (!is_array($items) || !array_is_list($items)) {
            return $this->json([
                'success' => false,
                'errors' => ['payload' => ['Un tableau JSON est requis.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (count($items) > 100) {
            return $this->json([
                'success' => false,
                'errors' => ['items' => ['100 villes maximum par requête.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $errors = [];
        $validated = [];
        $seenIds = [];
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                $errors[(string) $index][] = 'Chaque élément doit être un objet JSON.';
                continue;
            }

            $id = $item['id'] ?? null;
            if (!is_int($id) || $id < 1) {
                $errors["$index.id"][] = 'Un identifiant entier positif est requis.';
            } elseif (isset($seenIds[$id])) {
                $errors["$index.id"][] = 'Une ville ne peut apparaître qu’une fois.';
            } else {
                $seenIds[$id] = true;
            }

            $siteErrors = $this->siteFieldsErrors($item, true);
            foreach ($siteErrors as $field => $messages) {
                $errors["$index.$field"] = $messages;
            }
            if (is_int($id) && $id > 0 && $siteErrors === []) {
                $validated[] = [
                    'id' => $id,
                    'showOnSite' => $item['showOnSite'],
                    'siteDisplayOrder' => $item['siteDisplayOrder'],
                ];
            }
        }

        if ($errors !== []) {
            return $this->json(['success' => false, 'errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $citiesById = [];
        if ($validated !== []) {
            foreach ($this->cityRepository->findBy(['id' => array_column($validated, 'id')]) as $city) {
                $citiesById[$city->getId()] = $city;
            }
        }
        foreach ($validated as $index => $item) {
            if (!isset($citiesById[$item['id']])) {
                $errors["$index.id"][] = 'Ville introuvable.';
            }
        }
        if ($errors !== []) {
            return $this->json(['success' => false, 'errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->em->wrapInTransaction(function () use ($validated, $citiesById): void {
            foreach ($validated as $item) {
                $city = $citiesById[$item['id']];
                $before = $this->siteVisibilityState($city);
                $city->setShowOnSite($item['showOnSite']);
                $city->setSiteDisplayOrder($item['siteDisplayOrder']);
                if ($before !== $this->siteVisibilityState($city)) {
                    $this->recordSiteVisibilityAudit($city, $before);
                }
            }
            $this->em->flush();
        });

        return $this->json([
            'success' => true,
            'data' => array_map([$this, 'normalizeCityWithStats'], array_values($citiesById)),
        ]);
    }

    #[Route('/{id}/image', name: 'api_admin_city_image_upload', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function uploadImage(int $id, Request $request): JsonResponse
    {
        $city = $this->cityRepository->find($id);
        if (!$city instanceof City) {
            return $this->json(['success' => false, 'message' => 'Ville introuvable.'], Response::HTTP_NOT_FOUND);
        }

        $file = $request->files->get('image');
        if (!$file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile) {
            return $this->json([
                'success' => false,
                'errors' => ['image' => ['Le fichier image est requis.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->cityImageService->replace($city, $file, $this->currentAdminId());
        } catch (CityImageUploadException $exception) {
            return $this->json([
                'success' => false,
                'errors' => $exception->fieldErrors,
            ], $exception->statusCode);
        }

        return $this->json(['success' => true, 'data' => $this->normalizeCityWithStats($city)]);
    }

    #[Route('/{id}/image', name: 'api_admin_city_image_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function deleteImage(int $id): JsonResponse
    {
        $city = $this->cityRepository->find($id);
        if (!$city instanceof City) {
            return $this->json(['success' => false, 'message' => 'Ville introuvable.'], Response::HTTP_NOT_FOUND);
        }

        try {
            $this->cityImageService->remove($city, $this->currentAdminId());
        } catch (CityImageUploadException $exception) {
            return $this->json([
                'success' => false,
                'errors' => $exception->fieldErrors,
            ], $exception->statusCode);
        }

        return $this->json(['success' => true, 'data' => $this->normalizeCityWithStats($city)]);
    }

    #[Route('/{id}/image', name: 'api_admin_city_image_preview', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function previewImage(int $id): Response
    {
        $city = $this->cityRepository->find($id);
        try {
            $image = $city instanceof City ? $this->cityImageService->getImage($city) : null;
        } catch (CityImageUploadException $exception) {
            return $this->json([
                'success' => false,
                'errors' => $exception->fieldErrors,
            ], $exception->statusCode);
        }
        if ($image === null) {
            return $this->json(['success' => false, 'message' => 'Image introuvable.'], Response::HTTP_NOT_FOUND);
        }

        return new Response($image['contents'], Response::HTTP_OK, [
            'Content-Type' => $image['mimeType'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Activate or deactivate a city. Keeps history of trips/points intact,
     * simply removes the city from selection lists used by clients/agences.
     */
    #[Route('/{id}/toggle-status', name: 'api_admin_city_toggle_status', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function toggleStatus(int $id): JsonResponse
    {
        $city = $this->cityRepository->find($id);

        if (!$city) {
            return $this->json([
                'success' => false,
                'message' => 'Ville introuvable',
            ], Response::HTTP_NOT_FOUND);
        }

        $beforeSiteState = $this->siteVisibilityState($city);
        $city->setIsActive($city->getIsActive() ? 0 : 1);
        $this->em->persist($city);
        $this->em->flush();
        $this->recordSiteVisibilityAudit($city, $beforeSiteState);
        $this->em->flush();

        return $this->json([
            'success' => true,
            'message' => $city->getIsActive() ? 'Ville activée' : 'Ville désactivée',
            'data' => [
                'id' => $city->getId(),
                'isActive' => (bool) $city->getIsActive(),
            ],
        ]);
    }

    /**
     * Delete a city. Refused when the city is still referenced by trips or
     * agency boarding points ; on désactive plutôt dans ce cas.
     */
    #[Route('/{id}', name: 'api_admin_city_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(int $id): JsonResponse
    {
        $city = $this->cityRepository->find($id);

        if (!$city) {
            return $this->json([
                'success' => false,
                'message' => 'Ville introuvable',
            ], Response::HTTP_NOT_FOUND);
        }

        $tripsUsingCity = (int) $this->tripRepository->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.departureCity = :name OR t.arrivalCity = :name')
            ->setParameter('name', $city->getName())
            ->getQuery()
            ->getSingleScalarResult();

        $pointsUsingCity = $this->em->getRepository(AgencyPoint::class)->count(['city' => $city->getName()]);

        if ($tripsUsingCity > 0 || $pointsUsingCity > 0) {
            return $this->json([
                'success' => false,
                'message' => "Impossible de supprimer une ville utilisée par des trajets ou des points d'embarquement. Désactivez-la plutôt.",
                'data' => [
                    'tripsCount' => $tripsUsingCity,
                    'boardingPointsCount' => $pointsUsingCity,
                ],
            ], Response::HTTP_BAD_REQUEST);
        }

        $imagePath = $city->getImagePath();
        $this->em->remove($city);
        $this->em->flush();
        $this->cityImageService->removeStoredImage($imagePath);

        // 👈 Notifier les admins de la suppression d'une ville
        $this->adminNotificationService->notifyEvent(
            'Ville supprimée',
            sprintf(
                'La ville "%s" a été supprimée.',
                $city->getName()
            ),
            'CITY_DELETED',
            ['cityId' => $city->getId(), 'cityName' => $city->getName()]
        );

        return $this->json([
            'success' => true,
            'message' => 'Ville supprimée avec succès',
        ]);
    }

    /**
     * Normalize city with usage stats for the admin dashboard.
     */
    private function normalizeCityWithStats(City $city): array
    {
        $tripsCount = (int) $this->tripRepository->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.departureCity = :name OR t.arrivalCity = :name')
            ->setParameter('name', $city->getName())
            ->getQuery()
            ->getSingleScalarResult();

        return [
            'id' => $city->getId(),
            'name' => $city->getName(),
            'code' => $city->getCode(),
            'country' => $city->getCountry(),
            'isActive' => (bool) $city->getIsActive(),
            'showOnSite' => $city->isShowOnSite(),
            'siteDisplayOrder' => $city->getSiteDisplayOrder(),
            'hasImage' => $city->getImagePath() !== null,
            'imagePreviewUrl' => $city->getImagePath() === null
                ? null
                : $this->imagePreviewUrl($city),
            'tripsCount' => $tripsCount,
            'boardingPointsCount' => $this->em->getRepository(AgencyPoint::class)->count(['city' => $city->getName()]),
            'createdAt' => $city->getCreatedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    private function siteFieldsErrors(array $data, bool $requireBoth = false): array
    {
        $errors = [];
        if (($requireBoth || array_key_exists('showOnSite', $data))
            && (!array_key_exists('showOnSite', $data) || !is_bool($data['showOnSite']))) {
            $errors['showOnSite'][] = 'La valeur doit être booléenne.';
        }
        if ($requireBoth && !array_key_exists('siteDisplayOrder', $data)) {
            $errors['siteDisplayOrder'][] = 'La valeur est requise (entier supérieur ou égal à 0, ou null).';
        } elseif (array_key_exists('siteDisplayOrder', $data)
            && $data['siteDisplayOrder'] !== null
            && (!is_int($data['siteDisplayOrder']) || $data['siteDisplayOrder'] < 0)) {
            $errors['siteDisplayOrder'][] = 'La valeur doit être un entier supérieur ou égal à 0, ou null.';
        }

        return $errors;
    }

    private function siteVisibilityState(City $city): array
    {
        return [
            'isActive' => (bool) $city->getIsActive(),
            'showOnSite' => $city->isShowOnSite(),
            'siteDisplayOrder' => $city->getSiteDisplayOrder(),
        ];
    }

    private function recordSiteVisibilityAudit(City $city, ?array $before): void
    {
        $this->auditLogger->record(
            'CITY_SITE_VISIBILITY_UPDATED',
            'city',
            (string) $city->getId(),
            $before,
            $this->siteVisibilityState($city),
            [],
            AuditLog::ACTOR_ADMIN,
            $this->currentAdminId(),
        );
    }

    private function currentAdminId(): ?int
    {
        $user = $this->getUser();

        return $user instanceof User ? $user->getAdmin()?->getId() : null;
    }

    private function imagePreviewUrl(City $city): string
    {
        $timestamp = $city->getImageUpdatedAt()?->format('U.u');
        if ($city->getIsActive() === 1 && $city->isShowOnSite()) {
            return sprintf('/api/public/cities/%d/image?v=%s', $city->getId(), $timestamp);
        }

        return sprintf('/api/admin/cities/%d/image?v=%s', $city->getId(), $timestamp);
    }
}
