<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Agent;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

final class AgencyAccessVoter extends Voter
{
    public const ACTIVE_AGENT = 'ACTIVE_AGENCY_AGENT';
    public const AGENCY_ADMIN = 'AGENCY_ADMIN_ACCESS';
    public const AGENT_QUAI = 'AGENT_QUAI_ACCESS';
    public const AGENT_OPERATION = 'AGENT_OPERATION_ACCESS';
    public const TRIP_READ = 'AGENCY_TRIP_READ';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [
            self::ACTIVE_AGENT,
            self::AGENCY_ADMIN,
            self::AGENT_QUAI,
            self::AGENT_OPERATION,
            self::TRIP_READ,
        ], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User || $user->getStatus() !== 'active') {
            return false;
        }

        $agent = $user->getAgent();
        if ($attribute === self::TRIP_READ) {
            if ($agent === null) {
                return true;
            }

            return $agent->getStatus() === 'active'
                && $agent->getAgency()?->getStatus() === 'active'
                && $agent->getAgentRole() === 'admin_agence';
        }

        if (!$agent instanceof Agent
            || $agent->getStatus() !== 'active'
            || $agent->getAgency()?->getStatus() !== 'active') {
            return false;
        }

        return match ($attribute) {
            self::ACTIVE_AGENT => true,
            self::AGENCY_ADMIN => $agent->getAgentRole() === 'admin_agence',
            self::AGENT_QUAI => $agent->getAgentRole() === 'agent_quai',
            self::AGENT_OPERATION => in_array($agent->getAgentRole(), ['admin_agence', 'agent_quai'], true),
            default => false,
        };
    }
}
