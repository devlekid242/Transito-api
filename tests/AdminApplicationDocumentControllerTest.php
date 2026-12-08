<?php

declare(strict_types=1);

namespace App\Tests;

use App\Controller\Admin\AdminApplicationDocumentController;
use App\Entity\Admin;
use App\Entity\ApplicationDocument;
use App\Entity\User;
use App\Repository\ApplicationDocumentRepository;
use App\Security\AdminRoleVoter;
use App\Service\FileUploadService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class AdminApplicationDocumentControllerTest extends TestCase
{
    public function testModerationAdminCanDownloadAndPartnerCannotPassTheRoleVoter(): void
    {
        $storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'transito-private-doc-' . bin2hex(random_bytes(6));
        $directory = $storage . DIRECTORY_SEPARATOR . '2026' . DIRECTORY_SEPARATOR . '12' . DIRECTORY_SEPARATOR . '08';
        self::assertTrue(mkdir($directory, 0700, true));
        $file = $directory . DIRECTORY_SEPARATOR . 'random-name.pdf';
        file_put_contents($file, '%PDF-1.4 test document');

        try {
            $document = (new ApplicationDocument())
                ->setFilePath('2026/12/08/random-name.pdf')
                ->setOriginalFilename('supporting-document.pdf');
            $repository = $this->createMock(ApplicationDocumentRepository::class);
            $repository->expects(self::once())->method('find')->with(7)->willReturn($document);
            $controller = new AdminApplicationDocumentController($repository, new FileUploadService($storage));

            $response = $controller->download(7);

            self::assertSame(200, $response->getStatusCode());
            self::assertSame('application/pdf', $response->headers->get('Content-Type'));
            self::assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
            self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
            self::assertSame('no-store, private', $response->headers->get('Cache-Control'));

            $voter = new AdminRoleVoter();
            $moderator = new User();
            $moderator->setAdmin((new Admin())->setAdminRole('MODERATION_ADMIN')->setStatus('active'));
            $moderatorToken = new UsernamePasswordToken($moderator, 'api', ['ROLE_ADMIN']);
            self::assertSame(
                VoterInterface::ACCESS_GRANTED,
                $voter->vote($moderatorToken, null, [AdminRoleVoter::MODERATION]),
            );

            $partnerToken = new UsernamePasswordToken(new User(), 'api', ['ROLE_AGENCY_ADMIN']);
            self::assertSame(
                VoterInterface::ACCESS_DENIED,
                $voter->vote($partnerToken, null, [AdminRoleVoter::MODERATION]),
            );
        } finally {
            @unlink($file);
            @rmdir($directory);
            @rmdir(dirname($directory));
            @rmdir(dirname(dirname($directory)));
            @rmdir($storage);
        }
    }

    public function testLegacyPublicFilePathIsNotResolvedFromThePrivateStorageRoot(): void
    {
        $storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'transito-private-doc-' . bin2hex(random_bytes(6));
        mkdir($storage, 0700, true);

        try {
            $document = (new ApplicationDocument())->setFilePath('uploads/applications/legacy.pdf');

            self::assertNull((new FileUploadService($storage))->getPrivateFilePath($document));
        } finally {
            @rmdir($storage);
        }
    }
}
