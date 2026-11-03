<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\AuditLog;
use App\Entity\City;
use App\Service\AuditLoggerInterface;
use App\Service\CityImageService;
use App\Service\CityImageUploadException;
use App\Service\LocalCityImageStorage;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class CityImageServiceTest extends TestCase
{
    private string $directory;
    private LocalCityImageStorage $storage;
    private CityImageService $service;
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'city-images-' . bin2hex(random_bytes(8));
        $this->storage = new LocalCityImageStorage($this->directory);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(
            static fn (callable $operation) => $operation($entityManager),
        );
        $auditLogger = $this->createMock(AuditLoggerInterface::class);
        $auditLogger->method('record')->willReturn(new AuditLog());

        $this->service = new CityImageService($this->storage, $auditLogger, $entityManager, new NullLogger());
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (!is_dir($this->directory)) {
            return;
        }
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    public function testSvgPdfTextAndCorruptFilesAreRejected(): void
    {
        foreach ([
            ['<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'city.svg'],
            ['%PDF-1.7', 'city.pdf'],
            ['not an image', 'renamed.jpg'],
            ["\x89PNG\r\n\x1a\ncorrupt", 'corrupt.png'],
        ] as [$contents, $name]) {
            $exception = $this->uploadExpectingFailure($contents, $name);
            self::assertSame(422, $exception->statusCode, $name);
            self::assertArrayHasKey('image', $exception->fieldErrors, $name);
        }

        self::assertSame([], glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: []);
    }

    public function testOversizedUploadReturns413BeforeImageProcessing(): void
    {
        $exception = $this->uploadExpectingFailure(str_repeat('x', 5 * 1024 * 1024 + 1), 'large.jpg');

        self::assertSame(413, $exception->statusCode);
    }

    public function testImageDimensionsAreCheckedBeforeDecoding(): void
    {
        $oversized = self::pngHeaderOnly(6001, 500);
        $exception = $this->uploadExpectingFailure($oversized, 'wide.png');

        self::assertSame(422, $exception->statusCode);

        $tooSmall = $this->uploadExpectingFailure(self::pngHeaderOnly(799, 500), 'small.png');
        self::assertSame(422, $tooSmall->statusCode);
        self::assertSame([], glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: []);
    }

    public function testValidImageFailsClosedWhenGdIsUnavailable(): void
    {
        if (extension_loaded('gd')) {
            self::markTestSkipped('Applicable uniquement lorsque l’extension GD est absente.');
        }

        $exception = $this->uploadExpectingFailure(self::png(800, 500), 'client-name.png');

        self::assertSame(503, $exception->statusCode);
        self::assertSame([], glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: []);
    }

    public function testImageIsReencodedWithoutClientFilenameOrPolyglotPayload(): void
    {
        $this->requireGd();

        $city = (new City())->setName('Brazzaville');
        $png = self::png(1600, 1000);
        $polyglot = $png . "\n<?php echo 'must-not-survive'; ?>";
        $this->service->replace($city, $this->uploadedFile($polyglot, 'client-name.php.jpg'), null);

        $path = $city->getImagePath();
        self::assertNotNull($path);
        self::assertStringNotContainsString('client-name', $path);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}\.(?:webp|jpg)$/', $path);

        $image = $this->storage->read($path);
        self::assertIsString($image);
        self::assertStringNotContainsString('<?php', $image);
        $imageInfo = getimagesizefromstring($image);
        self::assertIsArray($imageInfo);
        self::assertContains($imageInfo['mime'], ['image/webp', 'image/jpeg']);
        self::assertSame(1600, $imageInfo[0]);
        self::assertSame(1000, $imageInfo[1]);

        $oldPath = $path;
        $this->service->replace($city, $this->uploadedFile(self::png(800, 500), 'another-name.png'), null);
        self::assertNotSame($oldPath, $city->getImagePath());
        self::assertNull($this->storage->read($oldPath));
    }

    public function testJpegInputIsReencodedAndTransparencyIsPreservedOrFlattened(): void
    {
        $this->requireGd();

        $source = imagecreatefromstring(self::png(800, 500));
        self::assertInstanceOf(\GdImage::class, $source);
        ob_start();
        imagejpeg($source, null, 90);
        $jpeg = ob_get_clean();
        imagedestroy($source);
        self::assertIsString($jpeg);

        $jpegCity = (new City())->setName('JPEG');
        $this->service->replace($jpegCity, $this->uploadedFile($jpeg, 'source.jpeg'), null);
        $jpegContents = $this->storage->read((string) $jpegCity->getImagePath());
        self::assertIsString($jpegContents);
        self::assertContains(getimagesizefromstring($jpegContents)['mime'], ['image/webp', 'image/jpeg']);

        $gdInfo = gd_info();
        $transparentPng = self::png(800, 500, true);
        $transparentCity = (new City())->setName('Transparent');
        $this->service->replace($transparentCity, $this->uploadedFile($transparentPng, 'transparent.png'), null);
        $transparentContents = $this->storage->read((string) $transparentCity->getImagePath());
        self::assertIsString($transparentContents);
        $processed = imagecreatefromstring($transparentContents);
        self::assertInstanceOf(\GdImage::class, $processed);
        $color = imagecolorat($processed, 0, 0);
        if (function_exists('imagewebp') && ($gdInfo['WebP Support'] ?? false)) {
            self::assertGreaterThanOrEqual(120, ($color >> 24) & 0x7f);
        } else {
            self::assertGreaterThanOrEqual(250, ($color >> 16) & 0xff);
            self::assertGreaterThanOrEqual(250, ($color >> 8) & 0xff);
            self::assertGreaterThanOrEqual(250, $color & 0xff);
        }
        imagedestroy($processed);
    }

    public function testExifIsRemovedAfterReencoding(): void
    {
        $this->requireGd();
        if (!function_exists('exif_read_data')) {
            self::markTestSkipped('L’extension EXIF est absente; impossible de vérifier la suppression des métadonnées EXIF.');
        }

        $jpeg = self::jpegWithOrientation();
        $city = (new City())->setName('Brazzaville');
        $this->service->replace($city, $this->uploadedFile($jpeg, 'with-exif.jpg'), null);

        $path = $city->getImagePath();
        self::assertNotNull($path);
        $contents = $this->storage->read($path);
        self::assertIsString($contents);
        $storedPath = $this->directory . DIRECTORY_SEPARATOR . $path;
        self::assertFalse(@exif_read_data($storedPath));
    }

    public function testDeleteRemovesStoredImageAndClearsEntityMetadata(): void
    {
        $this->requireGd();

        $city = (new City())->setName('Brazzaville');
        $this->service->replace($city, $this->uploadedFile(self::png(800, 500), 'city.png'), null);
        $path = $city->getImagePath();
        self::assertNotNull($path);
        self::assertNotNull($this->storage->read($path));

        $this->service->remove($city, null);

        self::assertNull($city->getImagePath());
        self::assertNull($city->getImageUpdatedAt());
        self::assertNull($this->storage->read($path));
    }

    public function testWebpInputIsReencodedWhenGdSupportsWebp(): void
    {
        $this->requireGd();
        $gdInfo = gd_info();
        if (!function_exists('imagewebp') || !($gdInfo['WebP Support'] ?? false)) {
            self::markTestSkipped('Le build GD courant ne prend pas en charge WebP.');
        }

        $pngImage = imagecreatefromstring(self::png(800, 500));
        self::assertInstanceOf(\GdImage::class, $pngImage);
        ob_start();
        imagewebp($pngImage, null, 90);
        $webp = ob_get_clean();
        imagedestroy($pngImage);
        self::assertIsString($webp);

        $city = (new City())->setName('Brazzaville');
        $this->service->replace($city, $this->uploadedFile($webp, 'source.webp'), null);
        self::assertStringEndsWith('.webp', (string) $city->getImagePath());
    }

    private function requireGd(): void
    {
        if (!extension_loaded('gd')) {
            self::markTestSkipped('Test de ré-encodage ignoré : l’extension GD n’est pas installée/activée.');
        }
    }

    private function uploadExpectingFailure(string $contents, string $filename): CityImageUploadException
    {
        try {
            $this->service->replace(
                (new City())->setName('Test'),
                $this->uploadedFile($contents, $filename),
                null,
            );
        } catch (CityImageUploadException $exception) {
            return $exception;
        }

        self::fail('Expected an image upload validation failure.');
    }

    private function uploadedFile(string $contents, string $filename): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'city-image-upload-');
        $this->temporaryFiles[] = $path;
        file_put_contents($path, $contents);

        return new UploadedFile($path, $filename, null, null, true);
    }

    private static function png(int $width, int $height, bool $transparent = false): string
    {
        $pixel = $transparent ? "\xff\x00\x00\x00" : "\xff\xff\xff\xff";
        $row = "\x00" . str_repeat($pixel, $width);
        $imageData = gzcompress(str_repeat($row, $height), 6);
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data))
            . $type
            . $data
            . hex2bin(hash('crc32b', $type . $data));
        $header = pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0);

        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', $header)
            . $chunk('IDAT', $imageData)
            . $chunk('IEND', '');
    }

    private static function pngHeaderOnly(int $width, int $height): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data))
            . $type
            . $data
            . hex2bin(hash('crc32b', $type . $data));

        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 6, 0, 0, 0))
            . $chunk('IEND', '');
    }

    private static function jpegWithOrientation(): string
    {
        $image = imagecreatetruecolor(800, 500);
        self::assertInstanceOf(\GdImage::class, $image);
        ob_start();
        imagejpeg($image, null, 85);
        $jpeg = ob_get_clean();
        imagedestroy($image);
        self::assertIsString($jpeg);

        $exif = "Exif\0\0II\x2A\x00\x08\x00\x00\x00\x01\x00"
            . "\x12\x01\x03\x00\x01\x00\x00\x00\x06\x00\x00\x00"
            . "\x00\x00\x00\x00";
        $segment = "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif;

        return substr($jpeg, 0, 2) . $segment . substr($jpeg, 2);
    }
}
