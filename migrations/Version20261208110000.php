<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute la planification persistante des nouvelles tentatives de callbacks PawaPay.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pawapay_callback_events ADD next_attempt_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_pawapay_callback_retry ON pawapay_callback_events (processing_status, next_attempt_at, received_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_pawapay_callback_retry ON pawapay_callback_events');
        $this->addSql('ALTER TABLE pawapay_callback_events DROP next_attempt_at');
    }
}
