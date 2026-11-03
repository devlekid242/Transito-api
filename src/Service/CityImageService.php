<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AuditLog;
use App\Entity\City;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class CityImageService
{
    private const MAX_SIZE = 5 * 1024 * 1024;
    private const MAX_DIMENSION = 6000;
    private const MAX_WIDTH = 1600;

    public function __construct(
        private readonly CityImageStorageInterface $storage,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {}

    public function replace(City $city, UploadedFile $file, ?int $actorId): void
    {
        [$contents, $extension] = $this->encode($file);
        $newPath = null;
        $oldPath = $city->getImagePath();

        try {
            $newPath = bin2hex(random_bytes(32)) . '.' . $extension;
            $this->storage->write($newPath, $contents);
            $this->entityManager->wrapInTransaction(function () use ($city, $newPath, $oldPath, $actorId): void {
                $before = $this->imageAuditState($city);
                $city->setImagePath($newPath)->setImageUpdatedAt(new \DateTimeImmutable());
                $this->auditLogger->record(
                    $oldPath === null ? 'CITY_IMAGE_UPLOADED' : 'CITY_IMAGE_REPLACED',
                    'city',
                    (string) $city->getId(),
                    $before,
                    $this->imageAuditState($city),
                    ['operation' => $oldPath === null ? 'upload' : 'replace'],
                    AuditLog::ACTOR_ADMIN,
                    $actorId,
                );
                $this->entityManager->flush();
            });
        } catch (\Throwable $exception) {
            if ($newPath !== null) {
                try {
                    $this->storage->delete($newPath);
                } catch (\Throwable $cleanupException) {
                    $this->logger->error('Unable to clean up a failed city image upload.', ['exception' => $cleanupException]);
                }
            }
            $this->logger->error('City image upload failed.', ['exception' => $exception]);
            throw new CityImageUploadException(
                'Le traitement ou le stockage de l’image est indisponible.',
                503,
                ['image' => ['Le traitement ou le stockage de l’image est indisponible.']],
                $exception,
            );
        }

        if ($oldPath !== null) {
            try {
                $this->storage->delete($oldPath);
            } catch (\Throwable $exception) {
                $this->logger->error('Unable to remove the replaced city image.', ['exception' => $exception]);
                throw new CityImageUploadException(
                    'Le traitement ou le stockage de l’image est indisponible.',
                    503,
                    ['image' => ['Le traitement ou le stockage de l’image est indisponible.']],
                    $exception,
                );
            }
        }
    }

    public function remove(City $city, ?int $actorId): void
    {
        $oldPath = $city->getImagePath();
        if ($oldPath === null) {
            return;
        }

        try {
            $this->entityManager->wrapInTransaction(function () use ($city, $oldPath, $actorId): void {
                $before = $this->imageAuditState($city);
                $city->setImagePath(null)->setImageUpdatedAt(null);
                $this->auditLogger->record(
                    'CITY_IMAGE_DELETED',
                    'city',
                    (string) $city->getId(),
                    $before,
                    $this->imageAuditState($city),
                    [],
                    AuditLog::ACTOR_ADMIN,
                    $actorId,
                );
                $this->entityManager->flush();
            });
            $this->storage->delete($oldPath);
        } catch (\Throwable $exception) {
            $this->logger->error('City image deletion failed.', ['exception' => $exception]);
            throw new CityImageUploadException(
                'La suppression de l’image est indisponible.',
                503,
                ['image' => ['La suppression de l’image est indisponible.']],
                $exception,
            );
        }
    }

    public function removeStoredImage(?string $filename): void
    {
        if ($filename === null) {
            return;
        }

        try {
            $this->storage->delete($filename);
        } catch (\Throwable $exception) {
            $this->logger->error('Unable to remove image for deleted city.', ['exception' => $exception]);
            throw new CityImageUploadException(
                'La suppression de l’image est indisponible.',
                503,
                ['image' => ['La suppression de l’image est indisponible.']],
                $exception,
            );
        }
    }

    public function getImage(City $city): ?array
    {
        $filename = $city->getImagePath();
        if ($filename === null || $city->getImageUpdatedAt() === null) {
            return null;
        }

        try {
            $contents = $this->storage->read($filename);
        } catch (\Throwable $exception) {
            $this->logger->error('Unable to read private city image.', ['exception' => $exception]);
            throw new CityImageUploadException(
                'La lecture de l’image est indisponible.',
                503,
                ['image' => ['La lecture de l’image est indisponible.']],
                $exception,
            );
        }

        if ($contents === null) {
            return null;
        }

        return [
            'contents' => $contents,
            'mimeType' => str_ends_with($filename, '.webp') ? 'image/webp' : 'image/jpeg',
            'etag' => hash('sha256', $city->getImageUpdatedAt()->format('U.u')),
        ];
    }

    private function encode(UploadedFile $file): array
    {
        if ($file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE) {
            throw new CityImageUploadException('L’image dépasse la taille maximale autorisée.', 413, [
                'image' => ['La taille maximale est de 5 Mo.'],
            ]);
        }
        if (!$file->isValid()) {
            throw new CityImageUploadException('Le fichier image est invalide.', 422, [
                'image' => ['Le fichier image est invalide.'],
            ]);
        }

        $size = $file->getSize();
        if ($size === false || $size > self::MAX_SIZE) {
            throw new CityImageUploadException('L’image dépasse la taille maximale autorisée.', 413, [
                'image' => ['La taille maximale est de 5 Mo.'],
            ]);
        }

        $path = $file->getPathname();
        try {
            $imageInfo = @getimagesize($path);
            $mimeType = class_exists(\finfo::class)
                ? (new \finfo(FILEINFO_MIME_TYPE))->file($path)
                : ($imageInfo['mime'] ?? null);
        } catch (\Throwable $exception) {
            $this->logger->error('Unable to inspect uploaded city image.', ['exception' => $exception]);
            throw new CityImageUploadException('Le traitement d’image est indisponible.', 503, [
                'image' => ['Le traitement d’image est indisponible.'],
            ], $exception);
        }
        if (!is_array($imageInfo) || !in_array($mimeType, ['image/jpeg', 'image/png', 'image/webp'], true)
            || ($imageInfo['mime'] ?? null) !== $mimeType) {
            throw new CityImageUploadException('Le format de l’image n’est pas accepté.', 422, [
                'image' => ['Formats autorisés : JPEG, PNG et WebP.'],
            ]);
        }

        [$width, $height] = $imageInfo;
        if ($width < 800 || $height < 500 || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
            throw new CityImageUploadException('Les dimensions de l’image ne sont pas acceptées.', 422, [
                'image' => ['Dimensions requises : au moins 800 × 500 et au plus 6000 × 6000.'],
            ]);
        }

        $gd = $this->gdCapabilities();
        if ($gd === null) {
            throw new CityImageUploadException('Le traitement d’image est indisponible.', 503, [
                'image' => ['Le traitement d’image est indisponible.'],
            ]);
        }

        try {
            $sourceBytes = file_get_contents($path);
            if ($sourceBytes === false) {
                throw new \RuntimeException('Unable to read temporary uploaded image.');
            }

            $source = imagecreatefromstring($sourceBytes);
            if ($source === false) {
                throw new \UnexpectedValueException('Uploaded image cannot be decoded.');
            }
            $resources = [$source];

            try {
                if ($mimeType === 'image/jpeg' && function_exists('exif_read_data')) {
                    $exif = @exif_read_data($path);
                    $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
                    $angle = match ($orientation) {
                        3 => 180,
                        6 => -90,
                        8 => 90,
                        default => 0,
                    };
                    if ($angle !== 0) {
                        $rotated = imagerotate($source, $angle, 0);
                        if ($rotated === false) {
                            throw new \RuntimeException('Unable to rotate uploaded JPEG.');
                        }
                        $source = $rotated;
                        $resources[] = $rotated;
                    }
                }

                $useWebp = $gd['webp'];
                $extension = $useWebp ? 'webp' : 'jpg';
                $width = imagesx($source);
                $height = imagesy($source);
                $targetWidth = min($width, self::MAX_WIDTH);
                $targetHeight = (int) round($height * ($targetWidth / $width));
                $mustFlatten = !$useWebp && in_array($mimeType, ['image/png', 'image/webp'], true);

                if ($targetWidth !== $width || $mustFlatten) {
                    $target = imagecreatetruecolor($targetWidth, $targetHeight);
                    if ($target === false) {
                        throw new \RuntimeException('Unable to allocate resized city image.');
                    }
                    $resources[] = $target;

                    if ($useWebp && in_array($mimeType, ['image/png', 'image/webp'], true)) {
                        imagealphablending($target, false);
                        imagesavealpha($target, true);
                        $transparent = imagecolorallocatealpha($target, 0, 0, 0, 127);
                        imagefill($target, 0, 0, $transparent);
                    } elseif ($mustFlatten) {
                        $white = imagecolorallocate($target, 255, 255, 255);
                        imagefill($target, 0, 0, $white);
                    }

                    if (!imagecopyresampled(
                        $target,
                        $source,
                        0,
                        0,
                        0,
                        0,
                        $targetWidth,
                        $targetHeight,
                        $width,
                        $height,
                    )) {
                        throw new \RuntimeException('Unable to resize city image.');
                    }
                    $source = $target;
                } elseif ($useWebp && in_array($mimeType, ['image/png', 'image/webp'], true)) {
                    imagealphablending($source, false);
                    imagesavealpha($source, true);
                }

                ob_start();
                $encoded = $useWebp ? imagewebp($source, null, 82) : imagejpeg($source, null, 85);
                $contents = ob_get_clean();
                if (!$encoded || !is_string($contents) || $contents === '') {
                    throw new \RuntimeException('Unable to encode city image.');
                }

                return [$contents, $extension];
            } finally {
                foreach ($resources as $resource) {
                    if ($resource instanceof \GdImage) {
                        imagedestroy($resource);
                    }
                }
            }
        } catch (CityImageUploadException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $this->logger->warning('Uploaded city image failed decoding or re-encoding.', [
                'exception' => $exception,
            ]);
            throw new CityImageUploadException('Le fichier image est invalide.', 422, [
                'image' => ['Le fichier image est invalide ou ne peut pas être traité.'],
            ], $exception);
        }
    }

    private function gdCapabilities(): ?array
    {
        if (!extension_loaded('gd')) {
            return null;
        }

        foreach ([
            'gd_info',
            'imagecreatefromstring',
            'imagesx',
            'imagesy',
            'imagecreatetruecolor',
            'imagecopyresampled',
            'imagejpeg',
            'imagecolorallocate',
            'imagefill',
            'imagedestroy',
        ] as $function) {
            if (!function_exists($function)) {
                return null;
            }
        }

        $info = gd_info();
        $webp = function_exists('imagewebp') && ($info['WebP Support'] ?? false);
        if ($webp && (!function_exists('imagealphablending') || !function_exists('imagesavealpha'))) {
            return null;
        }
        if (function_exists('exif_read_data') && !function_exists('imagerotate')) {
            return null;
        }

        return ['webp' => $webp];
    }

    private function imageAuditState(City $city): array
    {
        return [
            'hasImage' => $city->getImagePath() !== null,
            'imageUpdatedAt' => $city->getImageUpdatedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }
}
