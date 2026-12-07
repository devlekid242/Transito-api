<?php

declare(strict_types=1);

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Yaml\Yaml;

final class AgencyRouteAccessRulesTest extends KernelTestCase
{
    public function testEverySensitiveRouteHasAnExplicitRoleRule(): void
    {
        self::bootKernel();

        $security = Yaml::parseFile(static::$kernel->getProjectDir() . '/config/packages/security.yaml')['security'];
        $routes = static::getContainer()->get('router')->getRouteCollection();
        $matchedGroups = [];
        $unprotected = [];

        foreach ($routes as $name => $route) {
            $path = $route->getPath();
            $group = $this->routeGroup($path);
            if ($group === null) {
                continue;
            }
            $matchedGroups[$group] = true;

            if (!$this->hasExplicitAccessControlRule($path, $security['access_control'])
                && !$this->hasIsGrantedAttribute($route)) {
                $unprotected[] = sprintf('%s %s', $name, $path);
            }
        }

        self::assertSame([], $unprotected, 'Sensitive routes without explicit role authorization: ' . implode(', ', $unprotected));
        $groups = array_keys($matchedGroups);
        sort($groups);
        self::assertSame(
            ['agency', 'agent', 'buses', 'partner', 'revenue', 'statistics', 'trips'],
            $groups,
            'The route collection must include every access-control group.',
        );
    }

    private function routeGroup(string $path): ?string
    {
        foreach ([
            'partner' => '~^/api/partner(?:/|$)~',
            'agency' => '~^/api/agency(?:/|$)~',
            'agent' => '~^/api/agent(?:/|$)~',
            'statistics' => '~^/api/statistics(?:/|$)~',
            'revenue' => '~^/api/revenue(?:/|$)~',
            'trips' => '~^/api/trips(?:/|$)~',
            'buses' => '~^/api/buses(?:/|$)~',
        ] as $group => $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return $group;
            }
        }

        return null;
    }

    private function hasExplicitAccessControlRule(string $path, array $rules): bool
    {
        foreach ($rules as $rule) {
            $pattern = $rule['path'] ?? null;
            $roles = $rule['roles'] ?? [];
            $roles = is_array($roles) ? $roles : [$roles];

            if (is_string($pattern)
                && preg_match('~' . $pattern . '~', $path) === 1
                && array_diff($roles, ['IS_AUTHENTICATED_FULLY', 'PUBLIC_ACCESS']) !== []) {
                return true;
            }
        }

        return false;
    }

    private function hasIsGrantedAttribute(Route $route): bool
    {
        $controller = $route->getDefault('_controller');
        if (!is_string($controller) || !preg_match('/^([^:]+)::([^:]+)$/', $controller, $matches)) {
            return false;
        }

        $class = $matches[1];
        $method = $matches[2];
        if (!class_exists($class)) {
            return false;
        }

        $reflection = new \ReflectionClass($class);
        if ($reflection->getAttributes(IsGranted::class) !== []) {
            return true;
        }

        return $reflection->hasMethod($method)
            && $reflection->getMethod($method)->getAttributes(IsGranted::class) !== [];
    }
}
