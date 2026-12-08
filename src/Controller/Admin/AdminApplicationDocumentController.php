<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Repository\ApplicationDocumentRepository;
use App\Security\AdminRoleVoter;
use App\Service\FileUploadService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/application-documents')]
#[IsGranted(AdminRoleVoter::MODERATION)]
final class AdminApplicationDocumentController extends AbstractController
{
    public function __construct(
        private readonly ApplicationDocumentRepository $documents,
        private readonly FileUploadService $fileUploadService,
    ) {
    }

    #[Route('/{id}/file', name: 'api_admin_application_document_download', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function download(int $id): Response
    {
        $document = $this->documents->find($id);
        $path = $document === null ? null : $this->fileUploadService->getPrivateFilePath($document);
        if ($document === null || $path === null) {
            throw $this->createNotFoundException();
        }

        $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!is_string($mimeType) || !in_array($mimeType, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            throw $this->createNotFoundException();
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', $mimeType);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->setContentDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            basename($document->getOriginalFilename() ?? 'application-document'),
        );

        return $response;
    }
}
