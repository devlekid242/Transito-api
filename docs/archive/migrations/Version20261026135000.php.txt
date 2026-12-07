<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261026135000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add site visibility, ordering, and private image metadata to cities.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cities ADD show_on_site TINYINT(1) DEFAULT 0 NOT NULL, ADD site_display_order INT DEFAULT NULL, ADD image_path VARCHAR(255) DEFAULT NULL, ADD image_updated_at DATETIME(6) DEFAULT NULL');
        $this->addSql('UPDATE cities SET show_on_site = 1 WHERE is_active = 1');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cities DROP show_on_site, DROP site_display_order, DROP image_path, DROP image_updated_at');
    }
}
