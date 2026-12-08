<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute un jeton temporaire pour le dépôt public des documents de candidature.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE partnership_applications ADD document_upload_token_hash VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE partnership_applications ADD document_upload_token_expires_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE partnership_applications DROP document_upload_token_expires_at');
        $this->addSql('ALTER TABLE partnership_applications DROP document_upload_token_hash');
    }
}
