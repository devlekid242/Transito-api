<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Agent;
use App\Entity\Agency;
use App\Entity\User;
use App\Security\AgentStatusUserChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;

final class AgentStatusUserCheckerTest extends TestCase
{
    public function testActiveUserAgentAndAgencyPassAuthenticationChecks(): void
    {
        $this->expectNotToPerformAssertions();
        $agency = (new Agency())->setStatus('active');
        $agent = (new Agent())->setStatus('active')->setAgency($agency);
        $user = (new User())->setStatus('active')->setAgent($agent);

        $checker = new AgentStatusUserChecker();
        $checker->checkPreAuth($user);
        $checker->checkPostAuth($user);

    }

    public function testDisabledAgentIsRejectedEvenWhenUserRemainsActive(): void
    {
        $agency = (new Agency())->setStatus('active');
        $agent = (new Agent())->setStatus('inactive')->setAgency($agency);
        $user = (new User())->setStatus('active')->setAgent($agent);

        $this->expectException(CustomUserMessageAccountStatusException::class);
        (new AgentStatusUserChecker())->checkPostAuth($user);
    }

    public function testDisabledUserIsRejected(): void
    {
        $user = (new User())->setStatus('inactive');

        $this->expectException(CustomUserMessageAccountStatusException::class);
        (new AgentStatusUserChecker())->checkPreAuth($user);
    }

    public function testSuspendedAgencyIsRejected(): void
    {
        $agency = (new Agency())->setStatus('suspended');
        $agent = (new Agent())->setStatus('active')->setAgency($agency);
        $user = (new User())->setStatus('active')->setAgent($agent);

        $this->expectException(CustomUserMessageAccountStatusException::class);
        (new AgentStatusUserChecker())->checkPreAuth($user);
    }
}
