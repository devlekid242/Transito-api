<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class AgentStatusUserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof User) {
            return;
        }

        if ($user->getStatus() !== 'active') {
            throw new CustomUserMessageAccountStatusException('Ce compte est désactivé.');
        }

        $agent = $user->getAgent();
        if ($agent !== null
            && ($agent->getStatus() !== 'active' || $agent->getAgency()?->getStatus() !== 'active')) {
            throw new CustomUserMessageAccountStatusException('Ce compte agent ou son agence est désactivé.');
        }
    }

    public function checkPostAuth(UserInterface $user): void
    {
        $this->checkPreAuth($user);
    }
}
