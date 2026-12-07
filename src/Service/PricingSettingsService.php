<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\SystemSettingRepository;
use Psr\Log\LoggerInterface;

final class PricingSettingsService
{
    public function __construct(
        private readonly SystemSettingRepository $systemSettingRepository,
        private readonly LoggerInterface $logger,
    ) {}

    public function getServiceFee(): int
    {
        return $this->requiredInteger('serviceFee', 0, PHP_INT_MAX);
    }

    public function getGatewayRateBps(): int
    {
        return $this->requiredInteger('gatewayRateBps', 0, 9_999);
    }

    private function requiredInteger(string $key, int $minimum, int $maximum): int
    {
        $data = $this->systemSettingRepository->findOrCreateSystemSetting()->getData();
        $value = $data[$key] ?? null;

        if (!is_int($value) || $value < $minimum || $value > $maximum) {
            $this->logger->critical('Required integer pricing setting is missing or invalid.', [
                'setting' => $key,
                'valueType' => get_debug_type($value),
            ]);

            throw new \LogicException(sprintf('Le paramètre financier "%s" est absent ou invalide.', $key));
        }

        return $value;
    }
}
