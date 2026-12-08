<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Application;
use App\Entity\ApplicationDocument;
use App\Service\FileUploadService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class FileUploadServiceTest extends TestCase
{
    public function testPdfContentIsAcceptedAndStoredPrivatelyUnderRandomName(): void
    {
        $storage = $this->newStorageDirectory();
        $source = $this->newUpload('%PDF-1.4 test document');
        $file = new UploadedFile($source, 'not-a-pdf.txt', 'text/plain', null, true);

        try {
            $document = (new FileUploadService($storage))->uploadApplicationDocument(
                $file,
                new Application(),
                'RCCM',
            );
            $path = (new FileUploadService($storage))->getPrivateFilePath($document);

            self::assertNotNull($path);
            self::assertFileExists($path);
            self::assertSame('application/pdf', $document->getMimeType());
            self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\.pdf\z/', basename((string) $document->getFilePath()));
            self::assertSame('22', $document->getSize());
            self::assertNotSame('not-a-pdf.txt', basename((string) $document->getFilePath()));
            self::assertStringNotContainsString(DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR, $path);
            self::assertSame('', $document->getUrl());
            self::assertTrue((new FileUploadService($storage))->deleteApplicationDocument($document));
        } finally {
            @unlink($source);
            $this->removeStorageDirectory($storage);
        }
    }

    public function testExtensionAloneCannotMakeAnInvalidContentTypeAcceptable(): void
    {
        $storage = $this->newStorageDirectory();
        $service = new FileUploadService($storage);
        $source = $this->newUpload('plain text disguised as a PDF');
        $file = new UploadedFile($source, 'fake.pdf', 'application/pdf', null, true);

        try {
            $validation = $service->validateFileUpload($file);
            self::assertFalse($validation['valid']);
            self::assertNotSame('application/pdf', $validation['mimeType']);
            $this->expectException(\InvalidArgumentException::class);
            $service->uploadApplicationDocument($file, new Application());
        } finally {
            @unlink($source);
            $this->removeStorageDirectory($storage);
        }
    }

    public function testOversizedFilesAreRejected(): void
    {
        $storage = $this->newStorageDirectory();
        $source = $this->newUpload('%PDF-' . str_repeat('x', 10 * 1024 * 1024));
        $file = new UploadedFile($source, 'large.pdf', 'application/pdf', null, true);
        $service = new FileUploadService($storage);

        try {
            $validation = $service->validateFileUpload($file);
            self::assertFalse($validation['valid']);
            self::assertContains('Le fichier dépasse la taille maximale autorisée.', $validation['errors']);
        } finally {
            @unlink($source);
            $this->removeStorageDirectory($storage);
        }
    }

    private function newStorageDirectory(): string
    {
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'transito-private-upload-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($path, 0700, true));

        return $path;
    }

    private function newUpload(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'transito-upload-');
        self::assertNotFalse($path);
        file_put_contents($path, $content);

        return $path;
    }

    private function removeStorageDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
