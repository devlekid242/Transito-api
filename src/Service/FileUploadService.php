<?php

namespace App\Service;

use App\Entity\Application;
use App\Entity\ApplicationDocument;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class FileUploadService
{
    public function __construct(
        private readonly string $storageDir,
        private readonly int $maxSizeBytes = 10 * 1024 * 1024,
    ) {}

    public function uploadApplicationDocument(
        UploadedFile $file,
        Application $application,
        string $type = 'AUTRE',
        ?string $name = null
    ): ApplicationDocument {
        $validation = $this->validateFileUpload($file);
        if (!$validation['valid']) {
            throw new \InvalidArgumentException(implode(' ', $validation['errors']));
        }

        $mimeType = $validation['mimeType'];
        $extension = self::ALLOWED_MIME_TYPES[$mimeType];
        $fileSize = (int) $file->getSize();
        $relativeDirectory = date('Y/m/d');
        $uploadPath = $this->storageDir . DIRECTORY_SEPARATOR
            . str_replace('/', DIRECTORY_SEPARATOR, $relativeDirectory);

        if (!is_dir($uploadPath) && !mkdir($uploadPath, 0700, true) && !is_dir($uploadPath)) {
            throw new \RuntimeException('Unable to create private application document directory.');
        }

        $newFilename = bin2hex(random_bytes(32)) . '.' . $extension;
        $fullPath = $uploadPath . DIRECTORY_SEPARATOR . $newFilename;
        $file->move($uploadPath, $newFilename);
        if (!chmod($fullPath, 0600)) {
            throw new \RuntimeException('Unable to set private application document permissions.');
        }

        $originalFilename = substr($file->getClientOriginalName(), 0, 255);
        $document = new ApplicationDocument();
        $document->setApplication($application);
        $document->setName(substr($name ?? $originalFilename, 0, 255));
        $document->setType($type);
        $document->setSize((string) $fileSize);
        $document->setMimeType($mimeType);
        $document->setOriginalFilename($originalFilename);
        $document->setFilePath($relativeDirectory . '/' . $newFilename);
        $document->setUrl('');

        return $document;
    }

    public function uploadMultipleApplicationDocuments(
        array $files,
        Application $application,
        array $types = [],
        array $names = []
    ): array {
        $documents = [];
        
        foreach ($files as $key => $file) {
            if ($file instanceof UploadedFile) {
                $type = $types[$key] ?? 'AUTRE';
                $name = $names[$key] ?? null;
                
                $document = $this->uploadApplicationDocument($file, $application, $type, $name);
                if ($document) {
                    $documents[] = $document;
                }
            }
        }
        
        return $documents;
    }

    public function deleteApplicationDocument(ApplicationDocument $document): bool
    {
        $filePath = $this->getPrivateFilePath($document);
        if ($filePath === null) {
            return false;
        }

        return unlink($filePath);
    }

    public function deleteAllApplicationDocuments(Application $application): int
    {
        $count = 0;
        
        foreach ($application->getDocuments() as $document) {
            if ($this->deleteApplicationDocument($document)) {
                $count++;
            }
        }
        
        return $count;
    }

    public function getPrivateFilePath(ApplicationDocument $document): ?string
    {
        $relativePath = $document->getFilePath();
        $storageRoot = realpath($this->storageDir);
        if ($relativePath === null || $relativePath === '' || $storageRoot === false) {
            return null;
        }

        $relativePath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath);
        $fullPath = realpath($storageRoot . DIRECTORY_SEPARATOR . $relativePath);
        if ($fullPath === false
            || !str_starts_with($fullPath, $storageRoot . DIRECTORY_SEPARATOR)
            || !is_file($fullPath)
        ) {
            return null;
        }

        return $fullPath;
    }

    private const ALLOWED_MIME_TYPES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    /**
     * @return array{valid: bool, errors: list<string>, mimeType: string}
     */
    public function validateFileUpload(UploadedFile $file): array
    {
        $errors = [];
        $size = $file->getSize();
        if (!$file->isValid() || $size === false || $size <= 0) {
            $errors[] = 'Le fichier téléversé est invalide.';
        } elseif ($size > $this->maxSizeBytes) {
            $errors[] = 'Le fichier dépasse la taille maximale autorisée.';
        }

        $mimeType = '';
        if ($file->isValid() && is_file($file->getPathname())) {
            $detectedMimeType = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getPathname());
            if (is_string($detectedMimeType)) {
                $mimeType = $detectedMimeType;
            }
        }
        if (!isset(self::ALLOWED_MIME_TYPES[$mimeType])) {
            $errors[] = 'Le contenu du fichier doit être un PDF, JPEG ou PNG.';
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
            'mimeType' => $mimeType,
        ];
    }

    /**
     * Get allowed document types for applications.
     */
    public function getAllowedDocumentTypes(): array
    {
        return [
            'RCCM' => 'Registre du Commerce et du Crédit Mobilier',
            'NINEA' => 'Numéro d\'Identification Nationale des Employeurs',
            'ASSURANCE' => 'Assurance Flotte',
            'CARTE_GRISE' => 'Carte Grise',
            'CONTRAT' => 'Contrat Social',
            'AUTRE' => 'Autre Document',
        ];
    }

    /**
     * Get required document types for applications.
     */
    public function getRequiredDocumentTypes(): array
    {
        return ['RCCM', 'NINEA', 'ASSURANCE'];
    }

    /**
     * Check if a file type is required.
     */
    public function isRequiredType(string $type): bool
    {
        return in_array($type, $this->getRequiredDocumentTypes(), true);
    }

    /**
     * Get file size in human-readable format.
     */
    public function formatFileSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;
        $size = $bytes;
        
        while ($size >= 1024 && $i < count($units) - 1) {
            $size /= 1024;
            $i++;
        }
        
        return round($size, 2) . ' ' . $units[$i];
    }
}
