<?php

namespace App\Controller;

use App\Entity\Application;
use App\Entity\ApplicationDocument;
use App\Dto\EnrollmentRequest;
use App\Repository\ApplicationRepository;
use App\Repository\CityRepository;
use App\Service\FileUploadService;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Enrollment Controller for public partnership application submissions.
 * Provides endpoints for submitting new partnership applications.
 */
#[Route('/api/public/enrollment')]
class EnrollmentController extends AbstractController
{
    public function __construct(
        private EntityManagerInterface $em,
        private SerializerInterface $serializer,
        private ApplicationRepository $applicationRepository,
        private FileUploadService $fileUploadService,
        private ValidatorInterface $validator,
        private CityRepository $cityRepository,
        private RateLimiterFactoryInterface $enrollmentIpLimiter,
        private RateLimiterFactoryInterface $enrollmentUploadIpLimiter,
        private LoggerInterface $logger,
    ) {}

    /**
     * Submit a new partnership application.
     * Creates a new application entity with the provided data.
     */
    #[Route('', name: 'api_public_enrollment_submit', methods: ['POST'])]
    public function submitApplication(Request $request): JsonResponse
    {
        $content = $request->getContent();
        if (strlen($content) > 16384) {
            return $this->json([
                'success' => false,
                'errors' => ['payload' => ['La taille maximale de la requête est dépassée.']],
            ], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        try {
            $payload = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->json([
                'success' => false,
                'errors' => ['payload' => ['Le corps doit être un objet JSON valide.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!$payload instanceof \stdClass) {
            return $this->json([
                'success' => false,
                'errors' => ['payload' => ['Le corps doit être un objet JSON valide.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $data = get_object_vars($payload);
        if (isset($data['website']) && is_string($data['website']) && trim($data['website']) !== '') {
            return $this->json(['success' => true], Response::HTTP_ACCEPTED);
        }

        $rateLimit = $this->enrollmentIpLimiter->create($request->getClientIp() ?? 'unknown')->consume();
        if (!$rateLimit->isAccepted()) {
            return $this->json(
                ['success' => false, 'message' => 'Trop de demandes. Réessayez plus tard.'],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) max(1, $rateLimit->getRetryAfter()->getTimestamp() - time())],
            );
        }

        $typeErrors = [];
        $stringFields = ['agencyName', 'legalRepresentative', 'email', 'phone', 'city', 'description'];
        $values = [];
        foreach ($stringFields as $field) {
            $value = $data[$field] ?? '';
            if (!is_string($value)) {
                $typeErrors[$field][] = 'Ce champ doit être une chaîne de caractères.';
                $values[$field] = '';
                continue;
            }
            $values[$field] = trim($value);
        }

        $fleetSize = $data['fleetSize'] ?? null;
        if (!is_int($fleetSize)) {
            $typeErrors['fleetSize'][] = 'La taille de la flotte doit être un entier.';
            $fleetSize = 0;
        }

        $routesPlanned = $data['routesPlanned'] ?? null;
        if (!is_array($routesPlanned)) {
            $typeErrors['routesPlanned'][] = 'Les lignes prévues doivent être un tableau de chaînes.';
            $routesPlanned = [];
        } else {
            foreach ($routesPlanned as $index => $route) {
                if (!is_string($route)) {
                    $typeErrors['routesPlanned'][] = sprintf('La ligne à la position %d doit être une chaîne.', $index);
                    unset($routesPlanned[$index]);
                    continue;
                }
                $routesPlanned[$index] = trim($route);
            }
            $routesPlanned = array_values($routesPlanned);
        }

        $website = $data['website'] ?? '';
        if (!is_string($website)) {
            $typeErrors['website'][] = 'Le champ website doit être une chaîne de caractères.';
            $website = '';
        }

        $dto = new EnrollmentRequest(
            $values['agencyName'],
            $values['legalRepresentative'],
            $values['email'],
            $values['phone'],
            $values['city'],
            $fleetSize,
            $routesPlanned,
            $values['description'],
            $website,
        );
        $errors = $typeErrors;
        foreach ($this->validator->validate($dto) as $violation) {
            $field = explode('[', $violation->getPropertyPath(), 2)[0];
            $errors[$field][] = $violation->getMessage();
        }
        if ($errors !== []) {
            return $this->json(['success' => false, 'errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $city = $this->cityRepository->findActiveByName($dto->city);
            if ($city === null) {
                return $this->json([
                    'success' => false,
                    'errors' => ['city' => ['Sélectionnez une ville active.']],
                ], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            if ($this->applicationRepository->hasPendingByEmail($dto->email)) {
                return $this->json(['success' => true], Response::HTTP_CREATED);
            }

            $uploadToken = bin2hex(random_bytes(32));
            $uploadTokenExpiresAt = new \DateTimeImmutable('+24 hours');
            $application = (new Application())
                ->setReference($this->applicationRepository->generateReference())
                ->setDocumentUploadTokenHash(hash('sha256', $uploadToken))
                ->setDocumentUploadTokenExpiresAt($uploadTokenExpiresAt)
                ->setAgencyName($dto->agencyName)
                ->setLegalRepresentative($dto->legalRepresentative)
                ->setEmail($dto->email)
                ->setPhone($dto->phone)
                ->setCity((string) $city->getName())
                ->setFleetSize($dto->fleetSize)
                ->setRoutesPlanned($dto->routesPlanned)
                ->setDescription($dto->description)
                ->setStatus('PENDING');

            $this->em->persist($application);
            $this->em->flush();

            return $this->json([
                'success' => true,
                'applicationReference' => $application->getReference(),
                'documentUploadToken' => $uploadToken,
                'documentUploadExpiresAt' => $uploadTokenExpiresAt->format(\DateTimeInterface::ATOM),
            ], Response::HTTP_CREATED);
        } catch (\Throwable $exception) {
            $this->logger->error('Échec de la soumission publique d’une candidature partenaire.', [
                'exceptionClass' => $exception::class,
            ]);

            return $this->json([
                'success' => false,
                'message' => 'Une erreur est survenue. Réessayez plus tard.',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Check the status of a submitted application by reference.
     * This is a public endpoint for applicants to check their submission status.
     */
    #[Route('/status/{reference}', name: 'api_public_enrollment_status', methods: ['GET'])]
    public function checkStatus(string $reference): JsonResponse
    {
        try {
            $application = $this->applicationRepository->findByReference($reference);

            if (!$application) {
                return $this->json(['message' => 'Candidature introuvable.'], Response::HTTP_NOT_FOUND);
            }

            return $this->json([
                'status' => $application->getStatus(),
                'updatedAt' => $application->getUpdatedAt()?->format(\DateTimeInterface::ATOM),
            ]);
        } catch (\Throwable $exception) {
            $this->logger->error('Échec de la lecture du statut d’une candidature partenaire.', [
                'exceptionClass' => $exception::class,
            ]);
            return $this->json([
                'success' => false,
                'message' => 'Une erreur est survenue. Réessayez plus tard.',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Upload application documents.
     * This endpoint handles file uploads for partnership applications.
     */
    #[Route('/{reference}/documents', name: 'api_public_enrollment_upload_documents', methods: ['POST'])]
    public function uploadDocuments(string $reference, Request $request): JsonResponse
    {
        try {
            $rateLimit = $this->enrollmentUploadIpLimiter
                ->create($request->getClientIp() ?? 'unknown')
                ->consume();
            if (!$rateLimit->isAccepted()) {
                return $this->json(
                    ['success' => false, 'message' => 'Trop de tentatives. Réessayez plus tard.'],
                    Response::HTTP_TOO_MANY_REQUESTS,
                    ['Retry-After' => (string) max(1, $rateLimit->getRetryAfter()->getTimestamp() - time())],
                );
            }

            $uploadToken = $request->headers->get('X-Enrollment-Upload-Token');
            if (!is_string($uploadToken) || preg_match('/\A[a-f0-9]{64}\z/D', $uploadToken) !== 1) {
                return $this->json(['success' => false, 'message' => 'Jeton de téléversement requis.'], Response::HTTP_UNAUTHORIZED);
            }

            $application = $this->applicationRepository->findByReference($reference);
            $storedHash = $application?->getDocumentUploadTokenHash();
            $expiresAt = $application?->getDocumentUploadTokenExpiresAt();
            if ($application === null
                || $storedHash === null
                || $expiresAt === null
                || $expiresAt <= new \DateTimeImmutable()
                || !hash_equals($storedHash, hash('sha256', $uploadToken))
            ) {
                return $this->json(['success' => false, 'message' => 'Candidature ou jeton introuvable.'], Response::HTTP_NOT_FOUND);
            }

            if ($application->getStatus() !== 'PENDING') {
                return $this->json(['success' => false, 'message' => 'Cette candidature ne peut plus recevoir de documents.'], Response::HTTP_CONFLICT);
            }

            $uploadedFiles = $request->files->all();
            $validFiles = [];
            $totalSize = 0;
            if (count($uploadedFiles) > 5) {
                return $this->json(['success' => false, 'message' => 'Un maximum de cinq fichiers est autorisé.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
            }

            foreach ($uploadedFiles as $key => $file) {
                if ($file instanceof UploadedFile) {
                    $validation = $this->fileUploadService->validateFileUpload($file);
                    if (!$validation['valid']) {
                        return $this->json(['success' => false, 'message' => implode(' ', $validation['errors'])], Response::HTTP_UNPROCESSABLE_ENTITY);
                    }

                    $totalSize += (int) $file->getSize();
                    if ($totalSize > 20 * 1024 * 1024) {
                        return $this->json(['success' => false, 'message' => 'La taille totale des fichiers dépasse la limite autorisée.'], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
                    }

                    $validFiles[$key] = $file;
                }
            }

            if ($validFiles === []) {
                return $this->json(['success' => false, 'message' => 'Aucun fichier valide fourni.'], Response::HTTP_BAD_REQUEST);
            }

            $allowedTypes = array_keys($this->fileUploadService->getAllowedDocumentTypes());
            foreach ($validFiles as $key => $file) {
                $type = $request->request->get($key . '_type', 'AUTRE');
                if (!is_string($type) || !in_array($type, $allowedTypes, true)) {
                    return $this->json(['success' => false, 'message' => 'Type de document invalide.'], Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            }

            $documents = [];
            foreach ($validFiles as $key => $file) {
                $name = $request->request->get($key . '_name');
                $document = $this->fileUploadService->uploadApplicationDocument(
                    $file,
                    $application,
                    (string) $request->request->get($key . '_type', 'AUTRE'),
                    is_string($name) ? $name : null,
                );
                $documents[] = $document;
                $application->addDocument($document);
            }

            $this->em->persist($application);
            $this->em->flush();

            return $this->json([
                'success' => true,
                'message' => 'Documents téléchargés avec succès',
                'data' => [
                    'applicationReference' => $application->getReference(),
                    'documentsCount' => count($documents),
                ],
                'timestamp' => (new \DateTime())->format(\DateTimeInterface::ATOM),
            ]);

        } catch (\InvalidArgumentException $exception) {
            return $this->json(['success' => false, 'message' => 'Le fichier fourni est invalide.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable $exception) {
            $this->logger->error('Échec du traitement des documents de candidature.', [
                'exceptionClass' => $exception::class,
            ]);
            return $this->json([
                'success' => false,
                'message' => 'Une erreur est survenue. Réessayez plus tard.',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Get document type options for the application form.
     */
    #[Route('/document-types', name: 'api_public_enrollment_document_types', methods: ['GET'])]
    public function getDocumentTypes(): JsonResponse
    {
        $documentTypes = [
            'RCCM' => 'Registre du Commerce et du Crédit Mobilier',
            'NINEA' => 'Numéro d\'Identification Nationale des Employeurs',
            'ASSURANCE' => 'Assurance Flotte',
            'CARTE_GRISE' => 'Carte Grise',
            'CONTRAT' => 'Contrat Social',
            'AUTRE' => 'Autre Document',
        ];

        $requiredTypes = ['RCCM', 'NINEA', 'ASSURANCE'];

        $data = [];
        foreach ($documentTypes as $value => $label) {
            $data[] = [
                'value' => $value,
                'label' => $label,
                'required' => in_array($value, $requiredTypes),
            ];
        }

        return $this->json([
            'success' => true,
            'data' => $data,
            'requiredTypes' => $requiredTypes,
        ]);
    }

    /**
     * Get application submission guidelines and requirements.
     */
    #[Route('/requirements', name: 'api_public_enrollment_requirements', methods: ['GET'])]
    public function getRequirements(): JsonResponse
    {
        return $this->json([
            'success' => true,
            'data' => [
                'title' => 'Devenir partenaire Tansico',
                'description' => 'Rejoignez notre plateforme de gestion de voyages et de transport en soumettant votre candidature.',
                'requirements' => [
                    'Vous devez être une entreprise enregistrée et légale',
                    'Posséder une flotte de véhicules pour le transport de passagers',
                    'Avoir les documents légaux requis (RCCM, NINEA, etc.)',
                    'Être basé dans l\'une des villes desservies par notre plateforme',
                    'Accepter les termes et conditions de notre partenariat',
                ],
                'process' => [
                    'Étape 1: Soumettez votre candidature avec les informations de base',
                    'Étape 2: Téléchargez les documents requis',
                    'Étape 3: Notre équipe examine votre candidature (2-5 jours ouvrables)',
                    'Étape 4: Si approuvé, vous recevrez vos identifiants de connexion',
                    'Étape 5: Commencez à gérer vos trajets et réservations',
                ],
                'contact' => [
                    'email' => 'partenariats@tansico.com',
                    'phone' => '+221 77 123 45 67',
                ],
            ],
        ]);
    }
}
