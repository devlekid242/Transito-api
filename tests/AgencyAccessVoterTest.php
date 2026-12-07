<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Agent;
use App\Entity\Agency;
use App\Entity\Admin;
use App\Entity\User;
use App\Security\AdminRoleVoter;
use App\Security\AgencyAccessVoter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class AgencyAccessVoterTest extends TestCase
{
    public function testActiveAgencyAdminCanAccessAgencyOperations(): void
    {
        $user = $this->createAgentUser('admin_agence');
        $token = new UsernamePasswordToken($user, 'api', ['ROLE_AGENT']);
        $voter = new AgencyAccessVoter();

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, null, [AgencyAccessVoter::AGENCY_ADMIN]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, null, [AgencyAccessVoter::ACTIVE_AGENT]));
    }

    public function testQuaiAgentIsRestrictedToQuaiOperations(): void
    {
        $user = $this->createAgentUser('agent_quai');
        $token = new UsernamePasswordToken($user, 'api', ['ROLE_AGENT']);
        $voter = new AgencyAccessVoter();

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, null, [AgencyAccessVoter::AGENT_QUAI]));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, null, [AgencyAccessVoter::AGENT_OPERATION]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, null, [AgencyAccessVoter::AGENCY_ADMIN]));
    }

    public function testInactiveUserAgentOrAgencyIsDenied(): void
    {
        $voter = new AgencyAccessVoter();

        $inactiveUser = $this->createAgentUser('admin_agence')->setStatus('inactive');
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote(new UsernamePasswordToken($inactiveUser, 'api', ['ROLE_AGENT']), null, [AgencyAccessVoter::AGENCY_ADMIN]),
        );

        $inactiveAgent = $this->createAgentUser('admin_agence');
        $inactiveAgent->getAgent()?->setStatus('inactive');
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote(new UsernamePasswordToken($inactiveAgent, 'api', ['ROLE_AGENT']), null, [AgencyAccessVoter::AGENCY_ADMIN]),
        );

        $inactiveAgency = $this->createAgentUser('admin_agence');
        $inactiveAgency->getAgent()?->getAgency()?->setStatus('suspended');
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            $voter->vote(new UsernamePasswordToken($inactiveAgency, 'api', ['ROLE_AGENT']), null, [AgencyAccessVoter::AGENCY_ADMIN]),
        );
    }

    public function testPlatformSuperAdminCanAccessPlatformFinanceRules(): void
    {
        $admin = (new Admin())->setAdminRole('SUPER_ADMIN')->setStatus('active');
        $user = (new User())->setAdmin($admin)->setRoles(['ROLE_SUPER_ADMIN']);
        $token = new UsernamePasswordToken($user, 'api', ['ROLE_SUPER_ADMIN']);

        self::assertSame(
            VoterInterface::ACCESS_GRANTED,
            (new AdminRoleVoter())->vote($token, null, [AdminRoleVoter::FINANCE]),
        );
    }

    public function testAnonymousUserCannotAccessAgencyOperations(): void
    {
        self::assertSame(
            VoterInterface::ACCESS_DENIED,
            (new AgencyAccessVoter())->vote(new NullToken(), null, [AgencyAccessVoter::AGENCY_ADMIN]),
        );
    }

    private function createAgentUser(string $role): User
    {
        $agency = (new Agency())->setStatus('active');
        $agent = (new Agent())
            ->setAgentRole($role)
            ->setStatus('active')
            ->setAgency($agency);

        return (new User())->setStatus('active')->setAgent($agent);
    }
}
