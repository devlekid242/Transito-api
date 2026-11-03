<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ContactMessageRequest;
use App\Entity\ContactMessage;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route('/api/public/contact')]
final class PublicContactMessageController extends AbstractController
{
    private const MAX_PAYLOAD_BYTES = 8192;
    private const MAX_USER_AGENT_LENGTH = 512;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ValidatorInterface $validator,
        private readonly RateLimiterFactoryInterface $ipLimiter,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        private readonly string $notificationEmail,
        private readonly string $fromEmail,
        private readonly string $fromName,
    ) {}

    #[Route('', name: 'api_public_contact_submit', methods: ['POST'])]
    public function submit(Request $request): JsonResponse
    {
        $content = $request->getContent();
        if (strlen($content) > self::MAX_PAYLOAD_BYTES) {
            return new JsonResponse([
                'success' => false,
                'errors' => ['payload' => ['La taille maximale du formulaire est dépassée.']],
            ], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        try {
            $payload = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new JsonResponse([
                'success' => false,
                'errors' => ['payload' => ['Le corps doit être un objet JSON valide.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!$payload instanceof \stdClass) {
            return new JsonResponse([
                'success' => false,
                'errors' => ['payload' => ['Le corps doit être un objet JSON valide.']],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $data = get_object_vars($payload);
        if (isset($data['website']) && is_string($data['website']) && trim($data['website']) !== '') {
            return new JsonResponse(['success' => true], Response::HTTP_ACCEPTED);
        }

        $clientIp = $request->getClientIp();
        $rateLimit = $this->ipLimiter->create($clientIp ?? 'unknown')->consume();
        if (!$rateLimit->isAccepted()) {
            return new JsonResponse(
                ['success' => false, 'message' => 'Trop de demandes. Réessayez plus tard.'],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) max(1, $rateLimit->getRetryAfter()->getTimestamp() - time())],
            );
        }

        $fields = ['name', 'email', 'subject', 'message', 'website'];
        $values = [];
        $typeErrors = [];
        foreach ($fields as $field) {
            $value = $data[$field] ?? '';
            if (!is_string($value)) {
                $values[$field] = '';
                $typeErrors[$field][] = 'Ce champ doit être une chaîne de caractères.';
                continue;
            }
            $values[$field] = $field === 'subject' ? $value : trim($value);
        }

        $dto = new ContactMessageRequest(
            $values['name'],
            $values['email'],
            $values['subject'],
            $values['message'],
            $values['website'],
        );
        $errors = $typeErrors;
        foreach ($this->validator->validate($dto) as $violation) {
            $errors[$violation->getPropertyPath()][] = $violation->getMessage();
        }
        if ($errors !== []) {
            return new JsonResponse(['success' => false, 'errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $rawUserAgent = $request->headers->get('User-Agent');
        $userAgent = $rawUserAgent === null ? null : substr($rawUserAgent, 0, self::MAX_USER_AGENT_LENGTH);
        $message = new ContactMessage(
            $dto->name,
            $dto->email,
            $dto->subject,
            $dto->message,
            hash('sha256', $clientIp ?? ''),
            $userAgent,
        );

        try {
            $this->entityManager->persist($message);
            $this->entityManager->flush();
        } catch (DBALException|ORMException $exception) {
            $this->logger->error('Échec de l’enregistrement d’un message de contact.', [
                'exceptionClass' => $exception::class,
            ]);

            return new JsonResponse(
                ['success' => false, 'message' => 'Une erreur est survenue. Réessayez plus tard.'],
                Response::HTTP_INTERNAL_SERVER_ERROR,
            );
        }

        if ($this->notificationEmail !== '') {
            try {
                $email = (new Email())
                    ->from(sprintf('%s <%s>', $this->fromName, $this->fromEmail))
                    ->to($this->notificationEmail)
                    ->subject('Nouveau message de contact')
                    ->text(sprintf(
                        "Nom : %s\nE-mail : %s\nSujet : %s\n\n%s",
                        $dto->name,
                        $dto->email,
                        $dto->subject,
                        $dto->message,
                    ));
                $this->mailer->send($email);
            } catch (TransportExceptionInterface $exception) {
                $this->logger->warning('Le message de contact est enregistré, mais la notification e-mail a échoué.', [
                    'contactMessageId' => $message->getId(),
                    'exceptionClass' => $exception::class,
                ]);
            }
        }

        return new JsonResponse(['success' => true], Response::HTTP_CREATED);
    }
}
