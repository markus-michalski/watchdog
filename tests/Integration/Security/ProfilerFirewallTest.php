<?php

declare(strict_types=1);

namespace App\Tests\Integration\Security;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;

/**
 * Guards against the profiler/debug-toolbar being served without authentication.
 *
 * The web profiler stays enabled on stage (APP_ENV=dev) on purpose, but its routes must
 * fall through to the authenticated "main" firewall (ROLE_ADMIN) instead of the
 * security:false developer firewall. Static assets stay public.
 *
 * @see https://github.com/markus-michalski/watchdog/issues/113
 */
final class ProfilerFirewallTest extends KernelTestCase
{
    private function firewallMap(): FirewallMap
    {
        self::bootKernel();
        $map = self::getContainer()->get('security.firewall.map');
        self::assertInstanceOf(FirewallMap::class, $map);

        return $map;
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function protectedProfilerPaths(): iterable
    {
        yield 'profiler index' => ['/_profiler/'];
        yield 'profiler token' => ['/_profiler/latest'];
        yield 'web debug toolbar' => ['/_wdt/0a1b2c'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('protectedProfilerPaths')]
    public function testProfilerPathsAreBehindAnAuthenticatedFirewall(string $path): void
    {
        $config = $this->firewallMap()->getFirewallConfig(Request::create($path));

        self::assertNotNull($config, sprintf('No firewall matched "%s".', $path));
        self::assertTrue(
            $config->isSecurityEnabled(),
            sprintf('Path "%s" must be served by a firewall with security enabled, matched "%s".', $path, $config->getName()),
        );
        // Pin the path to the authenticated "main" firewall specifically, so the test also
        // fails if the profiler is routed to any other (e.g. a new permissive) firewall.
        self::assertSame(
            'main',
            $config->getName(),
            sprintf('Path "%s" must be served by the authenticated "main" firewall (ROLE_ADMIN).', $path),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function publicAssetPaths(): iterable
    {
        yield 'assets prefix' => ['/assets/app.css'];
        yield 'build prefix' => ['/build/app.js'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('publicAssetPaths')]
    public function testStaticAssetsStayPublic(string $path): void
    {
        $config = $this->firewallMap()->getFirewallConfig(Request::create($path));

        self::assertNotNull($config, sprintf('No firewall matched "%s".', $path));
        self::assertFalse(
            $config->isSecurityEnabled(),
            sprintf('Static asset path "%s" must stay public (no authentication).', $path),
        );
    }
}
