<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute le routage de passerelle et la file durable des callbacks PawaPay.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE payment_logs ADD payment_gateway VARCHAR(20) DEFAULT 'legacy' NOT NULL");
        $this->addSql("ALTER TABLE payment_intents ADD payment_gateway VARCHAR(20) DEFAULT 'legacy' NOT NULL");
        $this->addSql("CREATE TABLE pawapay_callback_events (id INT AUTO_INCREMENT NOT NULL, deposit_id VARCHAR(36) NOT NULL, final_status VARCHAR(40) NOT NULL, raw_body LONGTEXT NOT NULL, processing_status VARCHAR(24) DEFAULT 'pending' NOT NULL, attempt_count INT DEFAULT 0 NOT NULL, last_error LONGTEXT DEFAULT NULL, received_at DATETIME NOT NULL, processed_at DATETIME DEFAULT NULL, UNIQUE INDEX uniq_pawapay_callback_deposit_status (deposit_id, final_status), INDEX idx_pawapay_callback_pending (processing_status, received_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE pawapay_callback_events');
        $this->addSql('ALTER TABLE payment_intents DROP payment_gateway');
        $this->addSql('ALTER TABLE payment_logs DROP payment_gateway');
    }
}
