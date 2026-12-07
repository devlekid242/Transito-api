<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261102100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add integer XAF pricing snapshots and ledger idempotency keys while preserving legacy decimal values.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE reservations CHANGE total_amount total_amount_legacy DECIMAL(10, 2) DEFAULT NULL, ADD ticket_amount INT DEFAULT NULL, ADD service_fee_amount INT DEFAULT NULL, ADD gateway_fee_amount INT DEFAULT NULL, ADD total_amount INT DEFAULT NULL, ADD gateway_rate_bps INT DEFAULT NULL, ADD pricing_version VARCHAR(32) DEFAULT NULL, ADD currency CHAR(3) DEFAULT \'XAF\' NOT NULL');
        $this->addSql('CREATE TABLE reservation_price_snapshots (id INT AUTO_INCREMENT NOT NULL, reservation_id INT NOT NULL, version INT NOT NULL, reason VARCHAR(24) NOT NULL, previous_snapshot_id INT DEFAULT NULL, previous_trip_id INT DEFAULT NULL, trip_id INT NOT NULL, ticket_amount INT NOT NULL, service_fee_amount INT NOT NULL, gateway_fee_amount INT NOT NULL, total_paid INT NOT NULL, gateway_rate_bps INT NOT NULL, pricing_version VARCHAR(32) NOT NULL, currency CHAR(3) DEFAULT \'XAF\' NOT NULL, created_at DATETIME NOT NULL, UNIQUE INDEX UNIQ_RES_PRICE_SNAPSHOT_VERSION (reservation_id, version), INDEX IDX_RES_PRICE_SNAPSHOT_TRIP (trip_id), INDEX IDX_RES_PRICE_SNAPSHOT_PREVIOUS (previous_snapshot_id), INDEX IDX_RES_PRICE_SNAPSHOT_PREVIOUS_TRIP (previous_trip_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE reservation_price_snapshots ADD CONSTRAINT FK_RES_PRICE_SNAPSHOT_RESERVATION FOREIGN KEY (reservation_id) REFERENCES reservations (id) ON DELETE CASCADE, ADD CONSTRAINT FK_RES_PRICE_SNAPSHOT_PREVIOUS FOREIGN KEY (previous_snapshot_id) REFERENCES reservation_price_snapshots (id) ON DELETE RESTRICT, ADD CONSTRAINT FK_RES_PRICE_SNAPSHOT_PREVIOUS_TRIP FOREIGN KEY (previous_trip_id) REFERENCES trips (id) ON DELETE RESTRICT, ADD CONSTRAINT FK_RES_PRICE_SNAPSHOT_TRIP FOREIGN KEY (trip_id) REFERENCES trips (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE reservations ADD current_price_snapshot_id INT DEFAULT NULL, ADD INDEX IDX_RES_CURRENT_PRICE_SNAPSHOT (current_price_snapshot_id)');
        $this->addSql('ALTER TABLE reservations ADD CONSTRAINT FK_RES_CURRENT_PRICE_SNAPSHOT FOREIGN KEY (current_price_snapshot_id) REFERENCES reservation_price_snapshots (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE tickets ADD ticket_amount INT DEFAULT NULL, ADD service_fee_amount INT DEFAULT NULL');
        $this->addSql('ALTER TABLE reservation_reschedules ADD ticket_amount_delta INT DEFAULT 0 NOT NULL, ADD adjustment_payment_amount INT DEFAULT 0 NOT NULL, ADD gateway_fee_delta INT DEFAULT 0 NOT NULL, ADD refund_amount INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE wallet_transactions ADD ticket_id INT DEFAULT NULL, ADD pricing_snapshot_id INT DEFAULT NULL, ADD idempotency_scope VARCHAR(150) DEFAULT NULL');
        $this->addSql('UPDATE wallet_transactions SET idempotency_scope = CONCAT(\'legacy:\', id) WHERE idempotency_scope IS NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WALLET_TX_SOURCE_SCOPE ON wallet_transactions (source, idempotency_scope)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WALLET_TX_SOURCE_TICKET ON wallet_transactions (source, ticket_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_WALLET_TX_SOURCE_WITHDRAWAL ON wallet_transactions (source, withdrawal_request_id)');
        $this->addSql('ALTER TABLE wallet_transactions ADD CONSTRAINT FK_WALLET_TX_TICKET FOREIGN KEY (ticket_id) REFERENCES tickets (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE wallet_transactions ADD CONSTRAINT FK_WALLET_TX_PRICE_SNAPSHOT FOREIGN KEY (pricing_snapshot_id) REFERENCES reservation_price_snapshots (id) ON DELETE SET NULL');
        $this->addSql('INSERT INTO system_settings (setting_key, data, created_at, updated_at) SELECT \'system\', JSON_OBJECT(\'serviceFee\', 500, \'gatewayRateBps\', 400), CURRENT_TIMESTAMP, CURRENT_TIMESTAMP WHERE NOT EXISTS (SELECT 1 FROM system_settings WHERE setting_key = \'system\')');
        $this->addSql('UPDATE system_settings SET data = JSON_SET(COALESCE(data, JSON_OBJECT()), \'$.serviceFee\', COALESCE(JSON_EXTRACT(data, \'$.serviceFee\'), 500), \'$.gatewayRateBps\', COALESCE(JSON_EXTRACT(data, \'$.gatewayRateBps\'), 400)) WHERE setting_key = \'system\'');
    }

    public function down(Schema $schema): void
    {
        throw new \RuntimeException('This migration preserves historical financial data and is intentionally irreversible.');
    }
}
